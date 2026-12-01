import Foundation

/// Liste sıralaması (sunucudaki `sort=name|date|size`, `dir=asc|desc` ile aynı anlam). Klasörler her zaman önce.
/// `date` dosyanın kendi tarihidir (ARCHITECTURE §3.1), kopyalandığı/yüklendiği gün değil.
enum SortKey: String, CaseIterable, Codable, Identifiable {
    case name, date, size

    var id: String { rawValue }

    var title: String {
        switch self {
        case .name: return "Ad"
        case .date: return "Tarih"
        case .size: return "Boyut"
        }
    }

    /// Kayıtlı tercih (AppStorage) → anahtar. Eski sürümün "updated" tercihi Tarih'e dönüşür.
    static func stored(_ raw: String) -> SortKey {
        if raw == "updated" { return .date }
        return SortKey(rawValue: raw) ?? .name
    }

    /// Drive gibi: ad artan, tarih ve boyut azalan varsayılır.
    var defaultAscending: Bool { self == .name }
}

struct SortOrder: Codable, Equatable {
    var key: SortKey
    var ascending: Bool

    static let `default` = SortOrder(key: .name, ascending: true)

    /// Aynı anahtar seçilirse yön değişir; farklı anahtarda o anahtarın varsayılan yönü.
    func toggled(_ k: SortKey) -> SortOrder {
        k == key ? SortOrder(key: k, ascending: !ascending) : SortOrder(key: k, ascending: k.defaultAscending)
    }

    var query: [String: String] { ["sort": key.rawValue, "dir": ascending ? "asc" : "desc"] }
}

enum NodeSorter {
    private static let locale = Locale(identifier: "tr_TR")

    /// Türkçe, büyük/küçük harf ve aksan duyarsız, sayıları doğal sırada karşılaştırır ("Dosya 2" < "Dosya 10").
    static func compareNames(_ a: String, _ b: String) -> ComparisonResult {
        a.compare(b, options: [.caseInsensitive, .diacriticInsensitive, .numeric], range: nil, locale: locale)
    }

    static func sorted(_ nodes: [Node], by order: SortOrder) -> [Node] {
        nodes.sorted { a, b in
            // Klasörler (ve klasör kısayolları değil, yalnız gerçek klasörler) önce.
            if a.isFolder != b.isFolder { return a.isFolder }
            let r: ComparisonResult
            switch order.key {
            case .name:
                r = compareNames(a.name, b.name)
            case .size:
                r = a.size == b.size ? .orderedSame : (a.size < b.size ? .orderedAscending : .orderedDescending)
            case .date:
                let da = a.contentDate ?? .distantPast, db = b.contentDate ?? .distantPast
                r = da == db ? .orderedSame : (da < db ? .orderedAscending : .orderedDescending)
            }
            if r == .orderedSame {
                // Kararlı ikincil sıra: ad, sonra kimlik (yön uygulanmaz).
                let n = compareNames(a.name, b.name)
                if n != .orderedSame { return n == .orderedAscending }
                return a.id < b.id
            }
            return order.ascending ? r == .orderedAscending : r == .orderedDescending
        }
    }
}

/// Gelişmiş arama filtresi (spec §4 GET search).
struct SearchFilter: Equatable {
    enum TypeFilter: String, CaseIterable, Identifiable {
        case folder, document, spreadsheet, presentation, pdf, image, video, audio, archive, shortcut
        var id: String { rawValue }
        var title: String {
            switch self {
            case .folder: return "Klasörler"
            case .document: return "Belgeler"
            case .spreadsheet: return "E-tablolar"
            case .presentation: return "Sunumlar"
            case .pdf: return "PDF'ler"
            case .image: return "Resimler"
            case .video: return "Videolar"
            case .audio: return "Ses"
            case .archive: return "Arşivler"
            case .shortcut: return "Kısayollar"
            }
        }
    }

    enum Modified: String, CaseIterable, Identifiable {
        case today, d7 = "7d", d30 = "30d", thisYear = "this_year", lastYear = "last_year"
        var id: String { rawValue }
        var title: String {
            switch self {
            case .today: return "Bugün"
            case .d7: return "Son 7 gün"
            case .d30: return "Son 30 gün"
            case .thisYear: return "Bu yıl"
            case .lastYear: return "Geçen yıl"
            }
        }
    }

    enum Owner: String, CaseIterable, Identifiable {
        case me, others
        var id: String { rawValue }
        var title: String { self == .me ? "Bana ait" : "Başkalarına ait" }
    }

    var text: String = ""
    var type: TypeFilter?
    var modified: Modified?
    var owner: Owner?
    var starredOnly = false
    var inFolder: String?
    /// YYYY-MM-DD: o yerel günde oluşturulan ya da değiştirilen (uygulamalar arası "o günün dosyaları").
    var day: String?

    static let maxLength = 200

    var isEmpty: Bool {
        text.trimmingCharacters(in: .whitespacesAndNewlines).isEmpty && type == nil && modified == nil && owner == nil && !starredOnly && inFolder == nil && day == nil
    }

    var query: [String: String] {
        var q: [String: String] = [:]
        let t = String(text.trimmingCharacters(in: .whitespacesAndNewlines).prefix(Self.maxLength))
        if !t.isEmpty { q["q"] = t }
        if let type { q["type"] = type.rawValue }
        if let modified { q["modified"] = modified.rawValue }
        if let owner { q["owner"] = owner.rawValue }
        if starredOnly { q["starred"] = "1" }
        if let inFolder { q["in"] = inFolder }
        if let day { q["day"] = day }
        return q
    }
}
