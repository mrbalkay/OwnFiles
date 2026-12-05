using System.Diagnostics;
using System.Net;
using System.Net.Http;
using System.Windows;
using Own.CloudFiles;
using Own.Core;
using Own.Core.Api;
using Own.Core.Model;
using Own.Core.Platform;
using Own.Core.Rules;
using Own.Core.Settings;
using Own.Core.State;
using Own.Core.Sync;
using Own.App.Views;

namespace Own.App;

/// <summary>Bir hesabın çalışan eşitleme oturumu (motor + Cloud Files bağlantısı + izleyici).</summary>
internal sealed class SyncSession
{
    public required SyncRootConfig Config { get; init; }
    public required StateStore Store { get; init; }
    public required SyncEngine Engine { get; init; }
    public required CfProvider Provider { get; init; }
    public required LocalWatcher Watcher { get; init; }
    public required CancellationTokenSource Cts { get; init; }
    public Task? Loop { get; set; }
}

/// <summary>
/// Uygulamanın yaşam döngüsü (§2, §3, §8): giriş durumu, eşitleme kökü kaydı, motor + Cloud Files sağlayıcısı + izleyici,
/// motor istisnasında yeniden başlatma (dakikada en çok 3), hesaptan çıkış, klasör değişimi ve kaldırma (--unregister).
/// </summary>
internal sealed class AppHost : IDisposable
{
    private readonly bool _dev;
    private readonly ISecretStore _secrets = new DpapiSecretStore(AppPaths.Secrets);
    private readonly HttpClient _http;
    private TrayIcon? _tray;
    private readonly TrayNotifier _notifier;
    private SyncSession? _session;
    private string? _token;
    private UpdateService? _updates;
    private MainWindow? _status;
    private SettingsWindow? _settingsWindow;
    private LoginWindow? _login;
    private readonly List<DateTime> _restarts = [];

    public AppHost(bool dev)
    {
        _dev = dev;
        _http = CreateHttp();
        _notifier = new TrayNotifier(() => _tray, OnUi);
        Settings = AppSettings.Load(AppPaths.Settings);
    }

    public static HttpClient CreateHttp()
    {
        var handler = new SocketsHttpHandler
        {
            ConnectTimeout = TimeSpan.FromSeconds(15),
            PooledConnectionLifetime = TimeSpan.FromMinutes(5),
            AutomaticDecompression = DecompressionMethods.None,
        };
        var http = new HttpClient(handler) { Timeout = TimeSpan.FromMinutes(10) };
        http.DefaultRequestHeaders.UserAgent.ParseAdd($"Own/{Product.Version} (Windows)");
        return http;
    }

    public AppSettings Settings { get; private set; }
    public bool SignedIn => _token is not null && Settings.SignedIn;
    public bool Paused => Settings.Paused;
    public SyncStatus Status { get; private set; } = SyncStatus.Initial;
    public string? Detail { get; private set; }
    public UsageResult? Usage { get; private set; }
    public SyncEngine? Engine => _session?.Engine;
    public string SyncFolder => Settings.EffectiveSyncFolder(AppPaths.UserProfile);
    public INotifier Notifier => _notifier;

    /// <summary>Durum/hesap değişti (UI iş parçacığında).</summary>
    public event Action? Changed;

    public Uri Server => ServerAddress.Parse(Settings.ServerUrl, _dev);

    public ApiClient? Api => _token is null ? null : new ApiClient(_http, Server, () => _token);

    public ApiClient AnonymousApi(Uri server) => new(_http, server, () => null);

    public static void OnUi(Action a)
    {
        var d = Application.Current?.Dispatcher;
        if (d is null || d.CheckAccess()) a();
        else d.InvokeAsync(a);
    }

    // ================================================================== başlangıç

    public async Task StartAsync(bool background, bool updated)
    {
        Log.Cleanup();
        Log.Info($"Own {Product.Version} başlıyor");
        _tray = new TrayIcon(this);
        try
        {
            // İlk çalıştırma: kurulumdaki "Windows ile başlat" seçimi (HKCU Run) ayara aktarılır.
            if (!File.Exists(AppPaths.Settings)) SaveSettings(Settings with { StartWithWindows = AutoStart.IsEnabled() });
            AutoStart.Set(Settings.StartWithWindows);
        }
        catch (Exception e) when (e is UnauthorizedAccessException or IOException or System.Security.SecurityException)
        {
            Log.Warn("Otomatik başlatma ayarlanamadı: " + e.Message);
        }
        _token = _secrets.Load(AppPaths.TokenSecret);
        if (updated) _notifier.Notify(NoticeLevel.Info, Strings.AppName, string.Format(Strings.Updated, Product.Version));
        Refresh();
        if (SignedIn) await StartSyncAsync();
        else if (!background) ShowLogin();
        else _notifier.Notify(NoticeLevel.Info, Strings.AppName, Strings.TipSignedOut);
        _updates = new UpdateService(this);
        _updates.Start();
    }

    private void Refresh()
    {
        OnUi(() =>
        {
            _tray?.Show(Status, Detail, SignedIn);
            Changed?.Invoke();
        });
    }

    public void SaveSettings(AppSettings s)
    {
        Settings = s;
        s.Save(AppPaths.Settings);
        Refresh();
    }

    // ================================================================== eşitleme oturumu

    private SyncRootConfig ConfigFor(AppSettings s, string folder)
    {
        var server = ServerAddress.Parse(s.ServerUrl, _dev);
        var clsid = Guid.TryParse(s.NavPaneClsid, out var g) ? g : Guid.NewGuid();
        if (s.NavPaneClsid is null) SaveSettings(s with { NavPaneClsid = clsid.ToString("B") });
        return new SyncRootConfig(
            SyncRootId: s.RegisteredSyncRootId ?? SyncRootRegistrar.MakeId(s.UserEmail ?? "hesap", server.Host),
            Path: folder,
            DisplayName: Strings.NavName,
            IconResource: AppPaths.Exe + ",0",
            Version: Product.Version,
            RecycleBinUri: new Uri(server, "/app/#/trash"),
            Context: $"{server.GetLeftPart(UriPartial.Authority)}|{s.UserId}",
            NavPaneClsid: clsid,
            ProviderId: SyncRootRegistrar.OwnProviderId);
    }

    private string StatePath()
    {
        var dir = AppPaths.Account(Settings.UserEmail ?? "hesap", Server.Host);
        Directory.CreateDirectory(dir);
        return Path.Combine(dir, "state.db");
    }

    public async Task StartSyncAsync()
    {
        if (_session is not null || !SignedIn) return;
        var folder = SyncFolder;
        try
        {
            Directory.CreateDirectory(folder);
            var config = ConfigFor(Settings, folder);
            var reg = await SyncRootRegistrar.EnsureAsync(config);
            Log.Info($"Eşitleme kökü kaydı: {reg.Method}{(reg.Warning is null ? "" : " — " + reg.Warning)}");
            SaveSettings(Settings with { RegisteredSyncRoot = folder, RegisteredSyncRootId = config.SyncRootId });

            var api = Api!;
            var store = StateStore.Open(StatePath());
            var self = new SelfOps();
            var fs = new WindowsFileSystem(folder, self);
            var ph = new PlaceholderOps(folder);
            var engine = new SyncEngine(api, store, fs, ph, _notifier, SystemClock.Instance, new SyncOptions
            {
                MachineName = Environment.MachineName,
                Ignore = () => new IgnoreRules(Settings.IgnorePatterns),
                UploadBytesPerSec = () => Settings.UploadBytesPerSec,
                DownloadBytesPerSec = () => Settings.DownloadBytesPerSec,
                RootExists = () => Directory.Exists(folder),
            });
            var handler = new CfHandler(() => Api, engine.Post, engine.IsReadOnlyPath, () => engine.VirtualFolder, engine.CanDehydrate,
                (rel, e) => _notifier.Notify(NoticeLevel.Warning, Strings.AppName,
                    $"{Path.GetFileName(rel)} indirilemedi: {(e is ServerUnreachableException ? "sunucuya ulaşılamıyor" : e.Message)}"));
            var provider = new CfProvider(folder, handler);
            provider.Connect();
            var watcher = new LocalWatcher(folder, engine.Post, () => new IgnoreRules(Settings.IgnorePatterns), self);
            watcher.Start();
            engine.StatusChanged += (s, d) =>
            {
                Status = s;
                Detail = d;
                if (s.State == EngineState.SignedOut) OnUi(() => _ = HandleSignedOutAsync());
                Refresh();
            };
            engine.MassDeleteAsked += m => OnUi(() => AskMassDelete(m));
            if (Settings.Paused) engine.Pause();
            var session = new SyncSession
            {
                Config = config, Store = store, Engine = engine, Provider = provider, Watcher = watcher,
                Cts = new CancellationTokenSource(),
            };
            _session = session;
            session.Loop = Task.Run(() => RunEngineAsync(session));
            _ = RefreshUsageAsync();
        }
        catch (Exception e)
        {
            Log.Error("Eşitleme başlatılamadı", e);
            Status = new SyncStatus(EngineState.Error, LastError: "Eşitleme başlatılamadı: " + e.Message);
            _notifier.Notify(NoticeLevel.Error, Strings.AppName, Status.LastError!);
            await StopSyncAsync();
            Refresh();
        }
    }

    private async Task RunEngineAsync(SyncSession s)
    {
        while (!s.Cts.IsCancellationRequested)
        {
            try
            {
                await s.Engine.RunAsync(s.Cts.Token);
                return; // iptal ya da oturum kapandı
            }
            catch (OperationCanceledException) when (s.Cts.IsCancellationRequested)
            {
                return;
            }
            catch (Exception e)
            {
                Log.Error("Motor hatası", e);
                var now = DateTime.UtcNow;
                lock (_restarts)
                {
                    _restarts.RemoveAll(t => now - t > TimeSpan.FromMinutes(1));
                    _restarts.Add(now);
                    if (_restarts.Count > 3)
                    {
                        s.Engine.Pause();
                        Status = new SyncStatus(EngineState.Error, LastError: Strings.EngineCrashed);
                        _notifier.Notify(NoticeLevel.Error, Strings.AppName, Strings.EngineCrashed);
                        Refresh();
                        return;
                    }
                }
                await Task.Delay(TimeSpan.FromSeconds(5));
            }
        }
    }

    public async Task StopSyncAsync()
    {
        var s = _session;
        _session = null;
        if (s is null) return;
        s.Cts.Cancel();
        try
        {
            if (s.Loop is not null) await s.Loop;
        }
        catch (Exception e)
        {
            Log.Warn("Motor durdurulurken: " + e.Message);
        }
        s.Watcher.Dispose();
        s.Provider.Disconnect();
        s.Store.Dispose();
    }

    private async Task RefreshUsageAsync()
    {
        try
        {
            if (Api is { } api) Usage = await api.UsageAsync();
            Refresh();
        }
        catch (Exception e) when (e is ApiError or ServerUnreachableException)
        {
        }
    }

    // ================================================================== giriş / çıkış

    public void ShowLogin()
    {
        if (_login is { IsLoaded: true })
        {
            _login.Activate();
            return;
        }
        _login = new LoginWindow(this);
        _login.Show();
        _login.Activate();
    }

    /// <summary>Tarayıcıyla giriş onaylandı (§3.1 adım 5).</summary>
    public async Task CompleteLoginAsync(Uri server, string token, UserInfo user)
    {
        await StopSyncAsync();
        var sameAccount = Settings.UserId == user.Id && string.Equals(Settings.ServerUrl.TrimEnd('/'), server.GetLeftPart(UriPartial.Authority), StringComparison.OrdinalIgnoreCase);
        _secrets.Save(AppPaths.TokenSecret, token);
        _token = token;
        var s = Settings with
        {
            ServerUrl = server.GetLeftPart(UriPartial.Authority),
            UserId = user.Id,
            UserEmail = user.Email,
            UserName = user.Name,
            RegisteredSyncRootId = sameAccount ? Settings.RegisteredSyncRootId : null,
        };
        SaveSettings(s);
        Log.Info("Giriş yapıldı: kullanıcı " + user.Id);
        await StartSyncAsync();
    }

    /// <summary>401: eşitleme durur, token silinir, yerel dosyalara dokunulmaz.</summary>
    private async Task HandleSignedOutAsync()
    {
        if (_token is null) return;
        Log.Warn("Oturum kapandı (401)");
        await StopSyncAsync();
        _secrets.Delete(AppPaths.TokenSecret);
        _token = null;
        _notifier.Notify(NoticeLevel.Warning, Strings.AppName, Strings.SignedOutNotice);
        Refresh();
        ShowLogin();
    }

    /// <summary>Hesaptan çık (§4.1): motor dur → kök kaydı kaldır (hidrate dosyalar kalır) → token sil.</summary>
    public async Task SignOutAsync()
    {
        var config = _session?.Config ?? (Settings.RegisteredSyncRoot is { } root ? ConfigFor(Settings, root) : null);
        await StopSyncAsync();
        if (config is not null) Unregister(config);
        _secrets.Delete(AppPaths.TokenSecret);
        _token = null;
        TryDeleteState();
        SaveSettings(Settings with { UserId = null, UserEmail = null, UserName = null, RegisteredSyncRoot = null, RegisteredSyncRootId = null });
        Status = SyncStatus.Initial;
        Refresh();
    }

    private void TryDeleteState()
    {
        try
        {
            var p = StatePath();
            foreach (var f in new[] { p, p + "-wal", p + "-shm" })
                if (File.Exists(f)) File.Delete(f);
        }
        catch (IOException e)
        {
            Log.Warn("Durum veritabanı silinemedi: " + e.Message);
        }
    }

    private static void Unregister(SyncRootConfig config)
    {
        try
        {
            var r = SyncRootRegistrar.Unregister(config, removeDehydrated: true);
            Log.Info($"Kök kaydı kaldırıldı: {r.Reverted} dosya normal dosyaya döndü, {r.RemovedDehydrated} yer tutucu kaldırıldı");
            foreach (var w in r.Warnings) Log.Warn(w);
        }
        catch (Exception e)
        {
            Log.Error("Kök kaydı kaldırılamadı", e);
        }
    }

    /// <summary>Eşitleme klasörü değişti (§4.1): eski kök kaydı kaldırılır (dosyalar taşınmaz), yeni klasöre baştan eşitlenir.</summary>
    public async Task ChangeFolderAsync(string newFolder)
    {
        var old = _session?.Config;
        await StopSyncAsync();
        if (old is not null) Unregister(old);
        TryDeleteState();
        SaveSettings(Settings with { SyncFolder = newFolder, RegisteredSyncRoot = null, RegisteredSyncRootId = null });
        await StartSyncAsync();
    }

    /// <summary>Kaldırıcı (<c>--unregister</c>): kök kaydı ve kayıt defteri anahtarları temizlenir.</summary>
    public static int UnregisterForUninstall()
    {
        try
        {
            var s = AppSettings.Load(AppPaths.Settings);
            AutoStart.Set(false);
            if (s.RegisteredSyncRoot is { } root && s.RegisteredSyncRootId is { } id)
            {
                var clsid = Guid.TryParse(s.NavPaneClsid, out var g) ? g : Guid.Empty;
                Unregister(new SyncRootConfig(id, root, Strings.NavName, "", Product.Version, null, "", clsid, SyncRootRegistrar.OwnProviderId));
            }
            NavigationPane.RemoveStale();
            return 0;
        }
        catch (Exception e)
        {
            Log.Error("--unregister", e);
            return 1;
        }
    }

    // ================================================================== komutlar

    public void TogglePause()
    {
        if (_session is null) return;
        var paused = !Settings.Paused;
        if (paused) _session.Engine.Pause();
        else _session.Engine.Resume();
        try
        {
            _session.Provider.ReportSyncStatus(paused ? "Eşitleme duraklatıldı" : null, false);
        }
        catch (Exception e) when (e is CloudFilesException or IOException)
        {
        }
        SaveSettings(Settings with { Paused = paused });
    }

    public void SyncNow() => _session?.Engine.Post(new SyncTrigger.UserSyncNow());

    public void OpenFolder()
    {
        if (Directory.Exists(SyncFolder)) Shell("explorer.exe", SyncFolder);
    }

    public void OpenWeb() => OpenUrl(new Uri(Server, "/app/"));

    public static void OpenUrl(Uri url)
    {
        if (url.Scheme != Uri.UriSchemeHttps && !url.IsLoopback) return;
        Process.Start(new ProcessStartInfo(url.AbsoluteUri) { UseShellExecute = true });
    }

    /// <summary>Dosyayı Gezgin'de seçili göster.</summary>
    public void Reveal(string relPath)
    {
        var full = Path.Combine(SyncFolder, relPath);
        if (File.Exists(full) || Directory.Exists(full)) Shell("explorer.exe", "/select," + full);
        else OpenFolder();
    }

    private static void Shell(string exe, string arg)
    {
        var psi = new ProcessStartInfo(exe) { UseShellExecute = false };
        psi.ArgumentList.Add(arg);
        Process.Start(psi);
    }

    public void ShowStatus()
    {
        if (_status is not { IsLoaded: true }) _status = new MainWindow(this);
        _status.Show();
        if (_status.WindowState == WindowState.Minimized) _status.WindowState = WindowState.Normal;
        _status.Activate();
    }

    public void ShowSettings()
    {
        if (_settingsWindow is not { IsLoaded: true }) _settingsWindow = new SettingsWindow(this);
        _settingsWindow.Show();
        _settingsWindow.Activate();
    }

    public void ActivateFromSecondInstance()
    {
        if (SignedIn) ShowStatus();
        else ShowLogin();
    }

    private void AskMassDelete(AskMassDelete m)
    {
        var text = string.Format(m.Remote ? Strings.MassDeleteRemote : Strings.MassDeleteLocal, m.Count);
        var r = MessageBox.Show(text, Strings.AppName, MessageBoxButton.YesNo, MessageBoxImage.Warning, MessageBoxResult.No);
        _session?.Engine.AnswerMassDelete(r == MessageBoxResult.Yes);
    }

    /// <summary>Güncelleme kurulmadan önce: motoru durdur, DB'yi kapat.</summary>
    public Task PrepareForUpdateAsync() => StopSyncAsync();

    public bool IsBusy => Status.State == EngineState.Syncing;

    public void Exit()
    {
        _ = ExitAsync();
    }

    private async Task ExitAsync()
    {
        await StopSyncAsync();
        Dispose();
        Application.Current.Shutdown();
    }

    public void Dispose()
    {
        _updates?.Dispose();
        _tray?.Dispose();
        _tray = null;
    }
}
