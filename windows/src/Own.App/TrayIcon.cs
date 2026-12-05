using Own.Core.Platform;
using Own.Core.Sync;
using Forms = System.Windows.Forms;

namespace Own.App;

/// <summary>Tepsi simgesi (§8): durum simgesi + ipucu, sağ tık menüsü, balon bildirimleri.</summary>
internal sealed class TrayIcon : IDisposable
{
    private readonly Forms.NotifyIcon _icon;
    private readonly Forms.ToolStripMenuItem _pause;
    private readonly Forms.ToolStripMenuItem _signIn;
    private readonly Dictionary<string, System.Drawing.Icon> _icons = new();
    private readonly AppHost _host;

    public TrayIcon(AppHost host)
    {
        _host = host;
        var menu = new Forms.ContextMenuStrip();
        menu.Items.Add(Strings.MenuOpenFolder, null, (_, _) => host.OpenFolder());
        menu.Items.Add(Strings.MenuOpenWeb, null, (_, _) => host.OpenWeb());
        menu.Items.Add(new Forms.ToolStripSeparator());
        _pause = new Forms.ToolStripMenuItem(Strings.MenuPause, null, (_, _) => host.TogglePause());
        menu.Items.Add(_pause);
        menu.Items.Add(Strings.MenuSyncNow, null, (_, _) => host.SyncNow());
        menu.Items.Add(new Forms.ToolStripSeparator());
        _signIn = new Forms.ToolStripMenuItem(Strings.MenuSignIn, null, (_, _) => host.ShowLogin());
        menu.Items.Add(_signIn);
        menu.Items.Add(Strings.MenuStatus, null, (_, _) => host.ShowStatus());
        menu.Items.Add(Strings.MenuSettings, null, (_, _) => host.ShowSettings());
        menu.Items.Add(new Forms.ToolStripSeparator());
        menu.Items.Add(Strings.MenuExit, null, (_, _) => host.Exit());
        menu.Opening += (_, _) => RefreshMenu();

        _icon = new Forms.NotifyIcon
        {
            Icon = Load("own.ico"),
            Text = Strings.TipStarting,
            ContextMenuStrip = menu,
            Visible = true,
        };
        _icon.MouseClick += (_, e) =>
        {
            if (e.Button == Forms.MouseButtons.Left) host.ShowStatus();
        };
        _icon.BalloonTipClicked += (_, _) => host.ShowStatus();
    }

    private void RefreshMenu()
    {
        _pause.Text = _host.Paused ? Strings.MenuResume : Strings.MenuPause;
        _pause.Enabled = _host.SignedIn;
        _signIn.Visible = !_host.SignedIn;
    }

    private System.Drawing.Icon Load(string name)
    {
        if (_icons.TryGetValue(name, out var i)) return i;
        using var s = typeof(TrayIcon).Assembly.GetManifestResourceStream("Own.App.Assets." + name)
            ?? throw new FileNotFoundException(name);
        var size = Forms.SystemInformation.SmallIconSize;
        i = new System.Drawing.Icon(s, size);
        _icons[name] = i;
        return i;
    }

    public void Show(SyncStatus s, string? detail, bool signedIn)
    {
        var (icon, tip) = !signedIn
            ? ("own-error.ico", Strings.TipSignedOut)
            : s.State switch
            {
                EngineState.Idle => ("own-ok.ico", Strings.TipSynced),
                EngineState.Syncing => ("own-sync.ico", detail is { Length: > 0 } d ? "Own — " + d : Strings.TipSyncing),
                EngineState.Paused => ("own-pause.ico", Strings.TipPaused),
                EngineState.Offline => ("own-error.ico", Strings.TipOffline),
                EngineState.SignedOut => ("own-error.ico", Strings.TipSignedOut),
                EngineState.RootMissing => ("own-error.ico", Strings.TipRootMissing),
                EngineState.Error => ("own-error.ico", s.LastError is { } e ? "Own — " + e : Strings.TipError),
                _ => ("own.ico", Strings.TipStarting),
            };
        _icon.Icon = Load(icon);
        _icon.Text = tip.Length > 127 ? tip[..127] : tip; // NotifyIcon sınırı
    }

    public void Balloon(NoticeLevel level, string title, string message)
    {
        var tipIcon = level switch
        {
            NoticeLevel.Error => Forms.ToolTipIcon.Error,
            NoticeLevel.Warning => Forms.ToolTipIcon.Warning,
            _ => Forms.ToolTipIcon.Info,
        };
        _icon.ShowBalloonTip(5000, title, message, tipIcon);
    }

    public void Dispose()
    {
        _icon.Visible = false;
        _icon.Dispose();
        foreach (var i in _icons.Values) i.Dispose();
    }
}

/// <summary>Bildirimler tepsi balonu olarak; aynı başlık+metin 10 sn içinde bir kez (sel önleme, §8).</summary>
internal sealed class TrayNotifier(Func<TrayIcon?> tray, Action<Action> onUi) : INotifier
{
    private readonly Dictionary<string, DateTime> _last = new();
    private readonly Lock _lock = new();

    public void Notify(NoticeLevel level, string title, string message)
    {
        Log.Info($"Bildirim [{level}] {title}: {message}");
        var key = level + "|" + title + "|" + message;
        lock (_lock)
        {
            var now = DateTime.UtcNow;
            if (_last.TryGetValue(key, out var at) && now - at < TimeSpan.FromSeconds(10)) return;
            _last[key] = now;
            if (_last.Count > 500) _last.Clear();
        }
        onUi(() => tray()?.Balloon(level, title, message));
    }
}
