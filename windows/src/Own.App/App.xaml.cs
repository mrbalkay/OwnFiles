using System.Windows;
using System.Windows.Threading;

namespace Own.App;

/// <summary>
/// Giriş noktası. Komut satırı: <c>--background</c> (pencere açmadan tepsi), <c>--updated</c> (güncelleme bildirimi),
/// <c>--unregister</c> (kaldırıcı: kayıt/anahtar temizliği, sonra çık), <c>--dev</c> (localhost http izni).
/// </summary>
public partial class App : Application
{
    private SingleInstance? _single;
    private AppHost? _host;

    protected override async void OnStartup(StartupEventArgs e)
    {
        base.OnStartup(e);
        var args = e.Args.Select(a => a.ToLowerInvariant()).ToHashSet();
        if (args.Contains("--unregister"))
        {
            Shutdown(AppHost.UnregisterForUninstall());
            return;
        }
        _single = SingleInstance.TryAcquire();
        if (_single is null)
        {
            SingleInstance.SignalFirst("activate");
            Shutdown(0);
            return;
        }
        DispatcherUnhandledException += OnUnhandled;
        AppDomain.CurrentDomain.UnhandledException += (_, ev) => Log.Error("İşlenmeyen istisna", ev.ExceptionObject as Exception);
        TaskScheduler.UnobservedTaskException += (_, ev) =>
        {
            Log.Error("Gözlenmeyen görev istisnası", ev.Exception);
            ev.SetObserved();
        };
        _host = new AppHost(args.Contains("--dev"));
        _single.Listen(_ => AppHost.OnUi(() => _host.ActivateFromSecondInstance()));
        await _host.StartAsync(args.Contains("--background"), args.Contains("--updated"));
    }

    private static void OnUnhandled(object sender, DispatcherUnhandledExceptionEventArgs e)
    {
        Log.Error("Arayüz istisnası", e.Exception);
        e.Handled = true;
    }

    protected override void OnExit(ExitEventArgs e)
    {
        _host?.Dispose();
        _single?.Dispose();
        base.OnExit(e);
    }
}
