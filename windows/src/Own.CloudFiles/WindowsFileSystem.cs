using Microsoft.Win32.SafeHandles;
using Own.Core.Platform;
using Own.Core.Rules;
using Own.Core.Sync;
using Windows.Win32;
using Windows.Win32.Storage.FileSystem;

namespace Own.CloudFiles;

/// <summary>
/// Yer tutucu farkındalığı olan yerel dosya sistemi: tarama NTFS FileId (taşıma tespiti), pin ve hidrasyon durumunu verir;
/// okuma kendi kendine hidrasyonu tetiklemez (bağlantı <c>BLOCK_SELF_IMPLICIT_HYDRATION</c> ile kurulur). Motorun yaptığı her
/// değişiklik <see cref="SelfOps"/>'a işlenir.
/// </summary>
public sealed unsafe class WindowsFileSystem(string root, SelfOps selfOps) : ILocalFileSystem
{
    private readonly PhysicalFileSystem _fs = new(root);

    public string Root => _fs.Root;

    public string Full(string rel) => _fs.Full(rel);

    public IEnumerable<LocalObs> Scan()
    {
        var opts = new EnumerationOptions { RecurseSubdirectories = true, IgnoreInaccessible = true, AttributesToSkip = 0 };
        foreach (var e in new DirectoryInfo(Root).EnumerateFileSystemInfos("*", opts))
        {
            var rel = Path.GetRelativePath(Root, e.FullName);
            if (rel.Split('\\')[0] == IgnoreRules.InternalTempDir) continue;
            LocalObs? obs;
            try
            {
                obs = Obs(e, rel);
            }
            catch (Exception ex) when (ex is IOException or UnauthorizedAccessException)
            {
                continue; // tarama sırasında silindi/kilitli: sonraki turda
            }
            yield return obs;
        }
    }

    public LocalObs? Stat(string rel)
    {
        var full = Full(rel);
        FileSystemInfo? info = Directory.Exists(full) ? new DirectoryInfo(full) : File.Exists(full) ? new FileInfo(full) : null;
        if (info is null) return null;
        try
        {
            return Obs(info, rel);
        }
        catch (FileNotFoundException)
        {
            return null;
        }
        catch (DirectoryNotFoundException)
        {
            return null;
        }
    }

    private static LocalObs Obs(FileSystemInfo e, string rel)
    {
        var attrs = (uint)e.Attributes;
        var pinned = (attrs & Native.FILE_ATTRIBUTE_PINNED) != 0;
        var fileId = FileIdOf(e.FullName, e is DirectoryInfo);
        if (e is FileInfo f)
            return new LocalObs(rel, false, f.Length, f.LastWriteTimeUtc.Ticks, fileId, null, pinned, !PlaceholderOps.IsDehydrated(attrs));
        return new LocalObs(rel, true, 0, 0, fileId, null, pinned, true);
    }

    /// <summary>128 bit NTFS FileId + birim seri no (hex); erişimsiz tutamaçla (hidrasyon tetiklemez).</summary>
    public static string? FileIdOf(string full, bool isDir)
    {
        using var h = PInvoke.CreateFile(full, 0,
            FILE_SHARE_MODE.FILE_SHARE_READ | FILE_SHARE_MODE.FILE_SHARE_WRITE | FILE_SHARE_MODE.FILE_SHARE_DELETE, null,
            FILE_CREATION_DISPOSITION.OPEN_EXISTING, FILE_FLAGS_AND_ATTRIBUTES.FILE_FLAG_BACKUP_SEMANTICS, null);
        if (h.IsInvalid) return null;
        return FileIdOf(h);
    }

    private static string? FileIdOf(SafeFileHandle h)
    {
        FILE_ID_INFO info;
        var ok = PInvoke.GetFileInformationByHandleEx(h, FILE_INFO_BY_HANDLE_CLASS.FileIdInfo,
            new Span<byte>(&info, sizeof(FILE_ID_INFO)));
        if (!ok) return null;
        var id = new ReadOnlySpan<byte>(&info.FileId, 16);
        return info.VolumeSerialNumber.ToString("x16") + "-" + Convert.ToHexStringLower(id);
    }

    public Stream OpenRead(string rel) => _fs.OpenRead(rel);

    public void Move(string from, string to)
    {
        selfOps.Mark(from);
        selfOps.Mark(to);
        _fs.Move(from, to);
    }

    public void Delete(string rel, bool recursive)
    {
        selfOps.Mark(rel);
        var full = Full(rel);
        if (File.Exists(full))
        {
            ClearReadOnly(full);
            File.Delete(full);
        }
        else if (Directory.Exists(full))
        {
            if (recursive)
            {
                foreach (var e in new DirectoryInfo(full).EnumerateFileSystemInfos("*", new EnumerationOptions { RecurseSubdirectories = true, AttributesToSkip = 0 }))
                    ClearReadOnly(e.FullName);
            }
            ClearReadOnly(full);
            Directory.Delete(full, recursive);
        }
    }

    private static void ClearReadOnly(string full)
    {
        var a = File.GetAttributes(full);
        if ((a & FileAttributes.ReadOnly) != 0) File.SetAttributes(full, a & ~FileAttributes.ReadOnly);
    }

    public void CreateDir(string rel)
    {
        selfOps.Mark(rel);
        _fs.CreateDir(rel);
    }

    public void ReplaceFromTemp(string tempFullPath, string rel)
    {
        selfOps.Mark(rel);
        var dst = Full(rel);
        if (File.Exists(dst)) ClearReadOnly(dst);
        _fs.ReplaceFromTemp(tempFullPath, rel);
    }

    public string TempPath()
    {
        var path = _fs.TempPath();
        var dir = Path.GetDirectoryName(path)!;
        var a = File.GetAttributes(dir);
        if ((a & FileAttributes.Hidden) == 0) File.SetAttributes(dir, a | FileAttributes.Hidden);
        return path;
    }
}
