namespace Own.Core;

/// <summary>Ürün sabitleri.</summary>
public static class Product
{
    public const string Name = "Own";
    public const string DefaultServer = "https://balkays.taild9431e.ts.net:8444";
    public const string SyncFolderName = "OwnFiles";

    /// <summary>Derlemenin sürümü (version.txt'den, x.y.z).</summary>
    public static string Version
    {
        get
        {
            var v = typeof(Product).Assembly.GetName().Version;
            return v is null ? "0.0.0" : $"{v.Major}.{v.Minor}.{v.Build}";
        }
    }
}
