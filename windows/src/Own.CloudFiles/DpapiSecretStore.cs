using System.Security.Cryptography;
using System.Text;
using Own.Core.Platform;

namespace Own.CloudFiles;

/// <summary>
/// Gizli bilgi deposu: Windows DPAPI (<see cref="DataProtectionScope.CurrentUser"/>, ek entropi "Own.v1"). Her değer
/// <c>&lt;klasör&gt;\&lt;ad&gt;.dat</c> dosyasında; yalnız bu Windows kullanıcısı çözebilir.
/// </summary>
public sealed class DpapiSecretStore(string directory) : ISecretStore
{
    private static readonly byte[] Entropy = Encoding.UTF8.GetBytes("Own.v1");

    private string PathOf(string name)
    {
        if (name.Length == 0 || name.Any(c => !(char.IsAsciiLetterOrDigit(c) || c is '-' or '_' or '.')))
            throw new ArgumentException("Geçersiz gizli bilgi adı", nameof(name));
        return Path.Combine(directory, name + ".dat");
    }

    public string? Load(string name)
    {
        var path = PathOf(name);
        if (!File.Exists(path)) return null;
        try
        {
            var plain = ProtectedData.Unprotect(File.ReadAllBytes(path), Entropy, DataProtectionScope.CurrentUser);
            return Encoding.UTF8.GetString(plain);
        }
        catch (CryptographicException)
        {
            return null; // başka kullanıcı/makine ya da bozuk dosya
        }
    }

    public void Save(string name, string secret)
    {
        Directory.CreateDirectory(directory);
        var path = PathOf(name);
        var data = ProtectedData.Protect(Encoding.UTF8.GetBytes(secret), Entropy, DataProtectionScope.CurrentUser);
        var tmp = path + ".tmp";
        File.WriteAllBytes(tmp, data);
        File.Move(tmp, path, overwrite: true);
    }

    public void Delete(string name)
    {
        var path = PathOf(name);
        if (File.Exists(path)) File.Delete(path);
    }
}
