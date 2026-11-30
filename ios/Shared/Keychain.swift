import Foundation
import Security

/// API jetonunu Keychain'de saklar (yalnız bu cihaz, ilk kilit açılışından sonra erişilebilir — arka plan yüklemeleri için).
/// App Group imzadaysa öğe grubun erişim grubuna yazılır; paylaşım uzantısı da okuyabilir. Grup yoksa
/// (errSecMissingEntitlement) uygulamanın kendi erişim grubuna yazılır.
enum Keychain {
    private static let service = "net.balkay.ownfiles"

    private static func base(_ account: String) -> [String: Any] {
        [kSecClass as String: kSecClassGenericPassword, kSecAttrService as String: service, kSecAttrAccount as String: account]
    }

    static func set(_ value: String, for account: String) {
        delete(account)
        var add = base(account)
        add[kSecValueData as String] = Data(value.utf8)
        add[kSecAttrAccessible as String] = kSecAttrAccessibleAfterFirstUnlockThisDeviceOnly
        if AppGroup.isAvailable {
            var shared = add
            shared[kSecAttrAccessGroup as String] = AppGroup.id
            if SecItemAdd(shared as CFDictionary, nil) == errSecSuccess { return }
        }
        SecItemAdd(add as CFDictionary, nil)
    }

    /// Erişim grubu belirtilmeden arar: uygulamanın ve grubun öğelerinin hepsine bakılır.
    static func get(_ account: String) -> String? {
        var q = base(account)
        q[kSecReturnData as String] = true
        q[kSecMatchLimit as String] = kSecMatchLimitOne
        var out: AnyObject?
        guard SecItemCopyMatching(q as CFDictionary, &out) == errSecSuccess, let data = out as? Data else { return nil }
        return String(data: data, encoding: .utf8)
    }

    /// Öğe grubun erişim grubunda mı (eski sürümün yazdığı jeton uzantıya taşınmak için yeniden yazılır).
    static func isShared(_ account: String) -> Bool {
        var q = base(account)
        q[kSecAttrAccessGroup as String] = AppGroup.id
        q[kSecMatchLimit as String] = kSecMatchLimitOne
        return SecItemCopyMatching(q as CFDictionary, nil) == errSecSuccess
    }

    static func delete(_ account: String) {
        SecItemDelete(base(account) as CFDictionary)
    }
}
