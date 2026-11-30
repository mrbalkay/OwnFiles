import Foundation

/// Önizleme ve paylaşım için indirilen dosyalar (Caches/Preview; sistem gerektiğinde silebilir).
/// Çevrimdışı kopyası güncel olan dosya indirilmeden oradan açılır.
enum FileCache {
    static var root: URL {
        FileManager.default.urls(for: .cachesDirectory, in: .userDomainMask)[0].appendingPathComponent("Preview", isDirectory: true)
    }

    static func url(for node: Node, versionId: Int? = nil) -> URL {
        let folder = versionId.map { "\(node.id)-s\($0)" } ?? "\(node.id)-v\(node.version)"
        return root.appendingPathComponent(OfflineIndex.relativePath(nodeId: folder, name: node.name))
    }

    /// Dosyanın yerel kopyasını döner (gerekirse indirir).
    @MainActor
    static func local(for node: Node, versionId: Int? = nil, client: APIClient, progress: DownloadProgress? = nil) async throws -> URL {
        if versionId == nil, let offline = OfflineStore.shared.localURL(for: node) { return offline }
        let dest = url(for: node, versionId: versionId)
        if FileManager.default.fileExists(atPath: dest.path) { return dest }
        let path = versionId.map { "nodes/\(node.id)/versions/\($0)/content" } ?? "nodes/\(node.id)/content"
        try await client.download(path, to: dest, delegate: progress)
        return dest
    }

    static func clear() {
        try? FileManager.default.removeItem(at: root)
    }

    static func size() -> Int64 {
        guard let e = FileManager.default.enumerator(at: root, includingPropertiesForKeys: [.fileSizeKey]) else { return 0 }
        var total: Int64 = 0
        for case let u as URL in e {
            total += Int64((try? u.resourceValues(forKeys: [.fileSizeKey]).fileSize) ?? 0)
        }
        return total
    }
}

/// İndirme ilerlemesi (URLSession görev temsilcisi; ilerleme ana iş parçacığında yayınlanır).
final class DownloadProgress: NSObject, ObservableObject, URLSessionTaskDelegate {
    @Published var fraction: Double = 0
    private var observation: NSKeyValueObservation?

    func urlSession(_ session: URLSession, didCreateTask task: URLSessionTask) {
        observation = task.progress.observe(\.fractionCompleted) { [weak self] p, _ in
            let f = p.fractionCompleted
            DispatchQueue.main.async { self?.fraction = f }
        }
    }
}
