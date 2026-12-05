using Microsoft.Win32;

namespace Own.App;

/// <summary>Windows ile başlat: <c>HKCU\Software\Microsoft\Windows\CurrentVersion\Run\Own</c>.</summary>
internal static class AutoStart
{
    private const string RunKey = @"Software\Microsoft\Windows\CurrentVersion\Run";
    private const string ValueName = "Own";

    public static string Command => $"\"{AppPaths.Exe}\" --background";

    public static bool IsEnabled()
    {
        using var k = Registry.CurrentUser.OpenSubKey(RunKey);
        return k?.GetValue(ValueName) is string;
    }

    public static void Set(bool enabled)
    {
        using var k = Registry.CurrentUser.CreateSubKey(RunKey);
        if (enabled) k.SetValue(ValueName, Command);
        else k.DeleteValue(ValueName, throwOnMissingValue: false);
    }
}
