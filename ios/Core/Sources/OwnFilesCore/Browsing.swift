import Foundation

/// Klasör ekranının iki bölümü: önce "Klasörler", sonra "Dosyalar" (kısayollar dosyalarla). Sıra korunur.
struct NodeSections: Equatable {
    let folders: [Node]
    let files: [Node]

    init(_ nodes: [Node]) {
        folders = nodes.filter(\.isFolder)
        files = nodes.filter { !$0.isFolder }
    }

    var isEmpty: Bool { folders.isEmpty && files.isEmpty }
}

/// Satır metinleri.
enum NodeText {
    /// "8 Mar 2022 · 2 KB" — tarih dosyanın kendi tarihidir; başkasına aitse sahibin adı da eklenir.
    static func subtitle(_ node: Node, now: Date = Date(), timeZone: TimeZone = .current) -> String {
        var parts: [String] = []
        if let d = node.contentDate { parts.append(DateText.short(d, now: now, timeZone: timeZone)) }
        if node.isFile { parts.append(ByteFormat.string(node.size)) }
        if !node.isOwner, let o = node.owner?.name { parts.append(o) }
        return parts.joined(separator: " · ")
    }
}

/// Yüklemede gönderilen istemci tarihi (`modified_at`) için denetimler.
enum UploadDates {
    /// Sunucunun da kabul ettiği aralık: 1971 ≤ tarih ≤ şimdi (+1 gün saat farkı payı).
    static func sane(_ date: Date?, now: Date = Date()) -> Date? {
        guard let date else { return nil }
        let min = Date(timeIntervalSince1970: 365 * 86_400)
        if date < min || date > now.addingTimeInterval(86_400) { return nil }
        return date
    }

    /// Dosyanın özgün tarihi: oluşturma ve değiştirme tarihlerinin makul olanlarından küçüğü
    /// (bazı kopyalama yolları birini yüklemenin yapıldığı güne çeker).
    static func fileDate(created: Date?, modified: Date?, now: Date = Date()) -> Date? {
        let c = sane(created, now: now), m = sane(modified, now: now)
        switch (c, m) {
        case let (c?, m?): return min(c, m)
        case let (c?, nil): return c
        case let (nil, m?): return m
        default: return nil
        }
    }
}
