using System.Globalization;
using System.Text;

namespace Own.CloudFiles;

/// <summary>
/// Yer tutucunun <c>FileIdentity</c> değeri: UTF-8 <c>"&lt;node_id&gt;:&lt;version&gt;"</c> (≤ 4 KB). Sanal "Benimle paylaşılanlar"
/// klasörü <c>"shared-root"</c> taşır.
/// </summary>
public static class FileIdentity
{
    public const string SharedRoot = "shared-root";
    public const int MaxLength = 4096;

    public static byte[] Encode(string nodeId, long version) =>
        Encoding.UTF8.GetBytes(nodeId + ":" + version.ToString(CultureInfo.InvariantCulture));

    public static byte[] EncodeSharedRoot() => Encoding.UTF8.GetBytes(SharedRoot);

    /// <summary>Çözülemezse null (başka sağlayıcının ya da bozuk kimlik).</summary>
    public static (string NodeId, long Version)? Decode(ReadOnlySpan<byte> identity)
    {
        if (identity.IsEmpty || identity.Length > MaxLength) return null;
        string s;
        try
        {
            s = new UTF8Encoding(false, true).GetString(identity);
        }
        catch (DecoderFallbackException)
        {
            return null;
        }
        var colon = s.LastIndexOf(':');
        if (colon <= 0 || colon == s.Length - 1) return null;
        if (!long.TryParse(s.AsSpan(colon + 1), NumberStyles.None, CultureInfo.InvariantCulture, out var v)) return null;
        return (s[..colon], v);
    }

    public static bool IsSharedRoot(ReadOnlySpan<byte> identity) => identity.SequenceEqual(EncodeSharedRoot());
}
