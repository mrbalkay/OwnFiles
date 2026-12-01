import Foundation

/// Video oynatma kalitesi (GET nodes/{id}/video?quality=auto|original, ARCHITECTURE §4).
/// auto: 720p akış kopyası (yoksa oynatılabilir orijinal); original: +faststart kopya ya da orijinal.
enum VideoQuality: String, CaseIterable, Codable, Identifiable {
    case auto, original

    var id: String { rawValue }

    var title: String { self == .auto ? "Otomatik" : "Orijinal" }

    var query: [String: String] { ["quality": rawValue] }

    static func path(nodeId: String) -> String { "nodes/\(nodeId)/video" }
    static func infoPath(nodeId: String) -> String { "nodes/\(nodeId)/video/info" }
}

/// GET nodes/{id}/video/info → {auto, original, proxy, playable, width, height, duration, vcodec}
struct VideoInfo: Codable, Equatable {
    /// O kalitede şu an sunulacak tür: proxy | web | faststart | original; nil = hazır değil.
    let auto: String?
    let original: String?
    /// ready | pending | failed | not_needed | none
    let proxy: String?
    let playable: Bool?
    let width: Int?
    let height: Int?
    let duration: Double?
    let vcodec: String?

    func variant(_ q: VideoQuality) -> String? { q == .auto ? auto : original }
    func isReady(_ q: VideoQuality) -> Bool { variant(q) != nil }

    var resolutionText: String? {
        guard let width, let height, width > 0, height > 0 else { return nil }
        return "\(width)×\(height)"
    }

    /// Kısa kenar (dikey videoda genişlik).
    private var shortEdge: Int? {
        guard let width, let height, width > 0, height > 0 else { return nil }
        return min(width, height)
    }

    /// "Otomatik (720p)", "Orijinal (1080p)".
    func label(for q: VideoQuality) -> String {
        guard let edge = shortEdge else { return q.title }
        let p: Int
        if q == .auto && auto == "proxy" {
            p = min(edge, 720)
        } else {
            p = edge
        }
        return "\(q.title) (\(p)p)"
    }

    /// 61.5 → "1:01", 3725 → "1:02:05".
    static func durationText(_ seconds: Double?) -> String? {
        guard let seconds, seconds.isFinite, seconds >= 0 else { return nil }
        let t = Int(seconds)
        let h = t / 3600, m = (t % 3600) / 60, s = t % 60
        if h > 0 { return String(format: "%d:%02d:%02d", h, m, s) }
        return String(format: "%d:%02d", m, s)
    }
}
