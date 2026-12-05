using Own.Core.Platform;
using Own.Core.Sync;

namespace Own.Core.Tests.Fakes;

/// <summary>Bellek içi dosya sistemi (aktarım testleri için; içerik üreteçle de verilebilir).</summary>
public sealed class MemoryFileSystem : ILocalFileSystem
{
    private sealed class Entry
    {
        public required Func<Stream> Open;
        public long Size;
        public long Mtime;
    }

    private readonly Dictionary<string, Entry> _files = new(StringComparer.OrdinalIgnoreCase);
    public Func<string, LocalObs?, LocalObs?>? StatHook { get; set; }

    public void Put(string rel, byte[] data, long mtime = 638000000000000000) =>
        _files[rel] = new Entry { Open = () => new MemoryStream(data, writable: false), Size = data.Length, Mtime = mtime };

    public void PutPattern(string rel, long size, long mtime = 638000000000000000) =>
        _files[rel] = new Entry { Open = () => new PatternStream(size), Size = size, Mtime = mtime };

    public void Touch(string rel, long mtime) => _files[rel].Mtime = mtime;

    public IEnumerable<LocalObs> Scan() => _files.Select(kv => new LocalObs(kv.Key, false, kv.Value.Size, kv.Value.Mtime, null));

    public LocalObs? Stat(string rel)
    {
        var obs = _files.TryGetValue(rel, out var e) ? new LocalObs(rel, false, e.Size, e.Mtime, null) : null;
        return StatHook is null ? obs : StatHook(rel, obs);
    }

    public Stream OpenRead(string rel) => _files[rel].Open();
    public void Move(string from, string to) { _files[to] = _files[from]; _files.Remove(from); }
    public void Delete(string rel, bool recursive) => _files.Remove(rel);
    public void CreateDir(string rel) { }
    public void ReplaceFromTemp(string tempFullPath, string rel) => Put(rel, File.ReadAllBytes(tempFullPath));
    public string TempPath() => Path.Combine(Path.GetTempPath(), "own-mem-" + Guid.NewGuid().ToString("N"));
}

/// <summary>Belirli uzunlukta, konumdan türetilen baytlar üreten konumlanabilir akış (bellekte tutmaz).</summary>
public sealed class PatternStream(long length) : Stream
{
    public static byte At(long pos) => (byte)((pos * 31 + (pos >> 13)) & 0xFF);
    public override bool CanRead => true;
    public override bool CanSeek => true;
    public override bool CanWrite => false;
    public override long Length => length;
    public override long Position { get; set; }

    public override int Read(byte[] buffer, int offset, int count)
    {
        var n = (int)Math.Min(count, length - Position);
        if (n <= 0) return 0;
        for (var i = 0; i < n; i++) buffer[offset + i] = At(Position + i);
        Position += n;
        return n;
    }

    public override long Seek(long offset, SeekOrigin origin) => Position = origin switch
    {
        SeekOrigin.Begin => offset,
        SeekOrigin.Current => Position + offset,
        _ => length + offset,
    };

    public override void Flush() { }
    public override void SetLength(long value) => throw new NotSupportedException();
    public override void Write(byte[] buffer, int offset, int count) => throw new NotSupportedException();
}
