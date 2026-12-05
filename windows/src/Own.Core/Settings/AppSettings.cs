using System.Text.Json;
using System.Text.Json.Serialization;
using Own.Core.Rules;

namespace Own.Core.Settings;

/// <summary>
/// Uygulama ayarları (<c>%LOCALAPPDATA%\Own\settings.json</c>; gizli bilgi içermez — token DPAPI ile ayrı dosyada).
/// </summary>
public sealed record AppSettings
{
    public string ServerUrl { get; init; } = Product.DefaultServer;
    /// <summary>Eşitleme klasörü; boş = varsayılan <c>%USERPROFILE%\OwnFiles</c>.</summary>
    public string SyncFolder { get; init; } = "";
    public bool StartWithWindows { get; init; } = true;
    /// <summary>KB/sn, 0 = sınırsız.</summary>
    [JsonPropertyName("upload_limit_kbps")]
    public int UploadLimitKBps { get; init; }
    [JsonPropertyName("download_limit_kbps")]
    public int DownloadLimitKBps { get; init; }
    public List<string> IgnorePatterns { get; init; } = [.. IgnoreRules.Defaults];
    public bool AutoUpdate { get; init; } = true;
    public bool Paused { get; init; }

    // Hesap (gizli değil)
    public long? UserId { get; init; }
    public string? UserEmail { get; init; }
    public string? UserName { get; init; }

    /// <summary>Gezinti bölmesi girişinin CLSID'i (yedek yol; ilk kurulumda üretilir).</summary>
    public string? NavPaneClsid { get; init; }
    /// <summary>Kayıtlı eşitleme kökü (klasör değişince eskisinin kaydı kaldırılır).</summary>
    public string? RegisteredSyncRoot { get; init; }
    public string? RegisteredSyncRootId { get; init; }

    [JsonIgnore]
    public bool SignedIn => UserId is not null;

    public string EffectiveSyncFolder(string userProfile) =>
        string.IsNullOrWhiteSpace(SyncFolder) ? Path.Combine(userProfile, Product.SyncFolderName) : SyncFolder;

    public static string DefaultSyncFolder(string userProfile) => Path.Combine(userProfile, Product.SyncFolderName);

    public long UploadBytesPerSec => UploadLimitKBps <= 0 ? 0 : UploadLimitKBps * 1024L;
    public long DownloadBytesPerSec => DownloadLimitKBps <= 0 ? 0 : DownloadLimitKBps * 1024L;

    /// <summary>Dosyadan okur; yoksa ya da bozuksa varsayılanlar (bozuk dosya <c>.bad</c> uzantısıyla saklanır).</summary>
    public static AppSettings Load(string path)
    {
        if (!File.Exists(path)) return new AppSettings();
        try
        {
            var s = JsonSerializer.Deserialize(File.ReadAllText(path), AppSettingsJson.Default.AppSettings);
            return (s ?? new AppSettings()).Normalized();
        }
        catch (JsonException)
        {
            try { File.Copy(path, path + ".bad", overwrite: true); } catch (IOException) { }
            return new AppSettings();
        }
    }

    /// <summary>Atomik yazım: geçici dosya → yerine taşı.</summary>
    public void Save(string path)
    {
        Directory.CreateDirectory(Path.GetDirectoryName(Path.GetFullPath(path))!);
        var tmp = path + ".tmp";
        File.WriteAllText(tmp, JsonSerializer.Serialize(this, AppSettingsJson.Default.AppSettings));
        File.Move(tmp, path, overwrite: true);
    }

    private AppSettings Normalized() => this with
    {
        ServerUrl = string.IsNullOrWhiteSpace(ServerUrl) ? Product.DefaultServer : ServerUrl.Trim().TrimEnd('/'),
        IgnorePatterns = IgnorePatterns is null ? [.. IgnoreRules.Defaults] : IgnorePatterns.Where(p => !string.IsNullOrWhiteSpace(p)).Select(p => p.Trim()).ToList(),
        UploadLimitKBps = Math.Max(0, UploadLimitKBps),
        DownloadLimitKBps = Math.Max(0, DownloadLimitKBps),
    };
}

[JsonSourceGenerationOptions(WriteIndented = true, PropertyNamingPolicy = JsonKnownNamingPolicy.SnakeCaseLower)]
[JsonSerializable(typeof(AppSettings))]
internal sealed partial class AppSettingsJson : JsonSerializerContext;
