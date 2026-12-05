using Own.Core.Api;
using Own.Core.Model;

namespace Own.Core.Transfer;

public sealed record DownloadOutcome(string TempPath, long Size, string Sha256, long Version);

/// <summary>İndirilen içeriğin sha256'sı beklenenle uyuşmuyor; geçici dosya silindi.</summary>
public sealed class ChecksumMismatchException(string expected, string actual)
    : IOException($"İndirilen içerik doğrulanamadı (sha256 {actual} ≠ {expected})");

/// <summary>İndirme sırasında sunucudaki sürüm değişti; uzak eşitleme yeniden yapılmalı.</summary>
public sealed class RemoteVersionChangedException(long expected, long actual)
    : IOException($"Sunucudaki sürüm değişti ({expected} → {actual})")
{
    public long Expected { get; } = expected;
    public long Actual { get; } = actual;
}

/// <summary>
/// İndirme (§6.2): <c>GET nodes/{id}/content</c> geçici dosyaya; geçici dosyada önceki denemeden veri varsa <c>Range</c> ile devam.
/// Bitince sha256 doğrulanır (S2 <c>node.sha256</c>); uyuşmazsa geçici dosya silinir.
/// </summary>
public sealed class Downloader(ApiClient api, Throttle? throttle = null)
{
    private readonly Throttle _throttle = throttle ?? Throttle.Unlimited;

    public async Task<DownloadOutcome> DownloadAsync(RemoteNode n, string tempPath, IProgress<long>? progress = null, CancellationToken ct = default)
    {
        var have = File.Exists(tempPath) ? new FileInfo(tempPath).Length : 0;
        if (have > n.Size) { File.Delete(tempPath); have = 0; }

        using (var resp = await api.OpenContentAsync(n.Id, have > 0 ? have : null, null, ct))
        {
            if (resp.Version is { } v && v != n.Version)
            {
                Discard(tempPath);
                throw new RemoteVersionChangedException(n.Version, v);
            }
            var append = have > 0 && resp.IsPartial && resp.Offset == have;
            await using var dest = new FileStream(tempPath, append ? FileMode.Append : FileMode.Create, FileAccess.Write, FileShare.None, 81920, FileOptions.Asynchronous);
            long written = append ? have : 0;
            var buf = new byte[Uploader.BlockSize];
            while (true)
            {
                int read;
                try
                {
                    read = await resp.Stream.ReadAsync(buf, ct);
                }
                catch (IOException e) when (!ct.IsCancellationRequested)
                {
                    throw new ServerUnreachableException(e); // kısmi dosya kalır; sonraki denemede Range ile devam
                }
                if (read == 0) break;
                await _throttle.WaitAsync(read, ct);
                await dest.WriteAsync(buf.AsMemory(0, read), ct);
                written += read;
                progress?.Report(written);
            }
            await dest.FlushAsync(ct);
            dest.Flush(flushToDisk: true);
        }

        var sha = await Hashing.Sha256FileAsync(tempPath, ct);
        var size = new FileInfo(tempPath).Length;
        if (n.Sha256 is { } expected && !string.Equals(expected, sha, StringComparison.OrdinalIgnoreCase))
        {
            Discard(tempPath);
            throw new ChecksumMismatchException(expected, sha);
        }
        if (size != n.Size && n.Sha256 is null)
        {
            Discard(tempPath);
            throw new ChecksumMismatchException($"{n.Size} bayt", $"{size} bayt");
        }
        return new DownloadOutcome(tempPath, size, sha, n.Version);
    }

    private static void Discard(string path)
    {
        try { File.Delete(path); } catch (IOException) { }
    }
}
