using System.Globalization;
using System.Windows;
using Microsoft.Win32;
using Own.Core;
using Own.Core.Api;

namespace Own.App.Views;

/// <summary>Ayarlar (§8): eşitleme klasörü, Windows ile başlat, bant genişliği, göz ardı kalıpları, güncelleme, sunucu, hesaptan çık.</summary>
public partial class SettingsWindow : Window
{
    private readonly AppHost _host;

    internal SettingsWindow(AppHost host)
    {
        InitializeComponent();
        _host = host;
        Load();
    }

    private void Load()
    {
        var s = _host.Settings;
        FolderBox.Text = _host.SyncFolder;
        StartWithWindows.IsChecked = s.StartWithWindows;
        AutoUpdate.IsChecked = s.AutoUpdate;
        UploadBox.Text = s.UploadLimitKBps.ToString(CultureInfo.InvariantCulture);
        DownloadBox.Text = s.DownloadLimitKBps.ToString(CultureInfo.InvariantCulture);
        IgnoreBox.Text = string.Join(Environment.NewLine, s.IgnorePatterns);
        ServerBox.Text = s.ServerUrl;
        VersionText.Text = "Sürüm " + Product.Version;
        SignOutButton.IsEnabled = _host.SignedIn;
        ChangeFolderButton.IsEnabled = _host.SignedIn;
    }

    private void Error(string text)
    {
        Message.Text = text;
        Message.Visibility = Visibility.Visible;
    }

    private async void OnSave(object sender, RoutedEventArgs e)
    {
        if (!int.TryParse(UploadBox.Text.Trim(), NumberStyles.None, CultureInfo.InvariantCulture, out var up)
            || !int.TryParse(DownloadBox.Text.Trim(), NumberStyles.None, CultureInfo.InvariantCulture, out var down))
        {
            Error("Bant genişliği 0 ya da pozitif bir tam sayı olmalı.");
            return;
        }
        Uri server;
        try
        {
            server = ServerAddress.Parse(ServerBox.Text.Trim());
        }
        catch (FormatException ex)
        {
            Error(ex.Message);
            return;
        }
        var s = _host.Settings;
        var serverUrl = server.GetLeftPart(UriPartial.Authority);
        var serverChanged = !string.Equals(serverUrl, s.ServerUrl.TrimEnd('/'), StringComparison.OrdinalIgnoreCase);
        if (serverChanged && _host.SignedIn
            && MessageBox.Show(Strings.ServerChangeConfirm, Strings.AppName, MessageBoxButton.YesNo, MessageBoxImage.Question) != MessageBoxResult.Yes)
            return;
        var patterns = IgnoreBox.Text.Split(['\r', '\n'], StringSplitOptions.RemoveEmptyEntries | StringSplitOptions.TrimEntries).ToList();
        var startWithWindows = StartWithWindows.IsChecked == true;
        try
        {
            AutoStart.Set(startWithWindows);
        }
        catch (Exception ex) when (ex is UnauthorizedAccessException or System.Security.SecurityException)
        {
            Error("Otomatik başlatma ayarlanamadı: " + ex.Message);
        }
        if (serverChanged && _host.SignedIn)
        {
            await _host.SignOutAsync();
            _host.SaveSettings(_host.Settings with { ServerUrl = serverUrl });
        }
        _host.SaveSettings(_host.Settings with
        {
            ServerUrl = serverUrl,
            StartWithWindows = startWithWindows,
            AutoUpdate = AutoUpdate.IsChecked == true,
            UploadLimitKBps = up,
            DownloadLimitKBps = down,
            IgnorePatterns = patterns,
        });
        if (serverChanged) _host.ShowLogin();
        Close();
    }

    private async void OnChangeFolder(object sender, RoutedEventArgs e)
    {
        var dlg = new OpenFolderDialog { Title = "Eşitleme klasörünü seçin", InitialDirectory = AppPaths.UserProfile };
        if (dlg.ShowDialog(this) != true) return;
        var folder = dlg.FolderName;
        if (string.Equals(Path.GetFullPath(folder).TrimEnd('\\'), Path.GetFullPath(_host.SyncFolder).TrimEnd('\\'), StringComparison.OrdinalIgnoreCase))
            return;
        if (Directory.Exists(folder) && Directory.EnumerateFileSystemEntries(folder).Any())
        {
            Error("Seçilen klasör boş olmalı.");
            return;
        }
        if (MessageBox.Show(Strings.FolderChangeConfirm, Strings.AppName, MessageBoxButton.YesNo, MessageBoxImage.Question) != MessageBoxResult.Yes)
            return;
        IsEnabled = false;
        await _host.ChangeFolderAsync(folder);
        IsEnabled = true;
        FolderBox.Text = _host.SyncFolder;
    }

    private async void OnCheckUpdate(object sender, RoutedEventArgs e)
    {
        UpdateButton.IsEnabled = false;
        VersionText.Text = "Denetleniyor…";
        var svc = new UpdateService(_host);
        var ready = await svc.CheckAsync(install: false);
        if (ready is null)
        {
            VersionText.Text = svc.LastError is { } err ? "Denetlenemedi: " + err : $"Sürüm {Product.Version} — güncel";
            UpdateButton.IsEnabled = true;
            return;
        }
        VersionText.Text = $"Own {ready.Version} hazır";
        if (MessageBox.Show($"Own {ready.Version} yüklensin mi? Uygulama yeniden başlatılır.", Strings.AppName,
                MessageBoxButton.YesNo, MessageBoxImage.Question) == MessageBoxResult.Yes)
            await svc.InstallAsync(ready);
        UpdateButton.IsEnabled = true;
    }

    private async void OnSignOut(object sender, RoutedEventArgs e)
    {
        if (MessageBox.Show(Strings.SignOutConfirm, Strings.AppName, MessageBoxButton.YesNo, MessageBoxImage.Warning) != MessageBoxResult.Yes)
            return;
        IsEnabled = false;
        await _host.SignOutAsync();
        IsEnabled = true;
        Close();
        _host.ShowLogin();
    }

    private void OnClose(object sender, RoutedEventArgs e) => Close();
}
