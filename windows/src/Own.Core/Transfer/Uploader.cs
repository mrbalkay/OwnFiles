using System.Globalization;
using System.Net;
using System.Text.Json;
using Own.Core.Api;
using Own.Core.Model;
using Own.Core.Platform;
using Own.Core.State;

namespace Own.Core.Transfer;

/// <param name="RelPath">Eşitleme köküne göre yerel yol.</param>
/// <param name="FileName">Sunucudaki ad.</param>
/// <param name="JournalId">Varsa yükleme kimliği bu günlük kaydına yazılır ve çökmeden sonra oradan sürdürülür.</param>
public sealed record UploadRequest(string RelPath, string FileName, string? ParentId, string? TargetNodeId, long? IfVersion,
    string OnConflict = "fail", long? JournalId = null);

/// <param name="Status">created | versioned | unchanged | renamed | conflict_copy</param>
public sealed record UploadOutcome(string Status, RemoteNode Node, string Sha256, long Size, long MtimeUtcTicks);

/// <summary>Günlükteki yükleme yükü.</summary>
public sealed record UploadJournal(string? UploadId, string Sha256, long Size, long MtimeTicks);

/// <summary>Dosya yükleme sırasında değişti; yükleme iptal edildi, öğe yeniden planlanmalı.</summary>
public sealed class FileChangedDuringUploadException(string rel) : IOException("Dosya yükleme sırasında değişti: " + rel);

/// <summary>
/// Parçalı, sürdürülebilir yükleme (§6.1): sha256 → <c>POST uploads</c> (aynı içerik sunucuda varsa gönderim yok) →
/// <c>PUT uploads/{id}?offset=N</c> parçaları (son parçada <c>complete=1</c>). Yükleme kimliği günlüğe yazılır; kesintide
/// <c>GET uploads/{id}</c> ile <c>received</c>'den devam edilir, süresi dolmuşsa (404) baştan başlanır.
/// </summary>
public sealed class Uploader(ApiClient api, ILocalFileSystem fs, Journal? journal = null, Throttle? throttle = null)
{
    private readonly Throttle _throttle = throttle ?? Throttle.Unlimited;
    public const int BlockSize = 64 * 1024;

    public async Task<UploadOutcome> UploadAsync(UploadRequest r, IProgress<long>? progress = null, CancellationToken ct = default)
    {
        var stat = fs.Stat(r.RelPath) ?? throw new FileNotFoundException("Yüklenecek dosya yok", r.RelPath);
        var saved = LoadJournal(r.JournalId);

        // Sürdürme: aynı dosya (boyut + mtime) için kayıtlı yükleme kimliği
        if (saved is { UploadId: { } uid } && saved.Size == stat.Size && saved.MtimeTicks == stat.MtimeUtcTicks)
        {
            long? received = null;
            try
            {
                received = await api.UploadStatusAsync(uid, ct);
            }
            catch (ApiError e) when (e.Status == (int)HttpStatusCode.NotFound)
            {
                // süresi dolmuş (48 sa) → baştan
            }
            if (received is { } rec)
                return await SendAsync(r, uid, rec, saved.Sha256, stat, progress, ct);
        }

        var sha = await HashAsync(r.RelPath, stat, ct);
        for (var attempt = 0; ; attempt++)
        {
            var start = await api.UploadStartAsync(new UploadStart
            {
                Filename = r.FileName,
                Size = stat.Size,
                Sha256 = sha,
                ParentId = r.TargetNodeId is null ? r.ParentId : null,
                TargetNodeId = r.TargetNodeId,
                IfVersion = r.TargetNodeId is null ? null : r.IfVersion,
                OnConflict = r.OnConflict,
                ModifiedAt = new DateTime(stat.MtimeUtcTicks, DateTimeKind.Utc).ToString("yyyy-MM-dd'T'HH:mm:ss'Z'", CultureInfo.InvariantCulture),
            }, ct);
            if (start.Id is null)
            {
                var done = start.Complete ?? throw new ApiError(200, "invalid_response", "Yükleme yanıtı eksik");
                progress?.Report(stat.Size);
                return new UploadOutcome(done.Status, done.Node, sha, stat.Size, stat.MtimeUtcTicks);
            }
            SaveJournal(r.JournalId, new UploadJournal(start.Id, sha, stat.Size, stat.MtimeUtcTicks));
            try
            {
                return await SendAsync(r, start.Id, start.Received, sha, stat, progress, ct, start.ChunkSize);
            }
            catch (ApiError e) when (e.Status == (int)HttpStatusCode.NotFound && attempt == 0)
            {
                // yükleme kimliği kayboldu → bir kez baştan
            }
        }
    }

    private async Task<UploadOutcome> SendAsync(UploadRequest r, string id, long offset, string sha, Sync.LocalObs stat,
        IProgress<long>? progress, CancellationToken ct, long chunkSize = 52428800)
    {
        if (chunkSize <= 0) chunkSize = 52428800;
        await using var file = fs.OpenRead(r.RelPath);
        while (true)
        {
            EnsureUnchanged(r.RelPath, stat);
            var len = Math.Min(chunkSize, stat.Size - offset);
            var last = offset + len >= stat.Size;
            file.Seek(offset, SeekOrigin.Begin);
            UploadPutResult put;
            try
            {
                put = await api.UploadPutAsync(id, offset, new ChunkContent(file, len, _throttle, offset, progress), last, ct);
            }
            catch (ApiError e) when (e.Is(409, "offset_mismatch") && e.Received is { } rec)
            {
                offset = rec;
                continue;
            }
            offset = put.Received;
            if (put.Complete is { } c) return new UploadOutcome(c.Status, c.Node, sha, stat.Size, stat.MtimeUtcTicks);
            if (offset >= stat.Size)
            {
                var done = await api.UploadCompleteAsync(id, ct);
                return new UploadOutcome(done.Status, done.Node, sha, stat.Size, stat.MtimeUtcTicks);
            }
        }
    }

    private async Task<string> HashAsync(string rel, Sync.LocalObs stat, CancellationToken ct)
    {
        string sha;
        await using (var s = fs.OpenRead(rel)) sha = await Hashing.Sha256Async(s, ct);
        EnsureUnchanged(rel, stat);
        return sha;
    }

    private void EnsureUnchanged(string rel, Sync.LocalObs stat)
    {
        var now = fs.Stat(rel);
        if (now is null || now.Size != stat.Size || now.MtimeUtcTicks != stat.MtimeUtcTicks)
            throw new FileChangedDuringUploadException(rel);
    }

    private UploadJournal? LoadJournal(long? id)
    {
        if (journal is null || id is null || journal.Get(id.Value) is not { } op) return null;
        try
        {
            return JsonSerializer.Deserialize(op.Payload, OwnJsonContext.Default.UploadJournal);
        }
        catch (JsonException)
        {
            return null;
        }
    }

    private void SaveJournal(long? id, UploadJournal j)
    {
        if (journal is not null && id is not null) journal.Update(id.Value, JsonSerializer.Serialize(j, OwnJsonContext.Default.UploadJournal));
    }

    /// <summary>Dosyanın [konum, konum+uzunluk) aralığını bant sınırıyla gönderen HTTP içeriği.</summary>
    private sealed class ChunkContent(Stream file, long length, Throttle throttle, long baseOffset, IProgress<long>? progress) : HttpContent
    {
        protected override async Task SerializeToStreamAsync(Stream stream, TransportContext? context) =>
            await SerializeToStreamAsync(stream, context, CancellationToken.None);

        protected override async Task SerializeToStreamAsync(Stream stream, TransportContext? context, CancellationToken ct)
        {
            var buf = new byte[BlockSize];
            long sent = 0;
            while (sent < length)
            {
                var want = (int)Math.Min(buf.Length, length - sent);
                var n = await file.ReadAsync(buf.AsMemory(0, want), ct);
                if (n == 0) throw new IOException("Dosya beklenenden kısa");
                await throttle.WaitAsync(n, ct);
                await stream.WriteAsync(buf.AsMemory(0, n), ct);
                sent += n;
                progress?.Report(baseOffset + sent);
            }
        }

        protected override bool TryComputeLength(out long len)
        {
            len = length;
            return true;
        }
    }
}
