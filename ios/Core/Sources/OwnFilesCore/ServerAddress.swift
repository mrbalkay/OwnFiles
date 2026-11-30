import Foundation

/// Sunucu adresi (M1) ve API yolları.
enum ServerAddress {
    /// Adres alanındaki örnek (spec M1): Tailscale serve (https, :8444). Gerçek adres kullanıcıya özgüdür.
    static let placeholder = "https://<makine>.<tailnet>.ts.net:8444"

    /// Kullanıcının yazdığını düzeltir: boşluklar ve sondaki "/" atılır, şema yoksa https eklenir.
    static func normalize(_ raw: String) -> URL? {
        var s = raw.trimmingCharacters(in: .whitespacesAndNewlines)
        while s.hasSuffix("/") { s.removeLast() }
        if s.isEmpty { return nil }
        let lower = s.lowercased()
        if !lower.hasPrefix("http://") && !lower.hasPrefix("https://") { s = "https://" + s }
        guard let u = URL(string: s), let host = u.host, !host.isEmpty, !host.contains(" ") else { return nil }
        return u
    }

    /// `<sunucu>/api/v1/<yol>?<sorgu>` (sorgu anahtarları sıralı; testlerde kararlı).
    static func apiURL(base: URL, path: String, query: [String: String] = [:]) -> URL? {
        var b = base.absoluteString
        while b.hasSuffix("/") { b.removeLast() }
        var p = path
        while p.hasPrefix("/") { p.removeFirst() }
        guard var c = URLComponents(string: b + "/api/v1/" + p) else { return nil }
        if !query.isEmpty {
            c.queryItems = query.sorted { $0.key < $1.key }.map { URLQueryItem(name: $0.key, value: $0.value) }
            // "+" sunucuda boşluk sayılır; açıkça kodla.
            c.percentEncodedQuery = c.percentEncodedQuery?.replacingOccurrences(of: "+", with: "%2B")
        }
        return c.url
    }
}

/// Hata metinleri (Türkçe). Sunucunun `error.code` değerleri sözleşmedeki listeden.
enum ErrorText {
    static let unreachable = "Sunucuya ulaşılamıyor — Tailscale bağlı mı?"
    static let unauthorized = "Oturumun süresi doldu; yeniden giriş yapın."
    static let invalidResponse = "Sunucudan beklenmeyen yanıt."

    /// Sunucunun doğrulama hatası mesajları (ValidationError kodları).
    static let validationMessages: [String: String] = [
        "invalid_name": "Geçersiz ad. Ad şu karakterleri içeremez: \\ / : * ? \" < > |",
        "invalid_parent": "Hedef klasör geçersiz (bir klasör kendi içine taşınamaz).",
        "invalid_expiry": "Geçersiz geçerlilik süresi.",
        "password_too_short": "Parola en az 6 karakter olmalı.",
        "invalid_size": "Dosya boyutu geçersiz.",
        "chunk_too_large": "Parça çok büyük.",
        "invalid_ids": "Geçersiz seçim.",
        "invalid_sha256": "Dosya özeti geçersiz.",
        "invalid_role": "Geçersiz rol.",
        "invalid_email": "Geçersiz e-posta adresi.",
        "too_long": "Metin çok uzun.",
    ]

    /// `fallback`: sunucunun mesajı. Kod biçimindeyse (boşluksuz, ör. "invalid_name") bilinen metne çevrilir,
    /// bilinmiyorsa gösterilmez; cümleyse (sunucu Türkçe mesaj döndüyse) olduğu gibi kullanılır.
    static func forCode(_ code: String, fallback rawFallback: String? = nil) -> String {
        var fallback: String? = nil
        if let raw = rawFallback?.trimmingCharacters(in: .whitespacesAndNewlines), !raw.isEmpty {
            fallback = validationMessages[raw] ?? (raw.contains(" ") ? raw : nil)
        }
        switch code {
        case "invalid_credentials": return "E-posta ya da parola hatalı."
        case "unauthorized", "invalid_token": return unauthorized
        case "not_found": return "Öğe bulunamadı ya da erişiminiz yok."
        case "user_not_found": return "Bu e-postayla bir OwnFiles kullanıcısı yok."
        case "name_exists": return "Bu klasörde aynı adda bir öğe var."
        case "version_conflict": return "Dosya başka bir yerde değişti; listeyi yenileyin."
        case "offset_mismatch": return "Yükleme kaldığı yerden sürdürülüyor."
        case "incomplete": return "Yükleme tamamlanmadı."
        case "not_in_trash": return "Öğe çöpte değil."
        case "content_missing": return "Dosyanın içeriği sunucuda bulunamadı."
        case "quota_exceeded": return "Depolama kotanız doldu."
        case "zip_too_large": return "Seçim zip için çok büyük."
        case "checksum_mismatch": return "Dosya aktarım sırasında bozuldu; yeniden deneyin."
        case "invalid_code": return "Kodun süresi dolmuş, web'de yeni kod üretin"
        case "rate_limited": return "Çok fazla deneme; biraz sonra tekrar deneyin."
        case "forbidden": return "Bu işlem için yetkiniz yok."
        case "method_not_allowed": return "Sunucu bu işlemi desteklemiyor (sürüm eski olabilir)."
        case "validation_failed": return fallback ?? "Geçersiz değer."
        default: return fallback ?? "Sunucu hatası."
        }
    }

    /// NSURLErrorDomain kodlarından "sunucuya ulaşılamıyor" sayılanlar (Tailscale kapalı, ağ yok, DNS, zaman aşımı, TLS).
    static func isUnreachable(urlErrorCode code: Int) -> Bool {
        let codes: Set<Int> = [
            -1001, // timedOut
            -1003, // cannotFindHost
            -1004, // cannotConnectToHost
            -1005, // networkConnectionLost
            -1006, // dnsLookupFailed
            -1009, // notConnectedToInternet
            -1018, // internationalRoamingOff
            -1020, // dataNotAllowed
            -1200, // secureConnectionFailed
            -1202, // serverCertificateUntrusted
        ]
        return codes.contains(code)
    }
}
