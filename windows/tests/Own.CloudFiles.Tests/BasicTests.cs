using System.Text;
using Microsoft.Win32;

namespace Own.CloudFiles.Tests;

/// <summary>Yalnız Windows'ta çalışır (CI: windows-latest). Gerçek HKCU'ya değil, geçici bir alt anahtara yazar.</summary>
public class BasicTests
{
    [Fact]
    public void FileIdentity_GidisDonus()
    {
        var id = FileIdentity.Encode("abc-123", 42);
        Assert.Equal(("abc-123", 42L), FileIdentity.Decode(id));
        Assert.True(FileIdentity.IsSharedRoot(FileIdentity.EncodeSharedRoot()));
        Assert.False(FileIdentity.IsSharedRoot(id));
        Assert.Null(FileIdentity.Decode(Encoding.UTF8.GetBytes("bozuk")));
    }

    [Fact]
    public void Dpapi_Sakla_Oku_Sil()
    {
        var dir = Path.Combine(Path.GetTempPath(), "own-dpapi-" + Guid.NewGuid().ToString("N"));
        try
        {
            var s = new DpapiSecretStore(dir);
            Assert.Null(s.Load("account"));
            s.Save("account", "gizli-token");
            Assert.Equal("gizli-token", s.Load("account"));
            Assert.DoesNotContain("gizli-token", Encoding.UTF8.GetString(File.ReadAllBytes(Path.Combine(dir, "account.dat"))));
            s.Delete("account");
            Assert.Null(s.Load("account"));
        }
        finally
        {
            if (Directory.Exists(dir)) Directory.Delete(dir, true);
        }
    }

    [Fact]
    public void GezintiBolmesi_Ekle_Var_Kaldir()
    {
        var sub = @"Software\OwnTests\" + Guid.NewGuid().ToString("N");
        using var fake = Registry.CurrentUser.CreateSubKey(sub);
        try
        {
            var clsid = Guid.NewGuid();
            NavigationPane.Add(clsid, "Own", @"C:\Users\x\OwnFiles", @"C:\x\Own.exe,0", fake);
            Assert.True(NavigationPane.Exists(clsid, fake));
            Assert.Equal(0, NavigationPane.RemoveStale(clsid, fake)); // tutulan silinmez
            NavigationPane.Remove(clsid, fake);
            Assert.False(NavigationPane.Exists(clsid, fake));
        }
        finally
        {
            Registry.CurrentUser.DeleteSubKeyTree(sub, throwOnMissingSubKey: false);
        }
    }
}
