using Own.Core.Model;

namespace Own.CloudFiles.Tests;

/// <summary>
/// Gerçek Cloud Files: geçici klasörü eşitleme kökü olarak kaydeder, yer tutucu oluşturur, okuyunca FETCH_DATA ile hidrate eder,
/// sonra yer açar ve kaydı kaldırır. Yalnız Windows CI'da (bloklamayan adım).
/// </summary>
public class HydrationTests
{
    private static byte At(long pos) => (byte)((pos * 31 + (pos >> 13)) & 0xFF);

    private sealed class Handler : ICfHandler
    {
        public List<FetchRequest> Requests { get; } = [];

        public async Task FetchAsync(FetchRequest r, IFetchSink sink, CancellationToken ct)
        {
            lock (Requests) Requests.Add(r);
            var end = Math.Min(r.Offset + r.Length, r.FileSize);
            for (var pos = r.Offset; pos < end;)
            {
                var n = (int)Math.Min(65536, end - pos);
                var buf = new byte[n];
                for (var i = 0; i < n; i++) buf[i] = At(pos + i);
                await sink.WriteAsync(buf, ct);
                pos += n;
            }
        }

        public bool AllowDelete(string relPath, bool isDir) => true;
        public bool AllowRename(string from, string? to, bool isDir) => true;
        public bool AllowDehydrate(string relPath) => true;
        public void OnDeleted(string relPath, bool isDir) { }
        public void OnRenamed(string from, string? to, bool isDir) { }
        public void OnFetchFailed(string relPath, Exception error) { }
    }

    [Fact]
    public async Task Kayit_YerTutucu_Hidrasyon_YerAcma()
    {
        var root = Path.Combine(Path.GetTempPath(), "OwnCfTest-" + Guid.NewGuid().ToString("N")[..8]);
        var config = new SyncRootConfig(SyncRootRegistrar.MakeId("ci-" + Guid.NewGuid().ToString("N")[..6] + "@own.test", "own.test"),
            root, "Own Test", Environment.ProcessPath + ",0", "0.0.1", null, "own.test|1", Guid.NewGuid(), SyncRootRegistrar.OwnProviderId);
        const long size = 300_000;
        var handler = new Handler();
        CfProvider? provider = null;
        try
        {
            var reg = await SyncRootRegistrar.EnsureAsync(config);
            Console.WriteLine($"Kayıt: {reg.Method} {reg.Warning}");
            provider = new CfProvider(root, handler);
            provider.Connect();
            Assert.True(provider.Connected);

            var ops = new PlaceholderOps(root);
            var now = DateTimeOffset.UtcNow;
            ops.Create("", [
                new RemoteNode { Id = "d1", Kind = NodeKinds.Folder, Name = "Klasör", Version = 1, UpdatedAt = now, CreatedAt = now },
                new RemoteNode { Id = "n1", Kind = NodeKinds.File, Name = "veri.bin", Size = size, Version = 3, UpdatedAt = now, CreatedAt = now },
            ]);
            var full = Path.Combine(root, "veri.bin");
            Assert.True(PlaceholderOps.IsPlaceholder(full));
            Assert.True(PlaceholderOps.IsDehydrated((uint)File.GetAttributes(full)));
            Assert.Equal(size, new FileInfo(full).Length);
            Assert.Equal(("n1", 3L), ops.GetInfo("veri.bin")!.Identity);

            // Okuma → FETCH_DATA (ayrı iş parçacığı, zaman aşımıyla)
            var read = Task.Run(() => File.ReadAllBytes(full));
            Assert.Same(read, await Task.WhenAny(read, Task.Delay(TimeSpan.FromSeconds(60))));
            var data = await read;
            Assert.Equal(size, data.Length);
            for (var i = 0; i < data.Length; i += 997) Assert.Equal(At(i), data[i]);
            Assert.NotEmpty(handler.Requests);
            Assert.All(handler.Requests, r => Assert.Equal(("n1", 3L), (r.NodeId, r.Version)));
            Assert.False(PlaceholderOps.IsDehydrated((uint)File.GetAttributes(full)));

            ops.SetInSync("veri.bin", true);
            Assert.True(ops.GetInfo("veri.bin")!.InSync);

            ops.Dehydrate("veri.bin");
            Assert.True(PlaceholderOps.IsDehydrated((uint)File.GetAttributes(full)));
            Assert.True(Directory.Exists(Path.Combine(root, "Klasör")));
        }
        finally
        {
            provider?.Disconnect();
            var report = SyncRootRegistrar.Unregister(config, removeDehydrated: true);
            foreach (var w in report.Warnings) Console.WriteLine("Uyarı: " + w);
            try { Directory.Delete(root, true); } catch (IOException) { } catch (UnauthorizedAccessException) { }
        }
    }
}
