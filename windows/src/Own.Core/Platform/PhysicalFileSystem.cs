using Own.Core.Rules;
using Own.Core.Sync;

namespace Own.Core.Platform;

/// <summary>
/// Taşınabilir (yer tutucusuz) dosya sistemi: Linux testleri ve yer tutucu desteği olmayan ortamlar için. Yolların kök
/// dışına çıkmadığı her işlemde doğrulanır.
/// </summary>
public sealed class PhysicalFileSystem(string root) : ILocalFileSystem
{
    public string Root { get; } = Path.GetFullPath(root);

    public string Full(string rel)
    {
        var full = Path.GetFullPath(Path.Combine(Root, rel.Replace('\\', Path.DirectorySeparatorChar)));
        var rootWithSep = Root.EndsWith(Path.DirectorySeparatorChar) ? Root : Root + Path.DirectorySeparatorChar;
        if (!full.StartsWith(rootWithSep, StringComparison.Ordinal) && full != Root)
            throw new UnauthorizedAccessException("Yol eşitleme kökü dışında: " + rel);
        return full;
    }

    private string Rel(string full) => Path.GetRelativePath(Root, full).Replace(Path.DirectorySeparatorChar, RelPath.Sep);

    public IEnumerable<LocalObs> Scan()
    {
        var opts = new EnumerationOptions { RecurseSubdirectories = true, IgnoreInaccessible = true, AttributesToSkip = 0 };
        foreach (var e in new DirectoryInfo(Root).EnumerateFileSystemInfos("*", opts))
        {
            var rel = Rel(e.FullName);
            if (rel.Split(RelPath.Sep)[0] == IgnoreRules.InternalTempDir) continue;
            yield return Obs(e, rel);
        }
    }

    public LocalObs? Stat(string rel)
    {
        var full = Full(rel);
        FileSystemInfo? info = Directory.Exists(full) ? new DirectoryInfo(full) : File.Exists(full) ? new FileInfo(full) : null;
        return info is null ? null : Obs(info, rel);
    }

    private static LocalObs Obs(FileSystemInfo e, string rel) => e is FileInfo f
        ? new LocalObs(rel, false, f.Length, f.LastWriteTimeUtc.Ticks, null)
        : new LocalObs(rel, true, 0, 0, null);

    public Stream OpenRead(string rel) =>
        new FileStream(Full(rel), FileMode.Open, FileAccess.Read, FileShare.ReadWrite | FileShare.Delete, 81920, FileOptions.Asynchronous);

    public void Move(string from, string to)
    {
        var src = Full(from);
        var dst = Full(to);
        Directory.CreateDirectory(Path.GetDirectoryName(dst)!);
        if (Directory.Exists(src)) Directory.Move(src, dst);
        else File.Move(src, dst);
    }

    public void Delete(string rel, bool recursive)
    {
        var full = Full(rel);
        if (Directory.Exists(full)) Directory.Delete(full, recursive);
        else if (File.Exists(full)) File.Delete(full);
    }

    public void CreateDir(string rel) => Directory.CreateDirectory(Full(rel));

    public void ReplaceFromTemp(string tempFullPath, string rel)
    {
        var dst = Full(rel);
        Directory.CreateDirectory(Path.GetDirectoryName(dst)!);
        File.Move(tempFullPath, dst, overwrite: true);
    }

    public string TempPath()
    {
        var dir = Full(IgnoreRules.InternalTempDir);
        Directory.CreateDirectory(dir);
        return Path.Combine(dir, Guid.NewGuid().ToString("N"));
    }
}
