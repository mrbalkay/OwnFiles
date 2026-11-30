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
        // Bu sürümden önce oturum açmış kullanıcı: yerel verinin sahibi odur.
        if let user, Self.localDataOwner == nil { Self.localDataOwner = user.id }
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
        finishLogin(url: url, response: r)
    }

    /// QR ile oturum açma: web'de üretilen 5 dakikalık tek kullanımlık kod (docs/INTEGRATION.md).
    func pair(server url: URL, code: String) async throws {
        let client = APIClient(baseURL: url, token: nil)
        let body = PairBody(code: code, deviceName: UIDevice.current.name, platform: "ios")
        let r: LoginResponse = try await client.send("POST", "auth/pair", body: body)
        finishLogin(url: url, response: r)
    }

    private func finishLogin(url: URL, response r: LoginResponse) {
        // Başka bir hesap giriyorsa önceki hesabın kuyruğu, çevrimdışı kopyaları, önbelleği ve paylaşım
        // gelen kutusu yeni hesaba taşınmasın: hepsi silinir (jeton süresi dolup başkası girdiğinde de).
        if AccountGuard.mustWipe(previousOwner: Self.localDataOwner, newUser: r.user.id, hasLocalData: Self.hasLocalData) {
            Self.wipeLocalData()
        }
        Self.localDataOwner = r.user.id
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
        Self.wipeLocalData()
        Self.localDataOwner = nil
        dropToken()
    }

    // MARK: Yerel verinin sahibi

    private static let ownerKey = "localDataOwner"

    /// Yükleme kuyruğu, çevrimdışı dizin, önizleme önbelleği ve gelen kutusu hangi kullanıcıya ait.
    private static var localDataOwner: Int? {
        get { UserDefaults.standard.object(forKey: ownerKey) as? Int }
        set {
            if let newValue { UserDefaults.standard.set(newValue, forKey: ownerKey) } else { UserDefaults.standard.removeObject(forKey: ownerKey) }
        }
    }

    private static var hasLocalData: Bool {
        !UploadManager.shared.jobs.isEmpty || !OfflineStore.shared.index.entries.isEmpty
            || !(AppGroup.inbox?.pending().isEmpty ?? true) || FileCache.size() > 0
    }

    private static func wipeLocalData() {
        UploadManager.shared.cancelAll()
        OfflineStore.shared.removeAll()
        FileCache.clear()
        if let inbox = AppGroup.inbox { for e in inbox.pending() { inbox.remove(e) } }
    }

    /// Jeton geçersiz ya da çıkış: yerel jeton silinir, giriş ekranına dönülür.
    func dropToken() {
        Keychain.delete("token")
        UserDefaults.standard.removeObject(forKey: "user")
        token = nil
        user = nil
    }
}
