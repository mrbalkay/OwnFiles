using Own.Core.Model;

namespace Own.Core.Sync;

/// <summary>
/// Planlayıcının ürettiği işlem. Yürütücü (executor) işlemleri <see cref="Planner.Order"/> sırasıyla çalıştırır; başarılı
/// işlem kendi taban satırını yazar. <see cref="TrashRemote"/> ve <see cref="RemoveLocal"/> başarıyla bitince öğenin (klasörse
/// alt ağacının) taban satırları silinir — önce silinmez, aksi halde başarısız bir silme sonrası dosya yeniden yüklenirdi.
/// Bir işlem başarısız olursa yürütücü aynı düğüm/yol için sonraki işlemleri atlar; öğe bir sonraki turda yeniden planlanır.
/// </summary>
public abstract record SyncAction
{
    public abstract string RelPath { get; }
}

/// <summary>Dosyayı yükle. <see cref="TargetNodeId"/> doluysa yeni sürüm (<c>if_version</c>), değilse yeni düğüm.
/// <see cref="IfVersion"/> taban sürümdür; aynı plandaki önceki <see cref="PatchRemote"/> başarıyla dönerse yürütücü onun
/// döndürdüğü sürümü kullanır. <see cref="ParentId"/> boşsa üst klasör yürütme anında <see cref="ParentRelPath"/>'ten bulunur.</summary>
public sealed record Upload(string RelPath, string ParentRelPath, string? ParentId, string? TargetNodeId, long? IfVersion, string OnConflict = "fail") : SyncAction
{
    public override string RelPath { get; } = RelPath;
}

public sealed record CreateRemoteFolder(string RelPath, string ParentRelPath, string? ParentId) : SyncAction
{
    public override string RelPath { get; } = RelPath;
}

/// <summary><c>PATCH nodes/{id}</c>: <see cref="NewName"/> ad değişimi; <see cref="Move"/> doğruysa <see cref="NewParentId"/> (null = kök)
/// ya da yürütme anında <see cref="NewParentRelPath"/>'ten bulunan klasöre taşıma.</summary>
public sealed record PatchRemote(string NodeId, string FromPath, string RelPath, string? NewName, bool Move, string? NewParentId,
    string NewParentRelPath, long? IfVersion) : SyncAction
{
    public override string RelPath { get; } = RelPath;
}

/// <summary>Sunucuda çöpe at (asla kalıcı silme yok; sunucu 30 gün saklar).</summary>
public sealed record TrashRemote(string NodeId, string RelPath, bool IsDir) : SyncAction
{
    public override string RelPath { get; } = RelPath;
}

/// <summary>Uzak düğüm için yer tutucu oluştur (<see cref="Node"/> yoksa yürütücü <c>GET nodes/{id}</c> ile alır).</summary>
public sealed record CreatePlaceholder(string NodeId, string RelPath, RemoteNode? Node) : SyncAction
{
    public override string RelPath { get; } = RelPath;
    public bool IsDir => Node?.IsFolder ?? false;
}

/// <summary>Hidrate olmayan yer tutucunun meta verisini yeni sürüme güncelle (dehydrate + eşit).</summary>
public sealed record UpdatePlaceholder(RemoteNode Node, string RelPath) : SyncAction
{
    public override string RelPath { get; } = RelPath;
}

/// <summary>Yeni içeriği indir: geçici dosya → sha256 doğrula → yerine koy (yerel dosya bu arada değiştiyse uygulanmaz).</summary>
public sealed record Download(RemoteNode Node, string RelPath) : SyncAction
{
    public override string RelPath { get; } = RelPath;
}

/// <summary>Sabitlenmiş (pinned) ama hidrate olmayan yer tutucuyu indir.</summary>
public sealed record HydrateLocal(string NodeId, string RelPath) : SyncAction
{
    public override string RelPath { get; } = RelPath;
}

/// <summary>Yerelde taşı/ad değiştir (motorun kendi işlemi; geri bildirim tetiği üretmez).</summary>
public sealed record MoveLocal(string? NodeId, string FromPath, string RelPath) : SyncAction
{
    public override string RelPath { get; } = RelPath;
}

/// <summary>Yerel öğeyi kaldır (yalnız içeriği sunucuda güvende olan öğeler için planlanır).</summary>
public sealed record RemoveLocal(string? NodeId, string RelPath, bool IsDir) : SyncAction
{
    public override string RelPath { get; } = RelPath;
}

/// <summary>Yerel dosyayı çakışma kopyası adına taşı (kullanıcının yazdığı içerik bu addan yüklenir).</summary>
public sealed record RenameLocalForConflict(string? NodeId, string FromPath, string RelPath) : SyncAction
{
    public override string RelPath { get; } = RelPath;
}

/// <summary>Yerelde zaten aynı içerikle var olan öğeyi uzak düğüme bağla (yer tutucuya dönüştür, taban yaz).</summary>
public sealed record BindExisting(RemoteNode Node, string RelPath) : SyncAction
{
    public override string RelPath { get; } = RelPath;
}

/// <summary>Yalnız tabanı yenile (yol, yerel parmak izi, uzak sürüm); disk ve sunucuya dokunulmaz.</summary>
public sealed record UpdateBase(string NodeId, string RelPath, RemoteNode? Node) : SyncAction
{
    public override string RelPath { get; } = RelPath;
}

/// <summary>Taban satırını sil (öğe artık bu düğüme bağlı değil; yerel dosya kalır).</summary>
public sealed record DeleteBase(string NodeId, string RelPath) : SyncAction
{
    public override string RelPath { get; } = RelPath;
}

public sealed record SetReadOnlyAttr(string RelPath, bool ReadOnly) : SyncAction
{
    public override string RelPath { get; } = RelPath;
}

public sealed record MarkReadonlyBlocked(string? NodeId, string RelPath, string Message) : SyncAction
{
    public override string RelPath { get; } = RelPath;
}

public sealed record MarkError(string? NodeId, string RelPath, string Message) : SyncAction
{
    public override string RelPath { get; } = RelPath;
}

/// <summary>Çevrimdışı kuyruk: değişiklik DB'de bekler (<see cref="State"/>), bağlantı gelince yeniden planlanır.</summary>
public sealed record MarkPending(string? NodeId, string RelPath, SyncState State) : SyncAction
{
    public override string RelPath { get; } = RelPath;
}

public enum NotifyKind
{
    Conflict,
    ReadOnly,
    Recovered,
    Error,
}

public sealed record Notify(NotifyKind Kind, string RelPath, string Message) : SyncAction
{
    public override string RelPath { get; } = RelPath;
}

/// <summary>Toplu silme koruması: <see cref="Held"/> işlemleri kullanıcı onaylayana kadar bekletilir.</summary>
public sealed record AskMassDelete(int Count, bool Remote, IReadOnlyList<SyncAction> Held) : SyncAction
{
    public override string RelPath => "";
}
