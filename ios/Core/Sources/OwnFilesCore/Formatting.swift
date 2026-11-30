import Foundation

/// Bayt boyutu, Türkçe biçimde: "512 B", "1,5 KB", "12 MB", "3,2 GB" (1024 tabanlı, ondalık virgül).
enum ByteFormat {
    static func string(_ bytes: Int64) -> String {
        if bytes < 1024 { return "\(max(0, bytes)) B" }
        let units = ["KB", "MB", "GB", "TB", "PB"]
        var value = Double(bytes) / 1024
        var i = 0
        while value >= 1024 && i < units.count - 1 {
            value /= 1024
            i += 1
        }
        let text: String
        if value < 10 {
            let rounded = (value * 10).rounded() / 10
            if rounded >= 10 {
                text = "10"
            } else if rounded == rounded.rounded() {
                text = String(Int(rounded))
            } else {
                let whole = Int(rounded)
                let frac = Int(((rounded - Double(whole)) * 10).rounded())
                text = "\(whole),\(frac)"
            }
        } else {
            text = String(Int(value.rounded()))
        }
        return "\(text) \(units[i])"
    }

    /// "1,2 GB / 10 GB" ya da kota yoksa "1,2 GB kullanılıyor".
    static func usage(used: Int64, quota: Int64?) -> String {
        if let quota { return "\(string(used)) / \(string(quota))" }
        return "\(string(used)) kullanılıyor"
    }

    /// Kota doluluk oranı 0...1 (sınırsızsa nil).
    static func fraction(used: Int64, quota: Int64?) -> Double? {
        guard let quota, quota > 0 else { return nil }
        return min(1, max(0, Double(used) / Double(quota)))
    }
}

/// Sunucu zamanları: ISO-8601, UTC, `Z` (ör. 2026-11-30T10:00:00Z).
enum ISODate {
    static func parse(_ s: String) -> Date? {
        let f = ISO8601DateFormatter()
        f.formatOptions = [.withInternetDateTime]
        if let d = f.date(from: s) { return d }
        f.formatOptions = [.withInternetDateTime, .withFractionalSeconds]
        return f.date(from: s)
    }

    static func string(_ d: Date) -> String {
        let f = ISO8601DateFormatter()
        f.formatOptions = [.withInternetDateTime]
        return f.string(from: d)
    }
}

/// Türkçe tarih metinleri (Drive'daki "Değiştirilme" sütunu gibi).
enum DateText {
    static let months = ["Oca", "Şub", "Mar", "Nis", "May", "Haz", "Tem", "Ağu", "Eyl", "Eki", "Kas", "Ara"]
    static let monthsLong = ["Ocak", "Şubat", "Mart", "Nisan", "Mayıs", "Haziran", "Temmuz", "Ağustos", "Eylül", "Ekim", "Kasım", "Aralık"]

    private static func calendar(_ tz: TimeZone) -> Calendar {
        var c = Calendar(identifier: .gregorian)
        c.timeZone = tz
        return c
    }

    /// Bugün → "14:05", dün → "Dün 14:05", bu yıl → "12 Kas", daha eski → "12 Kas 2025".
    static func short(_ date: Date, now: Date = Date(), timeZone: TimeZone = .current) -> String {
        let cal = calendar(timeZone)
        let c = cal.dateComponents([.year, .month, .day, .hour, .minute], from: date)
        let hm = String(format: "%02d:%02d", c.hour ?? 0, c.minute ?? 0)
        if cal.isDate(date, inSameDayAs: now) { return hm }
        if let y = cal.date(byAdding: .day, value: -1, to: now), cal.isDate(date, inSameDayAs: y) { return "Dün \(hm)" }
        let nowYear = cal.component(.year, from: now)
        let m = months[max(0, min(11, (c.month ?? 1) - 1))]
        if c.year == nowYear { return "\(c.day ?? 1) \(m)" }
        return "\(c.day ?? 1) \(m) \(c.year ?? 0)"
    }

    /// "30 Kasım 2026 14:05"
    static func long(_ date: Date, timeZone: TimeZone = .current) -> String {
        let c = calendar(timeZone).dateComponents([.year, .month, .day, .hour, .minute], from: date)
        let m = monthsLong[max(0, min(11, (c.month ?? 1) - 1))]
        return "\(c.day ?? 1) \(m) \(c.year ?? 0) " + String(format: "%02d:%02d", c.hour ?? 0, c.minute ?? 0)
    }

    static func short(iso: String?, now: Date = Date(), timeZone: TimeZone = .current) -> String {
        guard let iso, let d = ISODate.parse(iso) else { return "" }
        return short(d, now: now, timeZone: timeZone)
    }

    static func long(iso: String?, timeZone: TimeZone = .current) -> String {
        guard let iso, let d = ISODate.parse(iso) else { return "–" }
        return long(d, timeZone: timeZone)
    }
}

/// Dosya türü (simge, adlandırma ve arama filtresi için).
enum FileKind: String, CaseIterable {
    case folder, shortcut, image, video, audio, pdf, document, spreadsheet, presentation, archive, text, other

    static func of(_ node: Node) -> FileKind {
        if node.isFolder { return .folder }
        if node.isShortcut { return .shortcut }
        return of(name: node.name, mime: node.mime)
    }

    static func of(name: String, mime: String?) -> FileKind {
        let ext = (name as NSString).pathExtension.lowercased()
        let m = (mime ?? "").lowercased()
        switch ext {
        case "pdf": return .pdf
        case "doc", "docx", "odt", "rtf", "pages": return .document
        case "xls", "xlsx", "ods", "csv", "numbers": return .spreadsheet
        case "ppt", "pptx", "odp", "key": return .presentation
        case "zip", "rar", "7z", "tar", "gz", "tgz", "bz2", "xz": return .archive
        case "txt", "md", "json", "xml", "log", "yml", "yaml", "ini", "html", "css", "js", "swift", "php", "py": return .text
        case "jpg", "jpeg", "png", "gif", "heic", "heif", "webp", "bmp", "tif", "tiff", "svg", "dng", "raw": return .image
        case "mp4", "mov", "m4v", "avi", "mkv", "webm", "3gp": return .video
        case "mp3", "m4a", "wav", "aac", "flac", "ogg", "opus", "aiff": return .audio
        default: break
        }
        if m.hasPrefix("image/") { return .image }
        if m.hasPrefix("video/") { return .video }
        if m.hasPrefix("audio/") { return .audio }
        if m == "application/pdf" { return .pdf }
        if m.hasPrefix("text/") { return .text }
        return .other
    }

    /// SF Symbols adı.
    var symbol: String {
        switch self {
        case .folder: return "folder.fill"
        case .shortcut: return "arrowshape.turn.up.right.fill"
        case .image: return "photo"
        case .video: return "film"
        case .audio: return "waveform"
        case .pdf: return "doc.richtext"
        case .document: return "doc.text"
        case .spreadsheet: return "tablecells"
        case .presentation: return "rectangle.on.rectangle.angled"
        case .archive: return "doc.zipper"
        case .text: return "doc.plaintext"
        case .other: return "doc"
        }
    }

    var title: String {
        switch self {
        case .folder: return "Klasör"
        case .shortcut: return "Kısayol"
        case .image: return "Resim"
        case .video: return "Video"
        case .audio: return "Ses"
        case .pdf: return "PDF"
        case .document: return "Belge"
        case .spreadsheet: return "E-tablo"
        case .presentation: return "Sunum"
        case .archive: return "Arşiv"
        case .text: return "Metin"
        case .other: return "Dosya"
        }
    }
}

/// Ad doğrulama (sunucudaki Windows uyumlu kuralların istemci tarafı ön denetimi; asıl karar sunucunun).
enum NameRules {
    private static let forbidden = CharacterSet(charactersIn: "\\/:*?\"<>|")
    private static let reserved: Set<String> = {
        var s: Set<String> = ["CON", "PRN", "AUX", "NUL"]
        for i in 1...9 { s.insert("COM\(i)"); s.insert("LPT\(i)") }
        return s
    }()

    /// Geçerliyse nil, değilse Türkçe hata metni.
    static func problem(_ raw: String) -> String? {
        let name = raw.precomposedStringWithCanonicalMapping
        if name.trimmingCharacters(in: .whitespaces).isEmpty || name == "." || name == ".." { return "Ad boş olamaz." }
        if name.unicodeScalars.contains(where: { forbidden.contains($0) || CharacterSet.controlCharacters.contains($0) }) {
            return "Ad şu karakterleri içeremez: \\ / : * ? \" < > |"
        }
        if name.hasSuffix(".") || name.hasSuffix(" ") { return "Ad nokta ya da boşlukla bitemez." }
        let base = name.split(separator: ".", maxSplits: 1, omittingEmptySubsequences: false).first.map(String.init) ?? name
        if reserved.contains(base.uppercased()) { return "Bu ad Windows'ta ayrılmıştır." }
        if name.utf8.count > 255 { return "Ad çok uzun." }
        return nil
    }
}
