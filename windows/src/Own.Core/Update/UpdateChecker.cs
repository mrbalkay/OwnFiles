using System.Text.RegularExpressions;
using Own.Core.Api;
using Own.Core.Transfer;

namespace Own.Core.Update;

/// <summary>İndirilmiş ve doğrulanmış kurulum dosyası.</summary>
public sealed record UpdateReady(SemVer Version, string InstallerPath, string Sha256, string? Notes);

/// <summary>
/// Kendini güncelleme denetimi (§7): <c>GET desktop/update?current=</c> → daha yeni sürüm varsa kurulum dosyası Bearer ile
/// indirilir; boyut ve sha256 sunucunun bildirdiğiyle eşleşmezse dosya silinir ve asla çalıştırılmaz. Daha eski ya da aynı
/// sürüme "güncelleme" yapılmaz (sunucu yanlış derse bile).
/// </summary>
public sealed partial class UpdateChecker(ApiClient api, string current, string downloadDir)
{
    [GeneratedRegex(@"^/api/v1/desktop/download/(Own-Setup-(\d+\.\d+\.\d+)\.exe)$")]
    private static partial Regex UrlPattern();

    /// <summary>Son denemenin hatası (günlük/arayüz için); başarıda null.</summary>
    public string? LastError { get; private set; }

    public async Task<UpdateReady?> CheckAndDownloadAsync(CancellationToken ct = default)
    {
        LastError = null;
        if (!SemVer.TryParse(current, out var cur)) throw new InvalidOperationException("Uygulama sürümü geçersiz: " + current);
        var info = await api.DesktopUpdateAsync(cur.ToString(), ct);
        if (info is null) return null;
        if (!SemVer.TryParse(info.Version, out var v)) return Fail("Sunucunun bildirdiği sürüm geçersiz: " + info.Version);
        if (v <= cur) return null;
        var m = UrlPattern().Match(info.Url ?? "");
        if (!m.Success || m.Groups[2].Value != v.ToString()) return Fail("Güncelleme adresi beklenen biçimde değil: " + info.Url);
        if (!Hashing.IsSha256(info.Sha256)) return Fail("Güncelleme sha256 değeri geçersiz");
        var expectedSha = info.Sha256.ToLowerInvariant();

        Directory.CreateDirectory(downloadDir);
        var final = Path.Combine(downloadDir, m.Groups[1].Value);
        if (File.Exists(final) && new FileInfo(final).Length == info.Size && await Hashing.Sha256FileAsync(final, ct) == expectedSha)
            return new UpdateReady(v, final, expectedSha, info.Notes);

        var partial = final + ".partial";
        try
        {
            await using (var f = new FileStream(partial, FileMode.Create, FileAccess.Write, FileShare.None, 81920, FileOptions.Asynchronous))
            {
                await api.DownloadAsync(info.Url!, f, null, ct);
                await f.FlushAsync(ct);
                f.Flush(flushToDisk: true);
            }
            var size = new FileInfo(partial).Length;
            if (size != info.Size)
            {
                Delete(partial);
                return Fail($"Güncelleme dosyasının boyutu tutmuyor ({size} ≠ {info.Size}); dosya silindi");
            }
            var sha = await Hashing.Sha256FileAsync(partial, ct);
            if (sha != expectedSha)
            {
                Delete(partial);
                return Fail("Güncelleme dosyası doğrulanamadı (sha256 tutmuyor); dosya silindi");
            }
            File.Move(partial, final, overwrite: true);
            return new UpdateReady(v, final, sha, info.Notes);
        }
        catch
        {
            Delete(partial);
            throw;
        }
    }

    private UpdateReady? Fail(string error)
    {
        LastError = error;
        return null;
    }

    private static void Delete(string path)
    {
        try { File.Delete(path); } catch (IOException) { }
    }
}
