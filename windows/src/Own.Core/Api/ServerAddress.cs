namespace Own.Core.Api;

/// <summary>Sunucu adresi kuralları: yalnız <c>https://</c> (geliştirme bayrağıyla <c>http://localhost</c>).</summary>
public static class ServerAddress
{
    /// <summary>Kullanıcının yazdığı adresi doğrular ve <c>scheme://host[:port][/yol]</c> biçimine getirir (sonda <c>/</c> yok).</summary>
    public static Uri Parse(string input, bool allowDevHttp = false)
    {
        var s = (input ?? "").Trim();
        if (s.Length == 0) throw new FormatException("Sunucu adresi boş olamaz.");
        if (!s.Contains("://", StringComparison.Ordinal)) s = "https://" + s;
        if (!Uri.TryCreate(s, UriKind.Absolute, out var u)) throw new FormatException("Geçersiz sunucu adresi.");
        if (!string.IsNullOrEmpty(u.UserInfo) || !string.IsNullOrEmpty(u.Query) || !string.IsNullOrEmpty(u.Fragment))
            throw new FormatException("Sunucu adresinde kullanıcı adı, sorgu ya da # olamaz.");
        var isLocal = u.IsLoopback;
        if (u.Scheme == Uri.UriSchemeHttp)
        {
            if (!(allowDevHttp && isLocal)) throw new FormatException("Yalnız https:// adresler kabul edilir.");
        }
        else if (u.Scheme != Uri.UriSchemeHttps)
        {
            throw new FormatException("Yalnız https:// adresler kabul edilir.");
        }
        var path = u.AbsolutePath.TrimEnd('/');
        var port = u.IsDefaultPort ? "" : ":" + u.Port;
        return new Uri($"{u.Scheme}://{u.Host}{port}{path}");
    }

    /// <summary><paramref name="url"/> sunucuyla aynı kökte (şema, ana bilgisayar, kapı) mı?</summary>
    public static bool IsSameOrigin(Uri server, Uri url) =>
        url.IsAbsoluteUri
        && string.Equals(server.Scheme, url.Scheme, StringComparison.OrdinalIgnoreCase)
        && string.Equals(server.Host, url.Host, StringComparison.OrdinalIgnoreCase)
        && server.Port == url.Port;
}
