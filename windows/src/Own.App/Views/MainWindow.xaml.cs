using System.Globalization;
using System.Windows;
using System.Windows.Threading;
using Own.Core.Model;
using Own.Core.Sync;

namespace Own.App.Views;

/// <summary>Durum penceresi (§8): hesap, kota, eşitleme durumu, son etkinlik, hatalar.</summary>
public partial class MainWindow : Window
{
    private readonly AppHost _host;
    private readonly DispatcherTimer _timer = new() { Interval = TimeSpan.FromSeconds(2) };

    public sealed record ActivityRow(string When, string Kind, string Path, string RelPath);

    public sealed record ErrorRow(string Path, string Message);

    internal MainWindow(AppHost host)
    {
        InitializeComponent();
        _host = host;
        SyncButton.Content = Strings.MenuSyncNow;
        FolderButton.Content = Strings.MenuOpenFolder;
        WebButton.Content = Strings.MenuOpenWeb;
        SettingsButton.Content = Strings.MenuSettings;
        RetryButton.Content = Strings.Retry;
        host.Changed += Render;
        _timer.Tick += (_, _) => Render();
        _timer.Start();
        Closed += (_, _) =>
        {
            host.Changed -= Render;
            _timer.Stop();
        };
        Render();
    }

    private static string KindText(string kind) => kind switch
    {
        ActivityKinds.Uploaded => "Yüklendi",
        ActivityKinds.Downloaded => "İndirildi",
        ActivityKinds.Trashed => "Silindi (çöpe)",
        ActivityKinds.Removed => "Kaldırıldı",
        ActivityKinds.Moved => "Taşındı",
        ActivityKinds.Conflict => "Çakışma",
        ActivityKinds.Error => "Hata",
        _ => kind,
    };

    private static string StateText(EngineState s) => s switch
    {
        EngineState.Idle => Strings.StateIdle,
        EngineState.Syncing => Strings.StateSyncing,
        EngineState.Paused => Strings.StatePaused,
        EngineState.Offline => Strings.StateOffline,
        EngineState.Error => Strings.StateError,
        EngineState.SignedOut => Strings.StateSignedOut,
        EngineState.RootMissing => Strings.StateRootMissing,
        _ => Strings.StateStarting,
    };

    private void Render()
    {
        var s = _host.Settings;
        AccountName.Text = _host.SignedIn ? s.UserName ?? s.UserEmail ?? "" : Strings.TipSignedOut;
        AccountDetail.Text = _host.SignedIn ? $"{s.UserEmail} · {s.ServerUrl}" : s.ServerUrl;
        if (_host.Usage is { } u)
        {
            var quota = u.QuotaBytes is > 0 ? u.QuotaBytes.Value : 0;
            Quota.Value = quota > 0 ? Math.Min(100, u.UsedBytes * 100.0 / quota) : 0;
            QuotaText.Text = quota > 0 ? $"{Size(u.UsedBytes)} / {Size(quota)} kullanılıyor" : $"{Size(u.UsedBytes)} kullanılıyor";
        }
        else
        {
            Quota.Value = 0;
            QuotaText.Text = "";
        }
        var st = _host.Status;
        StateLabel.Text = _host.SignedIn ? StateText(st.State) : Strings.StateSignedOut;
        DetailText.Text = st.State == EngineState.Syncing ? _host.Detail ?? "" :
            st.QuotaFull ? "Depolama alanı dolu — yüklemeler durduruldu" :
            st.LastError ?? (st.LastSync is { } at ? "Son eşitleme: " + at.ToLocalTime().ToString("dd.MM.yyyy HH:mm", CultureInfo.GetCultureInfo("tr-TR")) : "");
        PauseButton.Content = _host.Paused ? Strings.MenuResume : Strings.MenuPause;
        PauseButton.IsEnabled = SyncButton.IsEnabled = _host.SignedIn;

        var engine = _host.Engine;
        var tr = CultureInfo.GetCultureInfo("tr-TR");
        ActivityList.ItemsSource = engine?.RecentActivity
            .Select(a => new ActivityRow(a.At.ToLocalTime().ToString("dd.MM HH:mm", tr), KindText(a.Kind),
                a.Detail is { Length: > 0 } d ? $"{a.RelPath} — {d}" : a.RelPath, a.RelPath))
            .ToList();
        var errors = engine?.Errors.Select(e => new ErrorRow(e.RelPath, e.Error ?? "")).ToList();
        ErrorList.ItemsSource = errors;
        RetryButton.IsEnabled = errors is { Count: > 0 };
    }

    private static string Size(long bytes)
    {
        string[] units = ["B", "KB", "MB", "GB", "TB"];
        double v = bytes;
        var i = 0;
        while (v >= 1024 && i < units.Length - 1)
        {
            v /= 1024;
            i++;
        }
        return v.ToString(i == 0 ? "0" : "0.#", CultureInfo.GetCultureInfo("tr-TR")) + " " + units[i];
    }

    private void OnPause(object sender, RoutedEventArgs e) => _host.TogglePause();

    private void OnSyncNow(object sender, RoutedEventArgs e) => _host.SyncNow();

    private void OnFolder(object sender, RoutedEventArgs e) => _host.OpenFolder();

    private void OnWeb(object sender, RoutedEventArgs e) => _host.OpenWeb();

    private void OnSettings(object sender, RoutedEventArgs e) => _host.ShowSettings();

    private void OnRetry(object sender, RoutedEventArgs e) => _host.Engine?.RetryErrors();

    private void OnActivityOpen(object sender, System.Windows.Input.MouseButtonEventArgs e)
    {
        if (ActivityList.SelectedItem is ActivityRow r) _host.Reveal(r.RelPath);
    }

    private void OnErrorOpen(object sender, System.Windows.Input.MouseButtonEventArgs e)
    {
        if (ErrorList.SelectedItem is ErrorRow r) _host.Reveal(r.Path);
    }
}
