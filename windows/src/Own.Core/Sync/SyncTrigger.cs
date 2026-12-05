namespace Own.Core.Sync;

/// <summary>Eşitleme motoruna gelen tetikler (uzak akış, yerel olaylar, zamanlayıcılar, kullanıcı komutları).</summary>
public abstract record SyncTrigger
{
    /// <summary>Uzakta değişiklik var (<c>changes/wait</c> true döndü).</summary>
    public sealed record RemoteChanged : SyncTrigger;

    /// <summary>Yerelde oluşturuldu/değişti (izleyici, geri tepme sonrası).</summary>
    public sealed record LocalChanged(string RelPath) : SyncTrigger;

    /// <summary>Yerelde silindi (Cloud Files NOTIFY_DELETE ya da izleyici).</summary>
    public sealed record LocalDeleted(string RelPath) : SyncTrigger;

    /// <summary>Yerelde taşındı/ad değişti; <see cref="To"/> null = eşitleme kökü dışına taşındı (silme sayılır).</summary>
    public sealed record LocalRenamed(string From, string? To) : SyncTrigger;

    /// <summary>"Bu cihazda her zaman tut" / "Yer aç" özniteliği değişti.</summary>
    public sealed record PinChanged(string RelPath, bool Pinned, bool Unpinned) : SyncTrigger;

    /// <summary>Tam tarama (açılış, 30 dk, izleyici tamponu taştı).</summary>
    public sealed record FullScan : SyncTrigger;

    /// <summary>Kullanıcı "Şimdi eşitle" dedi.</summary>
    public sealed record UserSyncNow : SyncTrigger;

    /// <summary>Hidrasyon sırasında yer tutucunun sürümü sunucudakinden eski çıktı.</summary>
    public sealed record StalePlaceholder(string NodeId) : SyncTrigger;
}
