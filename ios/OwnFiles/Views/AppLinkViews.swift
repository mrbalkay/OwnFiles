import SwiftUI

/// Gelen bağlantının içeriği (ownfiles://folder|file|day|search): kendi gezinme yığını ve düğüm işlemleriyle sayfa.
struct LinkedContentView: View {
    let content: LinkedContent
    @EnvironmentObject private var session: Session
    @Environment(\.dismiss) private var dismiss
    @StateObject private var router = TabRouter()
    @StateObject private var actions = NodeActionCenter()

    var body: some View {
        NavigationStack(path: $router.path) {
            root
                .toolbar {
                    ToolbarItem(placement: .cancellationAction) { Button("Kapat") { dismiss() } }
                }
                .navigationDestination(for: FolderRoute.self) { r in
                    FolderView(folderId: r.id, title: r.name)
                }
        }
        .environmentObject(router)
        .environmentObject(actions)
        .nodeActionHost(actions, router: router)
    }

    @ViewBuilder private var root: some View {
        switch content {
        case let .folder(id):
            LinkedFolderView(folderId: id)
        case let .file(id):
            LinkedNodesView(title: "Dosya", load: { client in [try await client.node(id).node] }, openFirst: true)
        case let .day(d):
            LinkedNodesView(title: Self.dayTitle(d), load: { client in try await client.nodes("search", query: ["day": d, "limit": "200"]) }, openFirst: false,
                            emptyText: "Bu gün oluşturulan ya da değiştirilen dosya yok.")
        case let .search(q):
            SearchResultsView(query: q).navigationTitle("“\(q)”")
        }
    }

    static func dayTitle(_ day: String) -> String {
        let f = DateFormatter()
        f.locale = Locale(identifier: "en_US_POSIX")
        f.timeZone = TimeZone(identifier: "UTC")
        f.dateFormat = "yyyy-MM-dd"
        guard let d = f.date(from: day) else { return day }
        let out = DateFormatter()
        out.locale = Locale(identifier: "tr_TR")
        out.timeZone = TimeZone(identifier: "UTC")
        out.dateStyle = .long
        return "\(out.string(from: d)) dosyaları"
    }
}

/// Klasör bağlantısı: adı sunucudan alınır.
private struct LinkedFolderView: View {
    let folderId: String
    @EnvironmentObject private var session: Session
    @State private var title = "Klasör"

    var body: some View {
        FolderView(folderId: folderId, title: title)
            .task {
                if let n = try? await session.client?.node(folderId).node { title = n.name }
            }
    }
}

/// Bağlantıdan gelen düğüm listesi (tek dosya ya da bir günün dosyaları).
@MainActor
private struct LinkedNodesView: View {
    let title: String
    let load: (APIClient) async throws -> [Node]
    var openFirst = false
    var emptyText = "Öğe bulunamadı ya da erişiminiz yok."
    @EnvironmentObject private var session: Session
    @EnvironmentObject private var actions: NodeActionCenter
    @State private var nodes: [Node] = []
    @State private var loaded = false
    @State private var error: String?

    var body: some View {
        Group {
            if let error {
                ErrorStateView(message: error) { Task { await reload() } }
            } else if !loaded {
                ProgressView().frame(maxWidth: .infinity, maxHeight: .infinity)
            } else if nodes.isEmpty {
                ContentUnavailableView(emptyText, systemImage: "doc")
            } else {
                NodeListView(nodes: nodes)
            }
        }
        .navigationTitle(title)
        .task { await reload() }
    }

    private func reload() async {
        guard let client = session.client else { return }
        do {
            nodes = try await load(client)
            error = nil
            loaded = true
            if openFirst, let n = nodes.first { actions.open(n, siblings: nodes) }
        } catch is CancellationError {
        } catch {
            self.error = error.localizedDescription
            loaded = true
        }
    }
}

/// Hesap sayfasındaki "Uygulamalar": kardeş uygulamaları şemasıyla açar.
@MainActor
struct SiblingAppsSection: View {
    @State private var error: String?

    var body: some View {
        Section {
            ForEach(SiblingApp.allCases) { app in
                if app == .ownfiles {
                    Label {
                        LabeledContent(app.name, value: "Buradasınız")
                    } icon: {
                        Image(systemName: app.systemImage)
                    }
                } else {
                    Button {
                        error = LinkRouter.open(app)
                    } label: {
                        Label(app.name, systemImage: app.systemImage)
                    }
                    .foregroundStyle(Color.primary)
                }
            }
        } header: {
            Text("Uygulamalar")
        }
        .errorAlert($error)
    }
}
