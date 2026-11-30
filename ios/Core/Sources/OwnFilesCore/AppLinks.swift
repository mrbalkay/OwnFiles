import Foundation

/// Kardeş uygulamalar (OwnFiles, OwnMemories, OwnCalendar) arası bağlantılar ve QR ile eşleştirme.
/// Sözleşme: ../docs/INTEGRATION.md.
enum SiblingApp: String, CaseIterable, Identifiable {
    case ownfiles, ownmemories, owncalendar

    var id: String { rawValue }
    var scheme: String { rawValue }

    var name: String {
        switch self {
        case .ownfiles: return "OwnFiles"
        case .ownmemories: return "OwnMemories"
        case .owncalendar: return "OwnCalendar"
        }
    }

    var systemImage: String {
        switch self {
        case .ownfiles: return "folder.fill"
        case .ownmemories: return "photo.on.rectangle.angled"
        case .owncalendar: return "calendar"
        }
    }

    /// canOpenURL false olduğunda gösterilen metin.
    var notInstalledMessage: String { "\(name) yüklü değil — TestFlight'tan yükleyin" }

    /// Uygulamayı açan adres (ana ekran).
    var rootURL: URL { URL(string: "\(scheme)://")! }

    /// `<şema>://day/YYYY-MM-DD` (OwnMemories: o günün fotoğrafları, OwnCalendar: o gün, OwnFiles: o günün dosyaları).
    func dayURL(_ day: String) -> URL? {
        guard AppLinks.isDay(day) else { return nil }
        return URL(string: "\(scheme)://day/\(day)")
    }
}

/// Uygulamaya gelen bağlantı (onOpenURL).
enum IncomingLink: Equatable {
    /// `ownfiles://pair?server=<adres>&code=<kod>` — QR ile oturum açma.
    case pair(server: URL, code: String)
    case folder(String)
    case file(String)
    /// O yerel günde oluşturulan ya da değiştirilen dosyalar.
    case day(String)
    case search(String)
}

enum AppLinks {
    static func isDay(_ s: String) -> Bool {
        guard s.count == 10, s.range(of: #"^\d{4}-\d{2}-\d{2}$"#, options: .regularExpression) != nil else { return false }
        let f = DateFormatter()
        f.calendar = Calendar(identifier: .gregorian)
        f.locale = Locale(identifier: "en_US_POSIX")
        f.timeZone = TimeZone(identifier: "UTC")
        f.dateFormat = "yyyy-MM-dd"
        return f.date(from: s).map { f.string(from: $0) == s } ?? false
    }

    static func isUUID(_ s: String) -> Bool {
        s.range(of: #"^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$"#, options: .regularExpression) != nil
    }

    static func isPairCode(_ s: String) -> Bool {
        s.range(of: #"^[A-Za-z0-9_-]{16,64}$"#, options: .regularExpression) != nil
    }

    /// Bir anın verilen saat dilimindeki günü (YYYY-MM-DD). Saat dilimi yoksa cihazınki.
    static func day(of date: Date, timeZone: TimeZone? = nil) -> String {
        var cal = Calendar(identifier: .gregorian)
        cal.timeZone = timeZone ?? .current
        let c = cal.dateComponents([.year, .month, .day], from: date)
        return String(format: "%04d-%02d-%02d", c.year ?? 0, c.month ?? 0, c.day ?? 0)
    }

    /// QR yükü ya da `ownfiles://…` bağlantısı → IncomingLink. Başka şema veya geçersiz değer → nil.
    static func parse(_ url: URL) -> IncomingLink? {
        guard url.scheme?.lowercased() == SiblingApp.ownfiles.scheme,
              let comps = URLComponents(url: url, resolvingAgainstBaseURL: false) else { return nil }
        let host = (comps.host ?? "").lowercased()
        let parts = comps.path.split(separator: "/").map(String.init)
        let items = comps.queryItems ?? []
        func item(_ name: String) -> String? { items.first(where: { $0.name == name })?.value }
        switch host {
        case "pair":
            guard let raw = item("server"), let code = item("code"), isPairCode(code) else { return nil }
            let lower = raw.lowercased()
            guard lower.hasPrefix("https://") || lower.hasPrefix("http://"), let server = ServerAddress.normalize(raw) else { return nil }
            return .pair(server: server, code: code)
        case "folder":
            guard let id = parts.first?.lowercased(), isUUID(id) else { return nil }
            return .folder(id)
        case "file":
            guard let id = parts.first?.lowercased(), isUUID(id) else { return nil }
            return .file(id)
        case "day":
            guard let d = parts.first, isDay(d) else { return nil }
            return .day(d)
        case "search":
            let q = (item("q") ?? "").trimmingCharacters(in: .whitespacesAndNewlines)
            return q.isEmpty ? nil : .search(String(q.prefix(SearchFilter.maxLength)))
        default:
            return nil
        }
    }

    /// QR'dan okunan metin (bağlantı biçiminde değilse nil).
    static func parse(scanned text: String) -> IncomingLink? {
        guard let url = URL(string: text.trimmingCharacters(in: .whitespacesAndNewlines)) else { return nil }
        return parse(url)
    }
}

/// POST auth/pair gövdesi.
struct PairBody: Codable, Equatable {
    let code: String
    let deviceName: String
    let platform: String

    init(code: String, deviceName: String, platform: String = "ios") {
        self.code = code
        self.deviceName = deviceName
        self.platform = platform
    }

    enum CodingKeys: String, CodingKey {
        case code, platform
        case deviceName = "device_name"
    }
}
