import Foundation

/// "Çevrimdışı kullanılabilir" dosyaların dizini (M8). Dosyalar uygulama kapsayıcısında
/// `<kök>/<düğüm kimliği>/<dosya adı>` altında durur (QuickLook ve paylaşım menüsü özgün adı görsün diye).
struct OfflineEntry: Codable, Hashable, Identifiable {
    let nodeId: String
    var name: String
    var version: Int
    var size: Int64
    var mime: String?
    var downloadedAt: Date

    var id: String { nodeId }
    var relativePath: String { OfflineIndex.relativePath(nodeId: nodeId, name: name) }
}

struct OfflineIndex: Codable, Equatable {
    private(set) var entries: [String: OfflineEntry] = [:]

    init(entries: [String: OfflineEntry] = [:]) {
        self.entries = entries
    }

    static func relativePath(nodeId: String, name: String) -> String {
        // Sunucu adları "/" içeremez; yine de savunma amaçlı ayıklanır.
        let safe = name.replacingOccurrences(of: "/", with: "_").replacingOccurrences(of: "\0", with: "")
        let leaf = (safe.isEmpty || safe == "." || safe == "..") ? "dosya" : safe
        return "\(nodeId)/\(leaf)"
    }

    var sortedEntries: [OfflineEntry] {
        entries.values.sorted { NodeSorter.compareNames($0.name, $1.name) == .orderedAscending }
    }

    var totalBytes: Int64 { entries.values.reduce(0) { $0 + $1.size } }

    func contains(_ nodeId: String) -> Bool { entries[nodeId] != nil }

    func entry(_ nodeId: String) -> OfflineEntry? { entries[nodeId] }

    /// Sunucudaki düğüm yerel kopyadan yeniyse (sürüm, ad ya da boyut değişti) true.
    func needsUpdate(_ node: Node) -> Bool {
        guard let e = entries[node.id] else { return false }
        return e.version != node.version || e.size != node.size || e.name != node.name
    }

    /// Yerel kopya güncellendi (ya da ilk kez indirildi).
    mutating func record(_ node: Node, at date: Date = Date()) {
        entries[node.id] = OfflineEntry(nodeId: node.id, name: node.name, version: node.version, size: node.size,
                                        mime: node.mime, downloadedAt: date)
    }

    @discardableResult
    mutating func remove(_ nodeId: String) -> OfflineEntry? {
        entries.removeValue(forKey: nodeId)
    }

    /// Sunucunun güncel düğümlerine göre plan: güncellenecekler ve (çöpe gitmiş/silinmiş) kaldırılacaklar.
    /// `missing`: sunucuda artık bulunamayan (404) kimlikler.
    func refreshPlan(current: [Node], missing: Set<String>) -> (update: [Node], remove: [String]) {
        var update: [Node] = []
        var remove: [String] = Array(missing.filter { entries[$0] != nil })
        for n in current where entries[n.id] != nil {
            if n.isTrashed {
                remove.append(n.id)
            } else if needsUpdate(n) {
                update.append(n)
            }
        }
        return (update, remove.sorted())
    }

    // MARK: Kalıcılık

    static func load(from url: URL) -> OfflineIndex {
        guard let data = try? Data(contentsOf: url) else { return OfflineIndex() }
        let d = JSONDecoder()
        d.dateDecodingStrategy = .iso8601
        return (try? d.decode(OfflineIndex.self, from: data)) ?? OfflineIndex()
    }

    func save(to url: URL) throws {
        let e = JSONEncoder()
        e.dateEncodingStrategy = .iso8601
        e.outputFormatting = [.sortedKeys]
        let data = try e.encode(self)
        try FileManager.default.createDirectory(at: url.deletingLastPathComponent(), withIntermediateDirectories: true)
        try data.write(to: url, options: .atomic)
    }
}
