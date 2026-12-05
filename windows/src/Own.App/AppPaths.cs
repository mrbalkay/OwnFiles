using Own.Core.Rules;

namespace Own.App;

/// <summary>Uygulama verisi yerleri (<c>%LOCALAPPDATA%\Own</c>).</summary>
internal static class AppPaths
{
    public static string Data { get; } = Path.Combine(Environment.GetFolderPath(Environment.SpecialFolder.LocalApplicationData), "Own");
    public static string Settings => Path.Combine(Data, "settings.json");
    public static string Secrets => Data;
    public static string Logs => Path.Combine(Data, "logs");
    public static string Updates => Path.Combine(Data, "updates");
    public static string UserProfile => Environment.GetFolderPath(Environment.SpecialFolder.UserProfile);
    public static string Exe => Environment.ProcessPath ?? Path.Combine(AppContext.BaseDirectory, "Own.exe");

    /// <summary>Hesap başına durum klasörü: <c>accounts\&lt;e-posta@host&gt;</c> (ad kurallarına uygun hale getirilir).</summary>
    public static string Account(string email, string host)
    {
        var name = ConflictNamer.SanitizeComputer(email + "@" + host);
        return Path.Combine(Data, "accounts", name);
    }

    public const string TokenSecret = "account";
}
