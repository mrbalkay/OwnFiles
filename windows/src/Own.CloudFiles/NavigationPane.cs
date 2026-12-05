using Microsoft.Win32;

namespace Own.CloudFiles;

/// <summary>
/// Klasik "bulut depolama sağlayıcısı" gezinti bölmesi girişi (HKCU, yönetici gerekmez; tasarım §4.2b). Yalnız yedek
/// yolda ya da WinRT kaydı gezinti girişi oluşturmadığında yazılır — ikisi birden olursa Gezgin'de iki "OwnFiles" görünür.
/// </summary>
public static class NavigationPane
{
    public const string ApplicationName = "Own";
    private const string ShellFolderInstanceClsid = "{0E5AAE11-A475-4c5b-AB00-C66DE400274E}";
    private const string NameSpaceKey = @"Software\Microsoft\Windows\CurrentVersion\Explorer\Desktop\NameSpace";
    private const string HideDesktopIconsKey = @"Software\Microsoft\Windows\CurrentVersion\Explorer\HideDesktopIcons\NewStartPanel";

    private static string ClsidKey(Guid clsid, bool wow64) =>
        (wow64 ? @"Software\Classes\Wow6432Node\CLSID\" : @"Software\Classes\CLSID\") + clsid.ToString("B").ToUpperInvariant();

    public static void Add(Guid clsid, string displayName, string targetFolder, string iconResource, RegistryKey? hkcu = null)
    {
        hkcu ??= Registry.CurrentUser;
        foreach (var wow in new[] { false, true })
        {
            using var key = hkcu.CreateSubKey(ClsidKey(clsid, wow));
            key.SetValue("", displayName);
            key.SetValue("System.IsPinnedToNameSpaceTree", 1, RegistryValueKind.DWord);
            key.SetValue("SortOrderIndex", 0x41, RegistryValueKind.DWord);
            using (var icon = key.CreateSubKey("DefaultIcon")) icon.SetValue("", iconResource, RegistryValueKind.ExpandString);
            using (var inproc = key.CreateSubKey("InProcServer32"))
                inproc.SetValue("", @"%systemroot%\system32\shell32.dll", RegistryValueKind.ExpandString);
            using (var instance = key.CreateSubKey("Instance"))
            {
                instance.SetValue("CLSID", ShellFolderInstanceClsid);
                using var bag = instance.CreateSubKey("InitPropertyBag");
                bag.SetValue("Attributes", 0x11, RegistryValueKind.DWord);
                bag.SetValue("TargetFolderPath", targetFolder, RegistryValueKind.ExpandString);
            }
            using (var sf = key.CreateSubKey("ShellFolder"))
            {
                sf.SetValue("FolderValueFlags", 0x28, RegistryValueKind.DWord);
                sf.SetValue("Attributes", unchecked((int)0xF080004D), RegistryValueKind.DWord);
            }
        }
        using (var ns = hkcu.CreateSubKey(NameSpaceKey + "\\" + clsid.ToString("B").ToUpperInvariant()))
        {
            ns.SetValue("", displayName);
            ns.SetValue("ApplicationName", ApplicationName);
        }
        using (var hide = hkcu.CreateSubKey(HideDesktopIconsKey))
            hide.SetValue(clsid.ToString("B").ToUpperInvariant(), 1, RegistryValueKind.DWord);
    }

    public static bool Exists(Guid clsid, RegistryKey? hkcu = null)
    {
        hkcu ??= Registry.CurrentUser;
        using var key = hkcu.OpenSubKey(NameSpaceKey + "\\" + clsid.ToString("B").ToUpperInvariant());
        return key is not null;
    }

    public static void Remove(Guid clsid, RegistryKey? hkcu = null)
    {
        hkcu ??= Registry.CurrentUser;
        var id = clsid.ToString("B").ToUpperInvariant();
        hkcu.DeleteSubKeyTree(ClsidKey(clsid, false), throwOnMissingSubKey: false);
        hkcu.DeleteSubKeyTree(ClsidKey(clsid, true), throwOnMissingSubKey: false);
        hkcu.DeleteSubKeyTree(NameSpaceKey + "\\" + id, throwOnMissingSubKey: false);
        using var hide = hkcu.OpenSubKey(HideDesktopIconsKey, writable: true);
        hide?.DeleteValue(id, throwOnMissingValue: false);
    }

    /// <summary>Kalmış eski Own girişlerini (ApplicationName = "Own") bulup siler; <paramref name="keep"/> hariç.</summary>
    public static int RemoveStale(Guid? keep = null, RegistryKey? hkcu = null)
    {
        hkcu ??= Registry.CurrentUser;
        using var ns = hkcu.OpenSubKey(NameSpaceKey);
        if (ns is null) return 0;
        var removed = 0;
        foreach (var name in ns.GetSubKeyNames())
        {
            if (!Guid.TryParse(name, out var g) || g == keep) continue;
            using var k = ns.OpenSubKey(name);
            if (k?.GetValue("ApplicationName") as string != ApplicationName) continue;
            Remove(g, hkcu);
            removed++;
        }
        return removed;
    }
}
