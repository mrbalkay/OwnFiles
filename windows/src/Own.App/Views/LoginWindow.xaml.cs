using System.Windows;
using System.Windows.Media;
using System.Windows.Threading;
using Own.Core.Api;

namespace Own.App.Views;

/// <summary>Tarayıcıyla giriş (§3.1): kod gösterilir, tarayıcı açılır, <c>poll</c> ile onay beklenir.</summary>
public partial class LoginWindow : Window
{
    private readonly AppHost _host;
    private CancellationTokenSource? _cts;
    private readonly DispatcherTimer _timer = new() { Interval = TimeSpan.FromSeconds(1) };
    private DateTime _deadline;

    internal LoginWindow(AppHost host)
    {
        InitializeComponent();
        _host = host;
        Intro.Text = Strings.LoginIntro;
        ServerLabel.Text = Strings.LoginServer;
        ServerBox.Text = host.Settings.ServerUrl;
        LoginButton.Content = Strings.LoginButton;
        CancelButton.Content = Strings.Cancel;
        CodeHint.Text = Strings.LoginWaiting;
        _timer.Tick += (_, _) =>
        {
            var left = _deadline - DateTime.UtcNow;
            if (left < TimeSpan.Zero) left = TimeSpan.Zero;
            Countdown.Text = string.Format(Strings.LoginCountdown, left.ToString(@"m\:ss"));
        };
        Closed += (_, _) =>
        {
            _cts?.Cancel();
            _timer.Stop();
        };
    }

    private void Show(string text, bool error)
    {
        Message.Text = text;
        Message.Foreground = error ? Brushes.Firebrick : Brushes.ForestGreen;
        Message.Visibility = Visibility.Visible;
    }

    private async void OnLogin(object sender, RoutedEventArgs e)
    {
        Uri server;
        try
        {
            server = ServerAddress.Parse(ServerBox.Text.Trim());
        }
        catch (Exception ex) when (ex is FormatException or ArgumentException or UriFormatException)
        {
            Show(Strings.LoginBadServer, true);
            return;
        }
        _cts?.Cancel();
        _cts = new CancellationTokenSource();
        var ct = _cts.Token;
        LoginButton.IsEnabled = false;
        ServerBox.IsEnabled = false;
        Message.Visibility = Visibility.Collapsed;
        try
        {
            var login = new DesktopLogin(_host.AnonymousApi(server));
            var start = await login.StartAsync(Environment.MachineName, ct);
            CodeText.Text = start.UserCode;
            CodePanel.Visibility = Visibility.Visible;
            _deadline = DateTime.UtcNow + start.ExpiresIn;
            _timer.Start();
            AppHost.OpenUrl(start.LoginUrl);
            var result = await login.PollUntilDoneAsync(start, ct);
            _timer.Stop();
            switch (result)
            {
                case LoginResult.Approved a:
                    Show(string.Format(Strings.LoginDone, string.IsNullOrEmpty(a.User.Email) ? a.User.Name : a.User.Email), false);
                    await _host.CompleteLoginAsync(server, a.Token, a.User);
                    await Task.Delay(1200, CancellationToken.None);
                    Close();
                    return;
                case LoginResult.Denied:
                    Show(Strings.LoginDenied, true);
                    break;
                case LoginResult.Used:
                    Show(Strings.LoginUsed, true);
                    break;
                default:
                    Show(Strings.LoginExpired, true);
                    break;
            }
        }
        catch (OperationCanceledException)
        {
            return;
        }
        catch (ServerUnreachableException)
        {
            Show(ServerUnreachableException.UserMessage, true);
        }
        catch (ApiError ex) when (ex.Status == 429)
        {
            Show("Çok fazla deneme yapıldı; birkaç dakika sonra yeniden deneyin.", true);
        }
        catch (Exception ex) when (ex is ApiError or InvalidOperationException)
        {
            Show(ex.Message, true);
        }
        _timer.Stop();
        CodePanel.Visibility = Visibility.Collapsed;
        LoginButton.Content = Strings.Retry;
        LoginButton.IsEnabled = true;
        ServerBox.IsEnabled = true;
    }

    private void OnCancel(object sender, RoutedEventArgs e) => Close();
}
