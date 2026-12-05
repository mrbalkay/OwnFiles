using Own.Core.Model;
using Own.Core.Sync;

namespace Own.Core.Platform;

/// <summary>Saat ve bekleme (testlerde sahte saat).</summary>
public interface IClock
{
    DateTimeOffset UtcNow { get; }
    Task Delay(TimeSpan delay, CancellationToken ct);
}

public sealed class SystemClock : IClock
{
    public static readonly SystemClock Instance = new();
    public DateTimeOffset UtcNow => DateTimeOffset.UtcNow;
    public Task Delay(TimeSpan delay, CancellationToken ct) => delay <= TimeSpan.Zero ? Task.CompletedTask : Task.Delay(delay, ct);
}

/// <summary>
/// Eşitleme kökü altındaki yerel dosya sistemi; tüm yollar köke göre (<c>\</c> ayıraçlı). Windows uygulaması
/// yer tutucu farkındalığı olan uygulamayı verir (okuma kendi kendine hidrasyonu tetiklemez).
/// </summary>
public interface ILocalFileSystem
{
    /// <summary>Kök altındaki tüm öğeler (kökün kendisi hariç).</summary>
    IEnumerable<LocalObs> Scan();
    LocalObs? Stat(string rel);
    /// <summary>Paylaşımlı okuma (başka süreç yazıyor olabilir); konumlanabilir akış.</summary>
    Stream OpenRead(string rel);
    void Move(string from, string to);
    void Delete(string rel, bool recursive);
    void CreateDir(string rel);
    /// <summary>Geçici dosyayı hedefin yerine atomik olarak koyar.</summary>
    void ReplaceFromTemp(string tempFullPath, string rel);
    /// <summary>Yeni geçici dosya yolu (<c>.own-tmp</c> içinde).</summary>
    string TempPath();
}

/// <summary>Cloud Files yer tutucu işlemleri (Windows'a özgü uygulama Own.CloudFiles'ta).</summary>
public interface IPlaceholderOps
{
    void Create(string parentRel, IEnumerable<RemoteNode> nodes);
    /// <summary>Uzak meta veriyi uygular; <paramref name="dehydrate"/> doğruysa içerik atılır (yer tutucu kalır).</summary>
    void Update(string rel, RemoteNode node, bool dehydrate);
    /// <summary>Normal dosyayı yer tutucuya dönüştürür ve eşit işaretler (yükleme sonrası).</summary>
    void Convert(string rel, RemoteNode node);
    void SetInSync(string rel, bool inSync);
    void SetReadOnly(string rel, bool readOnly);
    void Hydrate(string rel);
    void Dehydrate(string rel);
}

/// <summary>Gizli bilgi deposu (Windows: DPAPI, CurrentUser).</summary>
public interface ISecretStore
{
    string? Load(string name);
    void Save(string name, string secret);
    void Delete(string name);
}

public enum NoticeLevel
{
    Info,
    Warning,
    Error,
}

/// <summary>Kullanıcı bildirimleri (tepsi). Aynı türden sık bildirim uygulama katmanında birleştirilir.</summary>
public interface INotifier
{
    void Notify(NoticeLevel level, string title, string message);
}
