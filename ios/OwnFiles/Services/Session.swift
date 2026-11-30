import Foundation
import SwiftUI
import UIKit

/// Oturum: sunucu adresi (UserDefaults, App Group ile ortak) ve jeton (Keychain, App Group erişim grubunda).
@MainActor
final class Session: ObservableObject {
    static let shared = Session()

    @Published private(set) var serverURL: URL?
    @Published private(set) var token: String?
    @Published private(set) var user: ServerUser?

    var isLoggedIn: Bool { serverURL != nil && token != nil }

    private init() {
        let storedServer = AppGroup.storedServer()
        let storedToken = Keychain.get("token")
        // Eski sürümden kalan oturum: jeton ve adres paylaşım uzantısının okuyabileceği yere taşınır.
        if let storedServer, let storedToken, AppGroup.isAvailable, !Keychain.isShared("token") {
            Keychain.set(storedToken, for: "token")
            AppGroup.storeServer(storedServer)
        }
        serverURL = storedServer
        token = storedToken
        if let data = UserDefaults.standard.data(forKey: "user") { user = try? JSONDecoder().decode(ServerUser.self, from: data) }
        _ = NotificationCenter.default.addObserver(forName: .ownFilesUnauthorized, object: nil, queue: .main) { _ in
            Task { @MainActor in Session.shared.dropToken() }
        }
    }

    var client: APIClient? {
        guard let serverURL else { return nil }
        return APIClient(baseURL: serverURL, token: token)
    }

    /// Nonisolated erişim (arka plan görevleri için): kayıtlı değerlerden istemci üretir.
    nonisolated static func storedClient() -> APIClient? {
        guard let u = AppGroup.storedServer(), let t = Keychain.get("token") else { return nil }
        return APIClient(baseURL: u, token: t)
    }

    func login(server: String, email: String, password: String) async throws {
        guard let url = ServerAddress.normalize(server) else {
            throw APIError.server(status: 0, code: "bad_url", message: "Geçerli bir sunucu adresi girin.", received: nil)
        }
        let client = APIClient(baseURL: url, token: nil)
        let body = LoginBody(email: email.trimmingCharacters(in: .whitespaces), password: password, deviceName: UIDevice.current.name, platform: "ios")
        let r: LoginResponse = try await client.send("POST", "auth/login", body: body)
        AppGroup.storeServer(url)
        Keychain.set(r.token, for: "token")
        UserDefaults.standard.set(try? JSONEncoder().encode(r.user), forKey: "user")
        serverURL = url
        token = r.token
        user = r.user
        UploadManager.shared.importSharedInbox()
    }

    func refreshUser() async {
        guard let client else { return }
        if let me: MeResponse = try? await client.send("GET", "me") {
            user = me.user
            UserDefaults.standard.set(try? JSONEncoder().encode(me.user), forKey: "user")
        }
    }

    func logout() async {
        if let client { _ = try? await client.send("POST", "auth/logout", body: EmptyBody(), as: OkResponse.self) }
        UploadManager.shared.cancelAll()
        OfflineStore.shared.removeAll()
        FileCache.clear()
        dropToken()
    }

    /// Jeton geçersiz ya da çıkış: yerel jeton silinir, giriş ekranına dönülür.
    func dropToken() {
        Keychain.delete("token")
        UserDefaults.standard.removeObject(forKey: "user")
        token = nil
        user = nil
    }
}
