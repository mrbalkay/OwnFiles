namespace Own.CloudFiles;

/// <summary>Hidrasyon görevi (güvenli bağlamda; <c>await</c> unsafe bağlamda kullanılamaz).</summary>
public sealed partial class CfProvider
{
    private async Task RunFetchAsync(Transfer t, FetchRequest req, CancellationTokenSource cts)
    {
        var sink = new Sink(t, req);
        try
        {
            await _handler.FetchAsync(req, sink, cts.Token).ConfigureAwait(false);
            await sink.CompleteAsync().ConfigureAwait(false);
        }
        catch (Exception e)
        {
            var status = e switch
            {
                OperationCanceledException => Native.STATUS_CLOUD_FILE_REQUEST_CANCELED,
                StalePlaceholderException => Native.STATUS_CLOUD_FILE_NOT_IN_SYNC,
                Own.Core.Api.ServerUnreachableException or HttpRequestException => Native.STATUS_CLOUD_FILE_NETWORK_UNAVAILABLE,
                _ => Native.STATUS_CLOUD_FILE_UNSUCCESSFUL,
            };
            sink.FailRemaining(status);
            if (e is not OperationCanceledException)
            {
                try { _handler.OnFetchFailed(req.RelPath, e); } catch (Exception) { }
            }
        }
        finally
        {
            _fetches.TryRemove(t.TransferKey, out _);
            cts.Dispose();
        }
    }

}
