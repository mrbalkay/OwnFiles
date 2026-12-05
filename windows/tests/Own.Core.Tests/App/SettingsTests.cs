using Own.Core.Rules;
using Own.Core.Settings;
using Own.Core.Tests.Fakes;

namespace Own.Core.Tests.App;

public class SettingsTests
{
    [Fact]
    public void Defaults_ServerAndFolderAndIgnore()
    {
        var s = new AppSettings();
        Assert.Equal("https://balkays.taild9431e.ts.net:8444", s.ServerUrl);
        Assert.Equal(Path.Combine("/home/u", "OwnFiles"), s.EffectiveSyncFolder("/home/u"));
        Assert.Equal(IgnoreRules.Defaults, s.IgnorePatterns);
        Assert.True(s.StartWithWindows);
        Assert.True(s.AutoUpdate);
        Assert.False(s.SignedIn);
        Assert.Equal(0, s.UploadBytesPerSec);
    }

    [Fact]
    public void RoundTrip_PreservesAllFields()
    {
        using var dir = new TempDir();
        var path = Path.Combine(dir.Path, "sub", "settings.json");
        var s = new AppSettings
        {
            ServerUrl = "https://example.test:8444",
            SyncFolder = @"D:\Bulut",
            StartWithWindows = false,
            UploadLimitKBps = 512,
            DownloadLimitKBps = 2048,
            IgnorePatterns = ["*.bak", "node_modules/"],
            AutoUpdate = false,
            Paused = true,
            UserId = 7,
            UserEmail = "ayse@example.test",
            UserName = "Ayşe",
            NavPaneClsid = "{0F0A1B2C-0000-4000-8000-000000000001}",
        };
        s.Save(path);
        var back = AppSettings.Load(path);
        Assert.Equal(s with { IgnorePatterns = back.IgnorePatterns }, back);
        Assert.Equal(["*.bak", "node_modules/"], back.IgnorePatterns);
        Assert.Equal(512 * 1024, back.UploadBytesPerSec);
        Assert.Equal(@"D:\Bulut", back.EffectiveSyncFolder("/home/u"));
        Assert.Contains("\"server_url\"", File.ReadAllText(path));
    }

    [Fact]
    public void Missing_ReturnsDefaults()
    {
        using var dir = new TempDir();
        Assert.Equal(Product.DefaultServer, AppSettings.Load(Path.Combine(dir.Path, "yok.json")).ServerUrl);
    }

    [Fact]
    public void Corrupt_ReturnsDefaultsAndKeepsCopy()
    {
        using var dir = new TempDir();
        var path = Path.Combine(dir.Path, "settings.json");
        File.WriteAllText(path, "{ bozuk");
        var s = AppSettings.Load(path);
        Assert.Equal(Product.DefaultServer, s.ServerUrl);
        Assert.True(File.Exists(path + ".bad"));
    }

    [Fact]
    public void Load_NormalizesValues()
    {
        using var dir = new TempDir();
        var path = Path.Combine(dir.Path, "settings.json");
        File.WriteAllText(path, """{"server_url":" https://x.test/ ","upload_limit_kbps":-5,"ignore_patterns":["  a  ",""]}""");
        var s = AppSettings.Load(path);
        Assert.Equal("https://x.test", s.ServerUrl);
        Assert.Equal(0, s.UploadLimitKBps);
        Assert.Equal(["a"], s.IgnorePatterns);
    }
}
