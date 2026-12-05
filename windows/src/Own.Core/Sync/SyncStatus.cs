namespace Own.Core.Sync;

/// <summary>Motorun genel durumu (tepsi simgesi bundan türer).</summary>
public enum EngineState
{
    /// <summary>Henüz başlamadı / ilk uzlaştırma sürüyor.</summary>
    Starting,
    Idle,
    Syncing,
    Paused,
    Offline,
    Error,
    SignedOut,
    /// <summary>Eşitleme klasörü bulunamadı; hiçbir uzak silme yapılmaz.</summary>
    RootMissing,
}

/// <summary>Motorun anlık görüntüsü (UI yalnız bunu okur).</summary>
/// <param name="Pending">Bekleyen işlem sayısı.</param>
/// <param name="QuotaFull">413 alındı: yüklemeler durdu, indirmeler sürüyor.</param>
public sealed record SyncStatus(EngineState State, int Pending = 0, long BytesDone = 0, long BytesTotal = 0, string? LastError = null,
    bool QuotaFull = false, DateTimeOffset? LastSync = null, int Uploading = 0, int Downloading = 0)
{
    public static SyncStatus Initial { get; } = new(EngineState.Starting);
}
