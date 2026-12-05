using System.IO.Pipes;

namespace Own.App;

/// <summary>
/// Tek örnek: adlandırılmış Mutex <c>Local\Own.SingleInstance</c>. İkinci örnek adlandırılmış kanal <c>Own.Activate</c> ile
/// ilkine "öne gel" der ve çıkar.
/// </summary>
internal sealed class SingleInstance : IDisposable
{
    private const string MutexName = @"Local\Own.SingleInstance";
    private static readonly string PipeName = "Own.Activate." + Environment.UserName;
    private readonly Mutex _mutex;
    private readonly CancellationTokenSource _cts = new();

    private SingleInstance(Mutex m) => _mutex = m;

    public static SingleInstance? TryAcquire()
    {
        var m = new Mutex(true, MutexName, out var created);
        if (created) return new SingleInstance(m);
        m.Dispose();
        return null;
    }

    /// <summary>Çalışan örneğe "öne gel" iletisi gönderir.</summary>
    public static void SignalFirst(string message)
    {
        try
        {
            using var client = new NamedPipeClientStream(".", PipeName, PipeDirection.Out);
            client.Connect(2000);
            using var w = new StreamWriter(client);
            w.WriteLine(message);
        }
        catch (Exception e) when (e is IOException or TimeoutException or UnauthorizedAccessException)
        {
        }
    }

    public void Listen(Action<string> onMessage)
    {
        _ = Task.Run(async () =>
        {
            while (!_cts.IsCancellationRequested)
            {
                try
                {
                    await using var server = new NamedPipeServerStream(PipeName, PipeDirection.In, 1, PipeTransmissionMode.Byte,
                        PipeOptions.Asynchronous | PipeOptions.CurrentUserOnly);
                    await server.WaitForConnectionAsync(_cts.Token);
                    using var r = new StreamReader(server);
                    var line = await r.ReadLineAsync(_cts.Token);
                    onMessage(line ?? "");
                }
                catch (OperationCanceledException)
                {
                    return;
                }
                catch (IOException)
                {
                    await Task.Delay(500);
                }
            }
        });
    }

    public void Dispose()
    {
        _cts.Cancel();
        try { _mutex.ReleaseMutex(); } catch (ApplicationException) { }
        _mutex.Dispose();
    }
}
