using System.Security.Cryptography;

namespace Own.Core.Transfer;

public static class Hashing
{
    /// <summary>Akışın sha256'sı, küçük harf onaltılık.</summary>
    public static async Task<string> Sha256Async(Stream s, CancellationToken ct = default)
    {
        using var sha = SHA256.Create();
        var hash = await sha.ComputeHashAsync(s, ct);
        return Convert.ToHexStringLower(hash);
    }

    public static async Task<string> Sha256FileAsync(string path, CancellationToken ct = default)
    {
        await using var f = new FileStream(path, FileMode.Open, FileAccess.Read, FileShare.ReadWrite | FileShare.Delete, 81920, FileOptions.Asynchronous | FileOptions.SequentialScan);
        return await Sha256Async(f, ct);
    }

    public static bool IsSha256(string? s) => s is { Length: 64 } && s.All(char.IsAsciiHexDigit);
}
