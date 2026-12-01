import SwiftUI
import UIKit

/// Gelen bağlantılar (onOpenURL) ve kardeş uygulamaları açma. Sözleşme: ../docs/INTEGRATION.md.
@MainActor
final class LinkRouter: ObservableObject {
    static let shared = LinkRouter()

    /// Giriş ekranının işleyeceği QR eşleştirmesi (Kamera ile okutulup uygulama açıldığında).
    @Published var pendingPair: PairRequest?
    /// Oturum açıkken gösterilecek içerik (klasör, dosya, gün, arama).
    @Published var presented: LinkedContent?
    @Published var message: String?

    private init() {}

    func handle(_ url: URL) {
        guard let link = AppLinks.parse(url) else { return }
        switch link {
        case let .pair(server, code):
            if Session.shared.isLoggedIn {
                message = "Bu cihazda zaten oturum açık. Başka bir hesapla bağlamak için önce Hesap → Çıkış yapın."
            } else {
                pendingPair = PairRequest(server: server, code: code)
            }
        case let .folder(id): show(.folder(id))
        case let .file(id): show(.file(id))
        case let .day(d): show(.day(d))
        case let .search(q): show(.search(q))
        }
    }

    private func show(_ c: LinkedContent) {
        guard Session.shared.isLoggedIn else {
            message = "Bağlantıyı açmak için önce oturum açın."
            return
        }
        presented = c
    }

    /// Kardeş uygulamayı şemasıyla açar; yüklü değilse "… yüklü değil — TestFlight'tan yükleyin" döner.
    static func open(_ app: SiblingApp, url: URL? = nil) -> String? {
        let target = url ?? app.rootURL
        guard UIApplication.shared.canOpenURL(target) else { return app.notInstalledMessage }
        UIApplication.shared.open(target)
        return nil
    }

    /// Dosyanın kendi tarihinin günü (fotoğrafın çekildiği gün; kullanıcının saat diliminde).
    static func day(of node: Node) -> String? {
        guard let d = node.contentDate else { return nil }
        let tz = Session.shared.user?.timezone.flatMap(TimeZone.init(identifier:))
        return AppLinks.day(of: d, timeZone: tz)
    }
}

struct PairRequest: Equatable {
    let server: URL
    let code: String
}

enum LinkedContent: Identifiable, Equatable {
    case folder(String), file(String), day(String), search(String)

    var id: String {
        switch self {
        case let .folder(s): return "folder-\(s)"
        case let .file(s): return "file-\(s)"
        case let .day(s): return "day-\(s)"
        case let .search(s): return "search-\(s)"
        }
    }
}
