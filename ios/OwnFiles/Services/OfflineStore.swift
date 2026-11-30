import Foundation

/// "Çevrimdışı kullanılabilir" dosyalar (M8): Application Support/Offline altında saklanır, yedeklenmez.
/// Açılışta sunucudaki sürümle karşılaştırılıp güncellenir.
@MainActor
final class OfflineStore: ObservableObject {
    static let shared = OfflineStore()

    @Published private(set) var index: OfflineIndex
    @Published private(set) var downloading: Set<String> = []
    @Published var lastError: String?

    private let root: URL
    private var indexURL: URL { root.appendingPathComponent("index.json") }

    private init() {
        let support = FileManager.default.urls(for: .applicationSupportDirectory, in: .userDomainMask)[0]
        root = support.appendingPathComponent("Offline", isDirectory: true)
        try? FileManager.default.createDirectory(at: root, withIntermediateDirectories: true)
        var values = URLResourceValues()
        values.isExcludedFromBackup = true
        var r = root
        try? r.setResourceValues(values)
        index = OfflineIndex.load(from: root.appendingPathComponent("index.json"))
    }

    func contains(_ id: String) -> Bool { index.contains(id) }

    func fileURL(_ entry: OfflineEntry) -> URL { root.appendingPathComponent(entry.relativePath) }

    /// Güncel yerel kopya (sürüm tutuyorsa).
    func localURL(for node: Node) -> URL? {
        guard let e = index.entry(node.id), !index.needsUpdate(node) else { return nil }
        let u = fileURL(e)
        return FileManager.default.fileExists(atPath: u.path) ? u : nil
    }

    func makeAvailable(_ node: Node) async {
        guard node.isFile, let client = Session.shared.client else { return }
        downloading.insert(node.id)
        defer { downloading.remove(node.id) }
        do {
            try await download(node, client: client)
        } catch {
            lastError = error.localizedDescription
        }
    }

    private func download(_ node: Node, client: APIClient) async throws {
        let rel = OfflineIndex.relativePath(nodeId: node.id, name: node.name)
        let dest = root.appendingPathComponent(rel)
        // Eski adla kalan kopyayı temizle.
        if let old = index.entry(node.id), old.relativePath != rel { try? FileManager.default.removeItem(at: fileURL(old)) }
        try await client.download("nodes/\(node.id)/content", to: dest)
        index.record(node)
        save()
    }

    func remove(_ id: String) {
        try? FileManager.default.removeItem(at: root.appendingPathComponent(id, isDirectory: true))
        index.remove(id)
        save()
    }

    func removeAll() {
        for e in index.sortedEntries { try? FileManager.default.removeItem(at: root.appendingPathComponent(e.nodeId, isDirectory: true)) }
        index = OfflineIndex()
        save()
    }

    /// Açılışta: her dosyanın güncel halini sor; değişeni indir, çöpe gideni/silineni kaldır.
    func refresh() async {
        guard let client = Session.shared.client, !index.entries.isEmpty else { return }
        var current: [Node] = []
        var missing: Set<String> = []
        for id in index.entries.keys {
            do {
                current.append(try await client.node(id).node)
            } catch let e as APIError {
                if e.status == 404 { missing.insert(id) }
                if case .unreachable = e { return } // Tailscale kapalı: sonra yeniden denenir
            } catch {}
        }
        let plan = index.refreshPlan(current: current, missing: missing)
        for id in plan.remove { remove(id) }
        for n in plan.update {
            downloading.insert(n.id)
            try? await download(n, client: client)
            downloading.remove(n.id)
        }
    }

    private func save() {
        try? index.save(to: indexURL)
    }
}
