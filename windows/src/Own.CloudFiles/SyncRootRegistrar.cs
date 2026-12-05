using System.Runtime.InteropServices;
using System.Security.Principal;
using System.Text;
using Microsoft.Win32;
using Windows.Security.Cryptography;
using Windows.Storage;
using Windows.Storage.Provider;
using Windows.Win32;
using Windows.Win32.Storage.CloudFilters;

namespace Own.CloudFiles;

/// <param name="SyncRootId">"Own!&lt;SID&gt;!&lt;hesap&gt;" (§4.1).</param>
/// <param name="Context">UTF-8 "&lt;sunucu&gt;|&lt;user_id&gt;" — kökün başka hesaba ait olup olmadığı denetimi.</param>
public sealed record SyncRootConfig(string SyncRootId, string Path, string DisplayName, string IconResource, string Version,
    Uri? RecycleBinUri, string Context, Guid NavPaneClsid, Guid ProviderId);

public enum RegistrationMethod
{
    WinRt,
    Win32Fallback,
}

public sealed record RegistrationResult(RegistrationMethod Method, bool NavPaneWritten, string? Warning);

/// <summary>
/// Eşitleme kökü kaydı (§4.1–4.2). Birincil yol WinRT <see cref="StorageProviderSyncRootManager.Register"/> (Windows'un
/// kendisi gezinti bölmesi girişini ve kabuk anahtarlarını yazar); başarısızsa Win32 <c>CfRegisterSyncRoot</c> + HKCU gezinti
/// bölmesi anahtarları. İdempotenttir: her açılışta çağrılır.
/// </summary>
public static class SyncRootRegistrar
{
    public const string ProviderName = "Own";
    /// <summary>Own sağlayıcı kimliği (sabit).</summary>
    public static readonly Guid OwnProviderId = new("5d6f1d5a-0c7e-4a43-9a3b-6f0d1b6c2a11");

    /// <summary>"Own!&lt;SID&gt;!&lt;e-posta&gt;@&lt;host&gt;" — '!' ve '\' karakterleri hesap kısmından ayıklanır.</summary>
    public static string MakeId(string email, string host)
    {
        var sid = WindowsIdentity.GetCurrent().User?.Value ?? "S-0";
        var account = new string($"{email}@{host}".Select(c => c is '!' or '\\' or '/' || char.IsControl(c) ? '_' : c).ToArray());
        return $"{ProviderName}!{sid}!{account}";
    }

    public static async Task<RegistrationResult> EnsureAsync(SyncRootConfig c)
    {
        Directory.CreateDirectory(c.Path);
        try
        {
            await RegisterWinRtAsync(c);
            // WinRT kaydı gezinti girişini kendisi oluşturur; eski yedek girişler kalmışsa iki "OwnFiles" görünmesin.
            NavigationPane.Remove(c.NavPaneClsid);
            NavigationPane.RemoveStale();
            return new RegistrationResult(RegistrationMethod.WinRt, false, null);
        }
        catch (Exception e) when (e is COMException or UnauthorizedAccessException or ArgumentException or InvalidOperationException)
        {
            RegisterWin32(c);
            string? warning = "WinRT kaydı başarısız: " + e.Message;
            try
            {
                WriteSyncRootManagerKeys(c);
            }
            catch (Exception k) when (k is UnauthorizedAccessException or System.Security.SecurityException or IOException)
            {
                warning += " · HKLM SyncRootManager yazılamadı (ilerleme çubuğu görünmeyebilir)";
            }
            NavigationPane.RemoveStale(keep: c.NavPaneClsid);
            NavigationPane.Add(c.NavPaneClsid, c.DisplayName, c.Path, c.IconResource);
            return new RegistrationResult(RegistrationMethod.Win32Fallback, true, warning);
        }
    }

    private static async Task RegisterWinRtAsync(SyncRootConfig c)
    {
        var folder = await StorageFolder.GetFolderFromPathAsync(c.Path);
        var info = new StorageProviderSyncRootInfo
        {
            Id = c.SyncRootId,
            Path = folder,
            DisplayNameResource = c.DisplayName,
            IconResource = c.IconResource,
            HydrationPolicy = StorageProviderHydrationPolicy.Full,
            HydrationPolicyModifier = StorageProviderHydrationPolicyModifier.None,
            PopulationPolicy = StorageProviderPopulationPolicy.AlwaysFull,
            InSyncPolicy = StorageProviderInSyncPolicy.PreserveInsyncForSyncEngine,
            HardlinkPolicy = StorageProviderHardlinkPolicy.None,
            ShowSiblingsAsGroup = false,
            Version = c.Version,
            AllowPinning = true,
            Context = CryptographicBuffer.ConvertStringToBinary(c.Context, BinaryStringEncoding.Utf8),
        };
        if (c.RecycleBinUri is not null) info.RecycleBinUri = c.RecycleBinUri;
        StorageProviderSyncRootManager.Register(info);
    }

    private static unsafe void RegisterWin32(SyncRootConfig c)
    {
        var identity = Encoding.UTF8.GetBytes(c.Context);
        fixed (char* name = ProviderName)
        fixed (char* version = c.Version)
        fixed (byte* id = identity)
        {
            var reg = new CF_SYNC_REGISTRATION
            {
                StructSize = (uint)sizeof(CF_SYNC_REGISTRATION),
                ProviderName = name,
                ProviderVersion = version,
                SyncRootIdentity = id,
                SyncRootIdentityLength = (uint)identity.Length,
                FileIdentity = null,
                FileIdentityLength = 0,
                ProviderId = c.ProviderId,
            };
            var pol = new CF_SYNC_POLICIES
            {
                StructSize = (uint)sizeof(CF_SYNC_POLICIES),
                Hydration = new CF_HYDRATION_POLICY
                {
                    Primary = CF_HYDRATION_POLICY_PRIMARY.CF_HYDRATION_POLICY_FULL,
                    Modifier = CF_HYDRATION_POLICY_MODIFIER.CF_HYDRATION_POLICY_MODIFIER_NONE,
                },
                Population = new CF_POPULATION_POLICY
                {
                    Primary = CF_POPULATION_POLICY_PRIMARY.CF_POPULATION_POLICY_ALWAYS_FULL,
                    Modifier = CF_POPULATION_POLICY_MODIFIER.CF_POPULATION_POLICY_MODIFIER_NONE,
                },
                InSync = CF_INSYNC_POLICY.CF_INSYNC_POLICY_PRESERVE_INSYNC_FOR_SYNC_ENGINE,
                HardLink = CF_HARDLINK_POLICY.CF_HARDLINK_POLICY_NONE,
                PlaceholderManagement = CF_PLACEHOLDER_MANAGEMENT_POLICY.CF_PLACEHOLDER_MANAGEMENT_POLICY_DEFAULT,
            };
            var hr = PInvoke.CfRegisterSyncRoot(c.Path, reg, pol, CF_REGISTER_FLAGS.CF_REGISTER_FLAG_MARK_IN_SYNC_ON_ROOT);
            if (hr.Value < 0)
                hr = PInvoke.CfRegisterSyncRoot(c.Path, reg, pol,
                    CF_REGISTER_FLAGS.CF_REGISTER_FLAG_UPDATE | CF_REGISTER_FLAGS.CF_REGISTER_FLAG_MARK_IN_SYNC_ON_ROOT);
            Native.Check(hr, "CfRegisterSyncRoot");
        }
    }

    private const string SyncRootManagerKey = @"SOFTWARE\Microsoft\Windows\CurrentVersion\Explorer\SyncRootManager\";

    /// <summary>Nextcloud'un yaptığı gibi HKLM SyncRootManager anahtarları (yönetici değilse başarısız olur; ölümcül değil).</summary>
    private static void WriteSyncRootManagerKeys(SyncRootConfig c)
    {
        using var key = Registry.LocalMachine.CreateSubKey(SyncRootManagerKey + c.SyncRootId);
        key.SetValue("Flags", 34, RegistryValueKind.DWord);
        key.SetValue("DisplayNameResource", c.DisplayName, RegistryValueKind.ExpandString);
        key.SetValue("IconResource", c.IconResource, RegistryValueKind.ExpandString);
        key.SetValue("NamespaceCLSID", c.NavPaneClsid.ToString("B").ToUpperInvariant());
        using var users = key.CreateSubKey("UserSyncRoots");
        users.SetValue(WindowsIdentity.GetCurrent().User?.Value ?? "S-0", c.Path);
    }

    /// <summary>Bu klasör için kayıtlı bir eşitleme kökü var mı (kimliği)?</summary>
    public static string? FindRegisteredId(string path)
    {
        try
        {
            foreach (var r in StorageProviderSyncRootManager.GetCurrentSyncRoots())
                if (string.Equals(r.Path?.Path?.TrimEnd('\\'), Path.GetFullPath(path).TrimEnd('\\'), StringComparison.OrdinalIgnoreCase))
                    return r.Id;
        }
        catch (COMException)
        {
        }
        return null;
    }

    /// <summary>
    /// Kaydı kaldırır (§4.1). Çağıran önce motoru durdurmuş ve sağlayıcı bağlantısını kesmiş olmalıdır (aksi halde yer tutucu
    /// silme geri çağrısı sunucuda çöpe atma tetikler). Hidrate yer tutucular normal dosyaya döndürülür;
    /// <paramref name="removeDehydrated"/> doğruysa hidrate olmayanlar silinir (içerikleri zaten sunucuda).
    /// </summary>
    public static UnregisterReport Unregister(SyncRootConfig c, bool removeDehydrated)
    {
        var report = new UnregisterReport();
        if (Directory.Exists(c.Path)) PlaceholderOps.RevertTree(c.Path, removeDehydrated, report);
        try
        {
            StorageProviderSyncRootManager.Unregister(c.SyncRootId);
        }
        catch (Exception e) when (e is COMException or ArgumentException or UnauthorizedAccessException)
        {
            report.Warnings.Add("WinRT kaydı kaldırılamadı: " + e.Message);
        }
        var hr = PInvoke.CfUnregisterSyncRoot(c.Path);
        if (hr.Value < 0) report.Warnings.Add($"CfUnregisterSyncRoot 0x{hr.Value:X8}");
        NavigationPane.Remove(c.NavPaneClsid);
        NavigationPane.RemoveStale();
        try
        {
            Registry.LocalMachine.DeleteSubKeyTree(SyncRootManagerKey + c.SyncRootId, throwOnMissingSubKey: false);
        }
        catch (Exception e) when (e is UnauthorizedAccessException or System.Security.SecurityException or IOException)
        {
        }
        return report;
    }
}

public sealed class UnregisterReport
{
    public int Reverted { get; set; }
    public int RemovedDehydrated { get; set; }
    public List<string> Warnings { get; } = [];
}
