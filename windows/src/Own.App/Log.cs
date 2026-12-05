using System.Globalization;
using System.Text.RegularExpressions;

namespace Own.App;

/// <summary>
/// Basit dosya günlüğü: <c>%LOCALAPPDATA%\Own\logs\own-YYYYMMDD.log</c>, 14 gün saklanır. Token ve poll_token yazılmaz
/// (Bearer değerleri ve uzun base64url dizileri maskelenir).
/// </summary>
internal static partial class Log
{
    private static readonly Lock Gate = new();

    [GeneratedRegex(@"(Bearer\s+)\S+|(poll_token""?\s*[:=]\s*""?)[A-Za-z0-9_\-]+|\b[A-Za-z0-9_\-]{40,}\b", RegexOptions.IgnoreCase)]
    private static partial Regex Secret();

    public static string Mask(string s) => Secret().Replace(s, m =>
        m.Groups[1].Success ? m.Groups[1].Value + "***" : m.Groups[2].Success ? m.Groups[2].Value + "***" : "***");

    public static void Info(string message) => Write("INFO", message);

    public static void Warn(string message) => Write("WARN", message);

    public static void Error(string message, Exception? e = null) => Write("ERROR", e is null ? message : message + " — " + e);

    private static void Write(string level, string message)
    {
        try
        {
            Directory.CreateDirectory(AppPaths.Logs);
            var now = DateTime.Now;
            var file = Path.Combine(AppPaths.Logs, "own-" + now.ToString("yyyyMMdd", CultureInfo.InvariantCulture) + ".log");
            var line = $"{now:yyyy-MM-dd HH:mm:ss.fff} {level} {Mask(message)}{Environment.NewLine}";
            lock (Gate) File.AppendAllText(file, line);
        }
        catch (IOException)
        {
        }
        catch (UnauthorizedAccessException)
        {
        }
    }

    public static void Cleanup()
    {
        try
        {
            if (!Directory.Exists(AppPaths.Logs)) return;
            foreach (var f in Directory.EnumerateFiles(AppPaths.Logs, "own-*.log"))
                if (File.GetLastWriteTimeUtc(f) < DateTime.UtcNow.AddDays(-14)) File.Delete(f);
        }
        catch (IOException)
        {
        }
    }
}
