using Own.Core.Model;
using Own.Core.Rules;

namespace Own.Core.Sync;

/// <summary>Yerel gözlem (tam tarama ya da tek dosya durumu).</summary>
/// <param name="Sha256">Yalnız parmak izi tabandan farklıysa çağıranca hesaplanır; null = bilinmiyor.</param>
/// <param name="Hydrated">Yer tutucu hidrate mi (normal dosyalar için true).</param>
public sealed record LocalObs(string RelPath, bool IsDir, long Size, long MtimeUtcTicks, string? FileId,
    string? Sha256 = null, bool Pinned = false, bool Hydrated = true);

/// <summary>Uzak gözlem. Girdide <c>Remote == null</c> = uzakta tabana göre değişiklik yok (bilgi yok).</summary>
/// <param name="RelPath">Düğümün yerel yolu (<see cref="PathMap"/>); null = eşlenemiyor (erişilemez).</param>
public sealed record RemoteObs(RemoteNode? Node, string? RelPath, bool Gone = false)
{
    public static RemoteObs Deleted { get; } = new(null, null, true);

    public bool IsGone => Gone || Node is null || Node.IsTrashed || RelPath is null;
}

public enum ParentKind
{
    /// <summary>Eşitleme kökü (sahibin kendi alanı).</summary>
    Root,
    /// <summary>Var olan uzak klasör.</summary>
    Folder,
    /// <summary>Yerelde yeni, henüz oluşturulacak klasör (yazılabilir bir üstün altında).</summary>
    PendingFolder,
    /// <summary>"Benimle paylaşılanlar" sanal klasörü: içine dosya konamaz.</summary>
    VirtualShared,
    /// <summary>Üst klasör bilinmiyor/yazılamaz durumda (ör. kendisi hatalı).</summary>
    Missing,
}

/// <summary>Bir yolun içinde bulunduğu klasörün bilgisi.</summary>
public sealed record ParentInfo(ParentKind Kind, string RelPath, string? NodeId = null, string Access = AccessLevels.Owner, long? OwnerId = null)
{
    public bool Writable => Kind is ParentKind.Root or ParentKind.PendingFolder || (Kind == ParentKind.Folder && AccessLevels.CanEdit(Access));
    public bool ReadOnly => Kind == ParentKind.Folder && !AccessLevels.CanEdit(Access);
}

/// <summary>Planlayıcının dış dünya hakkında sorabildikleri (saf işlevler; çağıran DB/tarama/uzak anlık görüntüden yanıtlar).</summary>
public sealed record PlanContext
{
    public string MachineName { get; init; } = "Windows";
    /// <summary>Çakışma adındaki yerel saat.</summary>
    public DateTime LocalNow { get; init; } = DateTime.Now;
    public DateTimeOffset UtcNow { get; init; } = DateTimeOffset.UtcNow;
    public bool Online { get; init; } = true;
    public IgnoreRules Ignore { get; init; } = new(IgnoreRules.Defaults);

    /// <summary>Yol (yerelde ya da uzakta) dolu mu? Çakışma adı seçimi için.</summary>
    public Func<string, bool> NameTaken { get; init; } = _ => false;

    /// <summary>Yolda tabanı olmayan (yalnız yerel) bir öğe var mı?</summary>
    public Func<string, bool> LocalOnlyExistsAt { get; init; } = _ => false;

    /// <summary>Bir yolun (şu anki yerel konumuyla) üst klasörü.</summary>
    public Func<string, ParentInfo> Parent { get; init; } = p => new ParentInfo(ParentKind.Root, RelPath.Parent(p));

    /// <summary>
    /// Klasörün uzak alt ağacında tabanın bilmediği bir şey var mı (bilinmeyen çocuk ya da uzakta değişmiş çocuk)?
    /// Doğruysa yerelde silinen klasör sunucuda çöpe atılmaz (satır 7).
    /// </summary>
    public Func<string, bool> RemoteSubtreeChanged { get; init; } = _ => false;

    /// <summary>Klasörün yerel alt ağacında eşit olmayan (yüklenmemiş) öğe var mı? (satır 9 → 10)</summary>
    public Func<string, bool> HasUnsyncedDescendants { get; init; } = _ => false;
}

/// <summary>Planlayıcı girdisi: bir öğe için taban × yerel × uzak.</summary>
public sealed record PlanInput(SyncItem? Base, LocalObs? Local, RemoteObs? Remote, PlanContext Ctx);
