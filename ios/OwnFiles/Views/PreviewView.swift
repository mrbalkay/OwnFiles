import SwiftUI
import QuickLook

/// Önizleme (M4): videolar indirilmeden akışla oynatılır (AVPlayer, VideoStreamModel); diğer dosyalar önbelleğe indirilip
/// QuickLook ile gösterilir (PDF, Office, resim — yakınlaştırmalı —, ses, metin). Önceki/sonraki, paylaş, ayrıntılar, yorumlar.
struct PreviewScreen: View {
    let request: PreviewRequest
    @EnvironmentObject private var session: Session
    @EnvironmentObject private var offline: OfflineStore
    @EnvironmentObject private var actions: NodeActionCenter
    @Environment(\.dismiss) private var dismiss
    @State private var index: Int
    @State private var localURL: URL?
    @State private var error: String?
    @State private var sheet: NodeSheet?
    @StateObject private var progress = DownloadProgress()
    @StateObject private var video = VideoStreamModel()
    /// Bu dosya için akış yerine indirip QuickLook ile açılsın (kullanıcı istedi ya da akış yok).
    @State private var downloadVideo = false

    init(request: PreviewRequest) {
        self.request = request
        _index = State(initialValue: request.index)
    }

    private var node: Node { request.nodes[max(0, min(index, request.nodes.count - 1))] }

    /// Video, çevrimdışı kopyası yoksa ve indirme istenmediyse akışla oynatılır.
    @MainActor
    private var streamsVideo: Bool {
        node.fileKind == .video && !downloadVideo && OfflineStore.shared.localURL(for: node) == nil
    }

    var body: some View {
        NavigationStack {
            Group {
                if streamsVideo {
                    VideoStreamView(node: node, model: video) { switchToDownload() }
                } else if let localURL {
                    QuickLookView(url: localURL).id(localURL)
                } else if let error {
                    ErrorStateView(message: error) { Task { await load() } }
                } else {
                    VStack(spacing: 14) {
                        NodeIcon(node: node, size: 64)
                        Text(node.name).font(.headline).multilineTextAlignment(.center)
                        ProgressView(value: progress.fraction).frame(width: 200)
                        Text(ByteFormat.string(node.size)).font(.caption).foregroundStyle(.secondary)
                    }
                    .padding()
                    .frame(maxWidth: .infinity, maxHeight: .infinity)
                }
            }
            .navigationTitle(node.name)
            .navigationBarTitleDisplayMode(.inline)
            .toolbar {
                ToolbarItem(placement: .topBarLeading) {
                    Button { dismiss() } label: { Image(systemName: "xmark") }.accessibilityLabel("Kapat")
                }
                ToolbarItemGroup(placement: .topBarTrailing) {
                    if streamsVideo && video.phase == .playing {
                        VideoQualityMenu(model: video)
                    }
                    if let localURL {
                        ShareLink(item: localURL) { Image(systemName: "square.and.arrow.up") }
                    }
                    Menu {
                        if localURL == nil {
                            Button { actions.send(node) } label: { Label("Gönder…", systemImage: "square.and.arrow.up") }
                        }
                        if node.canEdit {
                            Button { sheet = .link(node) } label: { Label("Bağlantıyı paylaş", systemImage: "link") }
                        }
                        Button { sheet = .members(node) } label: { Label("Kişilerle paylaş", systemImage: "person.badge.plus") }
                        Button { actions.toggleOffline(node) } label: {
                            Label(offline.contains(node.id) ? "Çevrimdışı kopyayı kaldır" : "Çevrimdışı kullanılabilir yap", systemImage: "arrow.down.circle")
                        }
                        Button { sheet = .details(node) } label: { Label("Ayrıntılar", systemImage: "info.circle") }
                        Button { sheet = .versions(node) } label: { Label("Sürümler", systemImage: "clock.arrow.circlepath") }
                    } label: {
                        Image(systemName: "ellipsis.circle")
                    }
                }
                ToolbarItemGroup(placement: .bottomBar) {
                    Button { index -= 1 } label: { Image(systemName: "chevron.left") }
                        .disabled(index <= 0)
                        .accessibilityLabel("Önceki")
                    Spacer()
                    Button { sheet = .comments(node) } label: {
                        Label(node.commentCount.map { "Yorumlar (\($0))" } ?? "Yorumlar", systemImage: "text.bubble")
                            .labelStyle(.titleAndIcon)
                    }
                    Spacer()
                    Text("\(index + 1) / \(request.nodes.count)").font(.caption.monospacedDigit()).foregroundStyle(.secondary)
                    Spacer()
                    Button { index += 1 } label: { Image(systemName: "chevron.right") }
                        .disabled(index >= request.nodes.count - 1)
                        .accessibilityLabel("Sonraki")
                }
            }
            .toolbarBackground(.visible, for: .navigationBar, .bottomBar)
        }
        .sheet(item: $sheet) { s in NodeSheetContent(sheet: s, actions: actions) }
        .task(id: index) { await open() }
        .onChange(of: video.phase) { _, phase in
            // Akış ucu olmayan eski sunucu: sormadan indirip aç.
            if phase == .fallback(nil) { switchToDownload() }
        }
        .onDisappear { video.stop() }
    }

    @MainActor
    private func open() async {
        downloadVideo = false
        localURL = nil
        error = nil
        if streamsVideo, let client = session.client {
            video.start(node: node, client: client)
        } else {
            video.stop()
            await load()
        }
    }

    @MainActor
    private func switchToDownload() {
        video.stop()
        downloadVideo = true
        Task { await load() }
    }

    private func load() async {
        guard let client = session.client else { return }
        localURL = nil
        error = nil
        progress.fraction = 0
        let current = node
        do {
            let url = try await FileCache.local(for: current, client: client, progress: progress)
            if current.id == node.id { localURL = url }
        } catch is CancellationError {
        } catch {
            self.error = error.localizedDescription
        }
    }
}

/// QLPreviewController sarmalayıcı (tek öğe; önceki/sonraki SwiftUI tarafında).
struct QuickLookView: UIViewControllerRepresentable {
    let url: URL

    func makeCoordinator() -> Coordinator { Coordinator(url: url) }

    func makeUIViewController(context: Context) -> QLPreviewController {
        let c = QLPreviewController()
        c.dataSource = context.coordinator
        return c
    }

    func updateUIViewController(_ controller: QLPreviewController, context: Context) {
        if context.coordinator.url != url {
            context.coordinator.url = url
            controller.reloadData()
        }
    }

    final class Coordinator: NSObject, QLPreviewControllerDataSource {
        var url: URL
        init(url: URL) { self.url = url }

        func numberOfPreviewItems(in controller: QLPreviewController) -> Int { 1 }

        func previewController(_ controller: QLPreviewController, previewItemAt index: Int) -> QLPreviewItem {
            url as NSURL
        }
    }
}

/// Yerel bir dosyayı (çevrimdışı kopya, eski sürüm) doğrudan gösterir.
struct LocalPreviewScreen: View {
    let url: URL
    let title: String
    @Environment(\.dismiss) private var dismiss

    var body: some View {
        NavigationStack {
            QuickLookView(url: url)
                .navigationTitle(title)
                .navigationBarTitleDisplayMode(.inline)
                .toolbar {
                    ToolbarItem(placement: .topBarLeading) {
                        Button { dismiss() } label: { Image(systemName: "xmark") }.accessibilityLabel("Kapat")
                    }
                    ToolbarItem(placement: .topBarTrailing) {
                        ShareLink(item: url) { Image(systemName: "square.and.arrow.up") }
                    }
                }
        }
    }
}
