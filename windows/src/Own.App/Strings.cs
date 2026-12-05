namespace Own.App;

/// <summary>Arayüz metinleri (Türkçe).</summary>
internal static class Strings
{
    public const string AppName = "Own";
    public const string NavName = "OwnFiles";

    // Tepsi
    public const string TipSynced = "Own — Eşit";
    public const string TipSyncing = "Own — Eşitleniyor";
    public const string TipPaused = "Own — Duraklatıldı";
    public const string TipOffline = "Own — Sunucuya ulaşılamıyor";
    public const string TipError = "Own — Hata";
    public const string TipSignedOut = "Own — Giriş yapın";
    public const string TipStarting = "Own — Başlatılıyor";
    public const string TipRootMissing = "Own — Eşitleme klasörü bulunamadı";

    public const string MenuOpenFolder = "OwnFiles klasörünü aç";
    public const string MenuOpenWeb = "Web'de aç";
    public const string MenuPause = "Duraklat";
    public const string MenuResume = "Devam et";
    public const string MenuSyncNow = "Şimdi eşitle";
    public const string MenuStatus = "Durum";
    public const string MenuSettings = "Ayarlar";
    public const string MenuSignIn = "Giriş yap…";
    public const string MenuExit = "Çıkış";

    // Durum
    public const string StateIdle = "Eşit";
    public const string StateSyncing = "Eşitleniyor…";
    public const string StatePaused = "Duraklatıldı";
    public const string StateOffline = "Sunucuya ulaşılamıyor. Tailscale bağlı mı?";
    public const string StateError = "Bazı öğeler eşitlenemedi";
    public const string StateSignedOut = "Oturum kapandı — yeniden giriş yapın";
    public const string StateStarting = "Başlatılıyor…";
    public const string StateRootMissing = "Eşitleme klasörü bulunamadı";

    // Bildirimler
    public const string SignedOutNotice = "Oturum kapandı — yeniden giriş yapın";
    public const string EngineCrashed = "Eşitleme beklenmedik bir hatayla durdu";
    public const string UpdateInstalling = "Own {0} yükleniyor";
    public const string Updated = "Own {0} sürümüne güncellendi";
    public const string UpdateAvailable = "Own {0} hazır — Ayarlar'dan yükleyebilirsiniz";

    // Giriş
    public const string LoginTitle = "Own — Giriş";
    public const string LoginIntro = "Own, OwnFiles hesabınıza tarayıcı üzerinden bağlanır; parolanız bu uygulamaya yazılmaz.";
    public const string LoginButton = "Tarayıcıda giriş yap";
    public const string LoginWaiting = "Tarayıcıda bu kodu görmelisiniz:";
    public const string LoginCountdown = "Kalan süre: {0}";
    public const string LoginExpired = "Sürenin doldu. Yeniden deneyin.";
    public const string LoginDenied = "Bağlantı web'de reddedildi.";
    public const string LoginUsed = "Bu giriş isteği zaten kullanıldı. Yeniden deneyin.";
    public const string LoginDone = "Bağlandı: {0}";
    public const string LoginServer = "Sunucu adresi";
    public const string LoginBadServer = "Geçersiz sunucu adresi (https:// ile başlamalı).";
    public const string Retry = "Yeniden dene";
    public const string Cancel = "Vazgeç";

    // Ayarlar
    public const string SignOutConfirm = "Hesaptan çıkılsın mı?\n\nEşitleme durur ve Gezgin'deki OwnFiles kaydı kaldırılır. İndirilmiş dosyalar bu bilgisayarda normal dosya olarak kalır; indirilmemiş (yalnız bulutta) öğeler kaldırılır — içerikleri sunucuda durur.";
    public const string FolderChangeConfirm = "Eşitleme klasörü değişsin mi?\n\nEski klasörün kaydı kaldırılır (dosyalar taşınmaz) ve tüm içerik yeni klasöre yeniden yer tutucu olarak gelir.";
    public const string ServerChangeConfirm = "Sunucu adresi değişirse yeniden giriş yapmanız gerekir. Devam edilsin mi?";
    public const string MassDeleteRemote = "{0} öğe bu bilgisayarda silindi.\n\nSunucuda da çöpe atılsın mı? (Sunucu çöp kutusu 30 gün saklar.)\n\nEvet = çöpe at · Hayır = geri yükle";
    public const string MassDeleteLocal = "Sunucuda {0} öğe silindi.\n\nBu bilgisayardan da kaldırılsın mı?\n\nEvet = kaldır · Hayır = yerelde tut ve yeniden yükle";
}
