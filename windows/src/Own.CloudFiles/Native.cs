using System.Runtime.InteropServices;
using Windows.Win32.Foundation;
using Windows.Win32.Storage.CloudFilters;

namespace Own.CloudFiles;

/// <summary>
/// CsWin32'nin üretmediği ya da elle yönetmemiz gereken yerel bildirimler. Değerler Windows.Win32.winmd metaverisinden
/// doğrulandı (STATUS_* ntstatus.h, FILE_ATTRIBUTE_* winnt.h).
/// </summary>
internal static unsafe class Native
{
    public const int STATUS_SUCCESS = 0;
    public const int STATUS_UNSUCCESSFUL = unchecked((int)0xC0000001);
    public const int STATUS_CLOUD_FILE_NOT_IN_SYNC = unchecked((int)0xC000CF08);
    public const int STATUS_CLOUD_FILE_NETWORK_UNAVAILABLE = unchecked((int)0xC000CF11);
    public const int STATUS_CLOUD_FILE_UNSUCCESSFUL = unchecked((int)0xC000CF12);
    public const int STATUS_CLOUD_FILE_IN_USE = unchecked((int)0xC000CF14);
    public const int STATUS_CLOUD_FILE_ACCESS_DENIED = unchecked((int)0xC000CF18);
    public const int STATUS_CLOUD_FILE_REQUEST_CANCELED = unchecked((int)0xC000CF1B);

    public const uint FILE_ATTRIBUTE_OFFLINE = 0x00001000;
    public const uint FILE_ATTRIBUTE_RECALL_ON_OPEN = 0x00040000;
    public const uint FILE_ATTRIBUTE_PINNED = 0x00080000;
    public const uint FILE_ATTRIBUTE_UNPINNED = 0x00100000;
    public const uint FILE_ATTRIBUTE_RECALL_ON_DATA_ACCESS = 0x00400000;

    /// <summary>Hidrasyon aktarımı 4096 bayt hizalı olmalı (son parça hariç).</summary>
    public const int CfBlockSize = 4096;

    /// <summary>
    /// <c>CF_CALLBACK_REGISTRATION</c> — CsWin32 sürümü yönetilen temsilci (delegate) alanı içerir ve tablo çağrı süresince
    /// geçici olarak sıralanır (marshal). Biz tabloyu yönetilmeyen bellekte, bağlantı ömrü boyunca sabit tutarız ve
    /// <c>UnmanagedCallersOnly</c> işlev işaretçileri kullanırız. Düzen: 4 bayt tür + 4 dolgu + 8 bayt işaretçi (x64).
    /// </summary>
    [StructLayout(LayoutKind.Sequential)]
    public struct CallbackRegistration
    {
        public CF_CALLBACK_TYPE Type;
        public delegate* unmanaged[Stdcall]<CF_CALLBACK_INFO*, CF_CALLBACK_PARAMETERS*, void> Callback;
    }

    [DllImport("cldapi.dll", ExactSpelling = true)]
    public static extern int CfConnectSyncRoot(char* syncRootPath, CallbackRegistration* callbackTable, void* callbackContext,
        CF_CONNECT_FLAGS connectFlags, CF_CONNECTION_KEY* connectionKey);

    public static void Check(HRESULT hr, string what)
    {
        if (hr.Value < 0) throw new CloudFilesException(what, hr.Value);
    }

    public static void Check(int hr, string what)
    {
        if (hr < 0) throw new CloudFilesException(what, hr);
    }

    /// <summary><c>CF_SIZE_OF_OP_PARAM(member)</c>: birleşimin (union) başlangıcı + üyenin boyutu.</summary>
    public static uint OpParamSize<T>() where T : unmanaged
    {
        CF_OPERATION_PARAMETERS p = default;
        var offset = (byte*)&p.Anonymous - (byte*)&p; // x64: 8 (ParamSize + dolgu)
        return (uint)(offset + sizeof(T));
    }
}

/// <summary>Cloud Files çağrısı başarısız (HRESULT).</summary>
public sealed class CloudFilesException(string what, int hresult)
    : IOException($"{what} başarısız (0x{hresult:X8})", hresult)
{
    public int Code => HResult;

    /// <summary>HRESULT_FROM_WIN32(ERROR_CLOUD_FILE_NOT_IN_SYNC) vb. için Win32 kodu.</summary>
    public int Win32Code => (HResult & unchecked((int)0xFFFF0000)) == unchecked((int)0x80070000) ? HResult & 0xFFFF : 0;
}
