import SwiftUI
import AVKit
import AVFoundation

/// Videoyu indirmeden akışla oynatır (GET nodes/{id}/video?quality=auto|original, Range destekli).
/// "auto" sunucudaki 720p akış kopyasıdır: 100–200 MB'lık videolar ev bağlantısı / Tailscale üzerinden de hemen başlar.
/// Hazır değilse (202) 5 sn'de bir yeniden sorar; eski sunucuda ya da oynatılamazsa indirip QuickLook ile açmaya düşer.
@MainActor
final class VideoStreamModel: ObservableObject {
    enum Phase: Equatable {
        case idle
        case loading
        /// Sunucu akış kopyasını hazırlıyor (202).
        case preparing
        case playing
        /// Akış yok (eski sunucu) ya da oynatılamıyor: indirip QuickLook ile aç.
        case fallback(String?)
    }

    @Published private(set) var phase: Phase = .idle
    @Published private(set) var info: VideoInfo?
    @Published private(set) var quality: VideoQuality
    @Published private(set) var player: AVPlayer?

    private var nodeId: String?
    private var client: APIClient?
    private var work: Task<Void, Never>?
    private var statusObservation: NSKeyValueObservation?
    private static let qualityKey = "video.quality"

    init() {
        let raw = UserDefaults.standard.string(forKey: Self.qualityKey) ?? VideoQuality.auto.rawValue
        quality = VideoQuality(rawValue: raw) ?? .auto
    }

    func start(node: Node, client: APIClient) {
        stop()
        nodeId = node.id
        self.client = client
        phase = .loading
        work = Task { [weak self] in
            guard let self else { return }
            // Bilgi (kalite etiketleri) ve oynatma birbirini beklemez.
            async let meta: Void = self.loadInfo()
            await self.play(at: .zero)
            _ = await meta
        }
    }

    func select(_ q: VideoQuality) {
        guard q != quality, nodeId != nil else { return }
        quality = q
        UserDefaults.standard.set(q.rawValue, forKey: Self.qualityKey)
        let time = player?.currentTime() ?? .zero
        work?.cancel()
        work = Task { [weak self] in await self?.play(at: time) }
    }

    func stop() {
        work?.cancel()
        work = nil
        statusObservation = nil
        player?.pause()
        player = nil
        info = nil
        nodeId = nil
        phase = .idle
    }

    func label(for q: VideoQuality) -> String {
        info?.label(for: q) ?? q.title
    }

    // MARK: İç işler

    private func loadInfo() async {
        guard let client, let nodeId else { return }
        info = try? await client.send("GET", VideoQuality.infoPath(nodeId: nodeId), as: VideoInfo.self)
    }

    private func play(at time: CMTime) async {
        guard let client, let nodeId else { return }
        let q = quality
        var tries = 0
        while !Task.isCancelled {
            let status: Int
            do {
                status = try await client.probe(VideoQuality.path(nodeId: nodeId), query: q.query)
            } catch is CancellationError {
                return
            } catch {
                phase = .fallback(error.localizedDescription)
                return
            }
            if Task.isCancelled || nodeId != self.nodeId { return }
            switch status {
            case 200, 206:
                attachPlayer(nodeId: nodeId, quality: q, client: client, at: time)
                return
            case 202:
                phase = .preparing
                tries += 1
                if tries > 120 { // ~10 dk
                    phase = .fallback("Video hazırlanamadı.")
                    return
                }
                try? await Task.sleep(nanoseconds: 5_000_000_000)
                if tries % 6 == 0 { await loadInfo() }
            case 409:
                phase = .fallback("Bu video akışla oynatılamıyor.")
                return
            default:
                // 404/405/422: akış ucu olmayan eski sunucu.
                phase = .fallback(nil)
                return
            }
        }
    }

    private func playbackFailed() {
        player?.pause()
        phase = .fallback("Video akışla oynatılamadı.")
    }

    private func attachPlayer(nodeId: String, quality: VideoQuality, client: APIClient, at time: CMTime) {
        let url = client.url(VideoQuality.path(nodeId: nodeId), query: quality.query)
        var headers: [String: String] = [:]
        if let token = client.token { headers["Authorization"] = "Bearer " + token }
        let asset = AVURLAsset(url: url, options: ["AVURLAssetHTTPHeaderFieldsKey": headers])
        let item = AVPlayerItem(asset: asset)
        item.preferredForwardBufferDuration = 8
        statusObservation = item.observe(\.status, options: [.new]) { [weak self] item, _ in
            guard item.status == .failed else { return }
            Task { @MainActor [weak self] in
                self?.playbackFailed()
            }
        }
        try? AVAudioSession.sharedInstance().setCategory(.playback, mode: .moviePlayback)
        if let player {
            player.replaceCurrentItem(with: item)
        } else {
            player = AVPlayer(playerItem: item)
        }
        if time.seconds > 0 {
            player?.seek(to: time, toleranceBefore: .zero, toleranceAfter: .positiveInfinity)
        }
        player?.play()
        phase = .playing
    }
}

/// AVPlayerViewController sarmalayıcı (sistem denetimleri, Resim içinde Resim, AirPlay).
struct PlayerController: UIViewControllerRepresentable {
    let player: AVPlayer

    func makeUIViewController(context: Context) -> AVPlayerViewController {
        let c = AVPlayerViewController()
        c.player = player
        c.allowsPictureInPicturePlayback = true
        c.videoGravity = .resizeAspect
        return c
    }

    func updateUIViewController(_ c: AVPlayerViewController, context: Context) {
        if c.player !== player { c.player = player }
    }
}

/// Önizleyicideki video alanı.
struct VideoStreamView: View {
    let node: Node
    @ObservedObject var model: VideoStreamModel
    /// İndirip QuickLook ile aç.
    let onDownload: () -> Void

    var body: some View {
        ZStack {
            Color.black.ignoresSafeArea()
            content
        }
    }

    @ViewBuilder
    private var content: some View {
        switch model.phase {
        case .playing:
            if let player = model.player {
                PlayerController(player: player)
            }
        case .preparing:
            waiting(title: "Video hazırlanıyor…",
                    text: "Hızlı oynatma için akış kopyası oluşturuluyor. Hazır olunca kendiliğinden başlar.")
        case let .fallback(message):
            fallback(message)
        case .idle, .loading:
            waiting(title: "Video açılıyor…", text: nil)
        }
    }

    private func waiting(title: String, text: String?) -> some View {
        VStack(spacing: 16) {
            NodeThumbnail(node: node, cornerRadius: 12)
                .frame(width: 220, height: 140)
                .opacity(0.8)
            ProgressView().tint(.white)
            Text(title).font(.headline).foregroundStyle(Color.white)
            if let text {
                Text(text).font(.footnote).foregroundStyle(Color.white.opacity(0.7)).multilineTextAlignment(.center)
            }
            Button("Orijinali indir ve aç", action: onDownload)
                .buttonStyle(.bordered)
                .tint(.white)
                .padding(.top, 4)
        }
        .padding(32)
    }

    private func fallback(_ message: String?) -> some View {
        VStack(spacing: 14) {
            Image(systemName: "film").font(.system(size: 40)).foregroundStyle(Color.white.opacity(0.7))
            Text(message ?? "Video indirilerek açılacak.").font(.headline).foregroundStyle(Color.white).multilineTextAlignment(.center)
            Text(ByteFormat.string(node.size)).font(.footnote).foregroundStyle(Color.white.opacity(0.7))
            Button("İndir ve aç", action: onDownload).buttonStyle(.borderedProminent)
        }
        .padding(32)
    }
}

/// Kalite seçimi (araç çubuğunda).
struct VideoQualityMenu: View {
    @ObservedObject var model: VideoStreamModel

    var body: some View {
        Menu {
            Picker("Kalite", selection: Binding(get: { model.quality }, set: { model.select($0) })) {
                ForEach(VideoQuality.allCases) { q in
                    Text(model.label(for: q)).tag(q)
                }
            }
            if let d = VideoInfo.durationText(model.info?.duration) {
                Text("Süre \(d)")
            }
        } label: {
            Image(systemName: model.quality == .auto ? "dial.medium" : "sparkles.tv")
        }
        .accessibilityLabel("Video kalitesi")
    }
}
