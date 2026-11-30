import UIKit

/// Küçük resimler (GET nodes/{id}/thumb, Bearer). Bellekte NSCache; aynı anda aynı istekten bir tane.
actor ThumbnailLoader {
    static let shared = ThumbnailLoader()

    private let cache = NSCache<NSString, UIImage>()
    private var running: [String: Task<UIImage?, Never>] = [:]

    init() {
        cache.countLimit = 400
    }

    func image(for node: Node, client: APIClient) async -> UIImage? {
        let key = "\(node.id)-\(node.version)" as NSString
        if let img = cache.object(forKey: key) { return img }
        if let t = running[key as String] { return await t.value }
        let t = Task<UIImage?, Never> {
            guard let data = try? await client.data("nodes/\(node.id)/thumb") else { return nil }
            return UIImage(data: data)
        }
        running[key as String] = t
        let img = await t.value
        running[key as String] = nil
        if let img { cache.setObject(img, forKey: key) }
        return img
    }

    func purge() {
        cache.removeAllObjects()
    }
}
