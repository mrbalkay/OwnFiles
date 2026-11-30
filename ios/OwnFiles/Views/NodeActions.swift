import SwiftUI

/// Önizleme isteği: aynı listedeki dosyalar arasında önceki/sonraki.
struct PreviewRequest: Identifiable {
    let id = UUID()
    let nodes: [Node]
    let index: Int
}

/// Düğüm işlemlerinin açtığı sayfalar.
enum NodeSheet: Identifiable {
    case activity(URL)
    case link(Node)
    case members(Node)
    case move(Node)
    case copy(Node)
    case details(Node)
    case versions(Node)
    case comments(Node)

    var id: String {
        switch self {
        case let .activity(u): return "activity-\(u.path)"
        case let .link(n): return "link-\(n.id)"
        case let .members(n): return "members-\(n.id)"
        case let .move(n): return "move-\(n.id)"
        case let .copy(n): return "copy-\(n.id)"
        case let .details(n): return "details-\(n.id)"
        case let .versions(n): return "versions-\(n.id)"
        case let .comments(n): return "comments-\(n.id)"
        }
    }
}

/// Düğüm işlemleri (M5, M7): açma, paylaşma, yeniden adlandırma, taşıma, kopyalama, yıldız, çöp, çevrimdışı.
@MainActor
final class NodeActionCenter: ObservableObject {
    @Published var sheet: NodeSheet?
    @Published var preview: PreviewRequest?
    @Published var renaming: Node?
    @Published var renameText = ""
    @Published var purging: Node?
    @Published var error: String?
    @Published var busy: String?
    weak var router: TabRouter?

    private var client: APIClient? { Session.shared.client }

    /// Dokunma: klasör → içine gir, kısayol → hedefini aç, dosya → önizle.
    func open(_ node: Node, siblings: [Node]) {
        if node.isFolder {
            router?.open(folderId: node.id, name: node.name)
        } else if node.isShortcut {
            Task { await self.openShortcut(node) }
        } else if node.isFile {
            let files = siblings.filter(\.isFile)
            let list = files.contains(where: { $0.id == node.id }) ? files : [node]
            preview = PreviewRequest(nodes: list, index: list.firstIndex(where: { $0.id == node.id }) ?? 0)
        }
    }

    private func openShortcut(_ node: Node) async {
        guard let target = node.shortcutTargetId, let client else {
            error = "Kısayolun hedefi bulunamadı."
            return
        }
        do {
            let t = try await client.node(target).node
            if t.isTrashed { error = "Kısayolun hedefi bulunamadı."; return }
            if t.isFolder {
                router?.open(folderId: t.id, name: t.name)
            } else {
                preview = PreviewRequest(nodes: [t], index: 0)
            }
        } catch let e as APIError where e.status == 404 {
            error = "Kısayolun hedefi bulunamadı."
        } catch {
            self.error = error.localizedDescription
        }
    }

    // MARK: İşlemler

    func send(_ node: Node) {
        guard let client else { return }
        busy = "Hazırlanıyor…"
        Task {
            defer { self.busy = nil }
            do {
                let url = try await FileCache.local(for: node, client: client)
                self.sheet = .activity(url)
            } catch {
                self.error = error.localizedDescription
            }
        }
    }

    /// Kardeş uygulamada bir günü açar; yüklü değilse uyarı.
    func openSibling(_ app: SiblingApp, day: String) {
        if let msg = LinkRouter.open(app, url: app.dayURL(day)) { error = msg }
    }

    func toggleStar(_ node: Node) {
        run { client in
            try await client.patch(node.id, NodePatch(isStarred: !node.isStarred))
        }
    }

    func toggleOffline(_ node: Node) {
        let store = OfflineStore.shared
        if store.contains(node.id) {
            store.remove(node.id)
        } else {
            Task {
                await store.makeAvailable(node)
                if let e = store.lastError { self.error = e; store.lastError = nil }
            }
        }
    }

    func beginRename(_ node: Node) {
        renameText = node.name
        renaming = node
    }

    /// Düğüm uyarının `presenting:` değerinden gelir: SwiftUI düğme eyleminden önce `renaming`'i
    /// nil yapabilir, o yüzden eylem durumdan okumaz.
    func commitRename(_ node: Node) {
        renaming = nil
        let name = renameText.trimmingCharacters(in: .whitespacesAndNewlines)
        guard name != node.name, !name.isEmpty else { return }
        if let p = NameRules.problem(name) { error = p; return }
        run { client in
            try await client.patch(node.id, NodePatch(name: name, ifVersion: node.version))
        }
    }

    func move(_ node: Node, to parent: String?) {
        run { client in
            let r = try await client.bulk("move", ids: [node.id], parent: parent)
            if let f = r.failed.first { throw APIError.server(status: 409, code: f.code, message: "", received: nil) }
        }
    }

    func copy(_ node: Node, to parent: String?) {
        run { client in
            let r = try await client.bulk("copy", ids: [node.id], parent: parent)
            if let f = r.failed.first { throw APIError.server(status: 409, code: f.code, message: "", received: nil) }
        }
    }

    func duplicate(_ node: Node) {
        run { client in _ = try await client.duplicate(node) }
    }

    func trash(_ node: Node) {
        run { client in
            let r = try await client.bulk("trash", ids: [node.id])
            if let f = r.failed.first { throw APIError.server(status: 409, code: f.code, message: "", received: nil) }
            await MainActor.run { OfflineStore.shared.remove(node.id) }
        }
    }

    func restore(_ node: Node) {
        run { client in
            let r = try await client.bulk("restore", ids: [node.id])
            if let f = r.failed.first { throw APIError.server(status: 409, code: f.code, message: "", received: nil) }
        }
    }

    func commitPurge(_ node: Node) {
        purging = nil
        run { client in
            let r = try await client.bulk("purge", ids: [node.id])
            if let f = r.failed.first { throw APIError.server(status: 409, code: f.code, message: "", received: nil) }
        }
    }

    /// Sunucu işlemi; başarılıysa görünen listeler yenilenir, hata uyarı olarak gösterilir.
    private func run(_ op: @escaping (APIClient) async throws -> Void) {
        guard let client else { return }
        Task {
            do {
                try await op(client)
                notifyChanged()
            } catch {
                self.error = error.localizedDescription
                notifyChanged()
            }
        }
    }
}

/// Düğüm menüsü (bağlam menüsü ve "…" düğmesi). Seçenekler erişim düzeyine göre.
struct NodeMenu: View {
    let node: Node
    var siblings: [Node] = []
    var trashMode = false
    @EnvironmentObject private var actions: NodeActionCenter
    @EnvironmentObject private var offline: OfflineStore

    var body: some View {
        if trashMode {
            Button { actions.restore(node) } label: { Label("Geri yükle", systemImage: "arrow.uturn.backward") }
            Button(role: .destructive) { actions.purging = node } label: { Label("Kalıcı olarak sil", systemImage: "trash.slash") }
        } else {
            Section {
                if node.isFile {
                    Button { actions.send(node) } label: { Label("Gönder…", systemImage: "square.and.arrow.up") }
                }
                // Bağlantıyı sahip ya da düzenleyen oluşturur; yıldız herkes için kişiseldir (sözleşme §4).
                if node.canEdit {
                    Button { actions.sheet = .link(node) } label: { Label("Bağlantıyı paylaş", systemImage: "link") }
                }
                Button { actions.sheet = .members(node) } label: { Label("Kişilerle paylaş", systemImage: "person.badge.plus") }
                Button { actions.toggleStar(node) } label: {
                    Label(node.isStarred ? "Yıldızı kaldır" : "Yıldız ekle", systemImage: node.isStarred ? "star.slash" : "star")
                }
                if node.isFile {
                    Button { actions.toggleOffline(node) } label: {
                        Label(offline.contains(node.id) ? "Çevrimdışı kopyayı kaldır" : "Çevrimdışı kullanılabilir yap",
                              systemImage: offline.contains(node.id) ? "arrow.down.circle.fill" : "arrow.down.circle")
                    }
                }
            }
            Section {
                if node.canEdit {
                    Button { actions.beginRename(node) } label: { Label("Yeniden adlandır", systemImage: "pencil") }
                    Button { actions.sheet = .move(node) } label: { Label("Taşı", systemImage: "folder") }
                    Button { actions.duplicate(node) } label: { Label("Kopyasını oluştur", systemImage: "plus.square.on.square") }
                }
                Button { actions.sheet = .copy(node) } label: { Label("Şuraya kopyala…", systemImage: "doc.on.doc") }
            }
            // Uygulamalar arası (docs/INTEGRATION.md): dosyanın değiştirildiği gün OwnCalendar'da ve OwnMemories'te.
            if node.isFile, let day = LinkRouter.day(of: node) {
                Section {
                    Button { actions.openSibling(.owncalendar, day: day) } label: { Label("Takvimde aç", systemImage: "calendar") }
                    Button { actions.openSibling(.ownmemories, day: day) } label: { Label("O günün fotoğrafları", systemImage: "photo.on.rectangle.angled") }
                }
            }
            Section {
                Button { actions.sheet = .details(node) } label: { Label("Ayrıntılar", systemImage: "info.circle") }
                if node.isFile {
                    Button { actions.sheet = .versions(node) } label: { Label("Sürümler", systemImage: "clock.arrow.circlepath") }
                    Button { actions.sheet = .comments(node) } label: { Label("Yorumlar", systemImage: "text.bubble") }
                }
            }
            if node.canEdit {
                Section {
                    Button(role: .destructive) { actions.trash(node) } label: { Label("Çöpe at", systemImage: "trash") }
                }
            }
        }
    }
}

/// Sayfa içerikleri (liste ekranlarından ve önizleyiciden ortak).
struct NodeSheetContent: View {
    let sheet: NodeSheet
    let actions: NodeActionCenter

    var body: some View {
        Group {
            switch sheet {
            case let .activity(url):
                ActivityView(items: [url]).presentationDetents([.medium, .large]).ignoresSafeArea()
            case let .link(n):
                LinkShareView(node: n)
            case let .members(n):
                MembersView(node: n)
            case let .move(n):
                FolderPicker(title: "Taşı", actionTitle: "Buraya taşı", excluding: n.id, source: n) { dest in actions.move(n, to: dest) }
            case let .copy(n):
                FolderPicker(title: "Kopyala", actionTitle: "Buraya kopyala", excluding: nil) { dest in actions.copy(n, to: dest) }
            case let .details(n):
                DetailsView(node: n)
            case let .versions(n):
                VersionsView(node: n)
            case let .comments(n):
                CommentsView(node: n)
            }
        }
        .appEnvironment()
        .environmentObject(actions)
    }
}

struct NodeActionHost: ViewModifier {
    @ObservedObject var center: NodeActionCenter
    let router: TabRouter

    func body(content: Content) -> some View {
        content
            .onAppear { center.router = router }
            .sheet(item: $center.sheet) { s in NodeSheetContent(sheet: s, actions: center) }
            .fullScreenCover(item: $center.preview) { p in
                PreviewScreen(request: p).appEnvironment().environmentObject(center)
            }
            .alert("Yeniden adlandır", isPresented: Binding(get: { center.renaming != nil }, set: { if !$0 { center.renaming = nil } }),
                   presenting: center.renaming) { node in
                TextField("Ad", text: $center.renameText)
                    .textInputAutocapitalization(.never)
                    .autocorrectionDisabled()
                Button("İptal", role: .cancel) { center.renaming = nil }
                Button("Kaydet") { center.commitRename(node) }
            }
            .confirmationDialog("Kalıcı olarak silinsin mi?", isPresented: Binding(get: { center.purging != nil }, set: { if !$0 { center.purging = nil } }),
                                titleVisibility: .visible, presenting: center.purging) { node in
                Button("Kalıcı olarak sil", role: .destructive) { center.commitPurge(node) }
                Button("Vazgeç", role: .cancel) { center.purging = nil }
            } message: { node in
                Text("\(node.name) ve tüm sürümleri silinir. Bu işlem geri alınamaz.")
            }
            .errorAlert($center.error)
            .overlay {
                if let busy = center.busy { BusyOverlay(text: busy) }
            }
    }
}

extension View {
    func nodeActionHost(_ center: NodeActionCenter, router: TabRouter) -> some View {
        modifier(NodeActionHost(center: center, router: router))
    }
}
