using System.Diagnostics;
using System.Windows;
using Own.Core;
using Own.Core.Platform;
using Own.Core.Update;

namespace Own.App;

/// <summary>
/// Kendini güncelleme (§7): açılıştan 60 sn sonra ve 6 saatte bir <c>desktop/update</c>; sha256 doğrulanmış kurulum
/// dosyası sessiz kipte (<c>ArgumentList</c>, kabuksuz) çalıştırılır ve uygulama çıkar. Eşitleme sürüyorsa en çok 30 dk beklenir.
/// </summary>
internal sealed class UpdateService(AppHost host) : IDisposable
{
    private static readonly TimeSpan FirstDelay = TimeSpan.FromSeconds(60);
    private static readonly TimeSpan Interval = TimeSpan.FromHours(6);
    private static readonly TimeSpan MaxBusyWait = TimeSpan.FromMinutes(30);
    private readonly CancellationTokenSource _cts = new();
    private int _running;

    public UpdateReady? Ready { get; private set; }
    public string? LastError { get; private set; }
    public DateTimeOffset? LastCheck { get; private set; }

    public void Start() => _ = Task.Run(LoopAsync);

    private async Task LoopAsync()
    {
        try
        {
            await Task.Delay(FirstDelay, _cts.Token);
            while (!_cts.IsCancellationRequested)
            {
                await CheckAsync(install: host.Settings.AutoUpdate);
                await Task.Delay(Interval, _cts.Token);
            }
        }
        catch (OperationCanceledException)
        {
        }
    }

    /// <summary>Denetle ve indir; <paramref name="install"/> doğruysa kur.</summary>
    public async Task<UpdateReady?> CheckAsync(bool install)
    {
        if (Interlocked.Exchange(ref _running, 1) == 1) return Ready;
        try
        {
            var api = host.Api;
            if (api is null) return null;
            var checker = new UpdateChecker(api, Product.Version, AppPaths.Updates);
            var ready = await checker.CheckAndDownloadAsync(_cts.Token);
            LastCheck = DateTimeOffset.UtcNow;
            LastError = checker.LastError;
            if (checker.LastError is not null) Log.Warn("Güncelleme denetimi: " + checker.LastError);
            if (ready is null) return null;
            Ready = ready;
            Log.Info($"Güncelleme hazır: {ready.Version}");
            if (install) await InstallAsync(ready);
            else host.Notifier.Notify(NoticeLevel.Info, Strings.AppName, string.Format(Strings.UpdateAvailable, ready.Version));
            return ready;
        }
        catch (Exception e) when (e is not OperationCanceledException)
        {
            LastError = e.Message;
            Log.Warn("Güncelleme denetimi başarısız: " + e.Message);
            return null;
        }
        finally
        {
            Interlocked.Exchange(ref _running, 0);
        }
    }

    public async Task InstallAsync(UpdateReady ready)
    {
        var waited = TimeSpan.Zero;
        while (host.IsBusy && waited < MaxBusyWait)
        {
            await Task.Delay(TimeSpan.FromSeconds(30), _cts.Token);
            waited += TimeSpan.FromSeconds(30);
        }
        if (!File.Exists(ready.InstallerPath)) return;
        host.Notifier.Notify(NoticeLevel.Info, Strings.AppName, string.Format(Strings.UpdateInstalling, ready.Version));
        Log.Info($"Güncelleme kuruluyor: {ready.Version}");
        await host.PrepareForUpdateAsync();
        var psi = new ProcessStartInfo(ready.InstallerPath) { UseShellExecute = false };
        foreach (var a in new[] { "/VERYSILENT", "/SUPPRESSMSGBOXES", "/NORESTART", "/CLOSEAPPLICATIONS", "/LAUNCHAFTER=1" })
            psi.ArgumentList.Add(a);
        Process.Start(psi);
        AppHost.OnUi(() =>
        {
            host.Dispose();
            Application.Current.Shutdown();
        });
    }

    public void Dispose() => _cts.Cancel();
}
