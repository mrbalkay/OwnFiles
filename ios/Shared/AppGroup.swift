import Foundation

/// Uygulama ile paylaşım uzantısı arasında ortak alan (App Group `group.net.balkay.ownfiles`):
/// sunucu adresi (ortak UserDefaults), jeton (Keychain'de grup erişimiyle) ve uzantının devrettiği dosyalar.
/// Grup imzada yoksa (ör. developer portalında henüz tanımlı değilse) uygulama yine çalışır; yalnız uzantı giriş
/// bilgisini göremez.
enum AppGroup {
    static let id = "group.net.balkay.ownfiles"

    static var containerURL: URL? {
        FileManager.default.containerURL(forSecurityApplicationGroupIdentifier: id)
    }

    static var isAvailable: Bool { containerURL != nil }

    /// Ortak ayarlar; grup yoksa nil.
    static var defaults: UserDefaults? {
        isAvailable ? UserDefaults(suiteName: id) : nil
    }

    /// Uzantının uygulamaya devrettiği dosyalar.
    static var inbox: ShareInbox? {
        containerURL.map { ShareInbox(directory: $0.appendingPathComponent("Inbox", isDirectory: true)) }
    }

    /// Uzantının yükleme öncesi dosyaları hazırladığı klasör (grup yoksa geçici klasör).
    static var stagingURL: URL {
        let base = containerURL?.appendingPathComponent("Staging", isDirectory: true)
            ?? FileManager.default.temporaryDirectory.appendingPathComponent("Staging", isDirectory: true)
        return base
    }

    // MARK: Sunucu adresi

    private static let serverKey = "serverURL"

    static func storeServer(_ url: URL) {
        UserDefaults.standard.set(url.absoluteString, forKey: serverKey)
        defaults?.set(url.absoluteString, forKey: serverKey)
    }

    /// Önce ortak ayarlar (uzantı yalnız buradan okuyabilir), sonra uygulamanın kendi ayarları.
    static func storedServer() -> URL? {
        let s = defaults?.string(forKey: serverKey) ?? UserDefaults.standard.string(forKey: serverKey)
        return s.flatMap(URL.init(string:))
    }

    // MARK: Uzantının son seçtiği klasör

    static func lastShareFolder() -> (id: String?, name: String)? {
        guard let d = defaults, let name = d.string(forKey: "share.lastFolderName") else { return nil }
        return (d.string(forKey: "share.lastFolderId"), name)
    }

    static func setLastShareFolder(id: String?, name: String) {
        defaults?.set(id, forKey: "share.lastFolderId")
        defaults?.set(name, forKey: "share.lastFolderName")
    }
}
