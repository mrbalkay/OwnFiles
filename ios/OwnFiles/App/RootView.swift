import SwiftUI

struct RootView: View {
    @EnvironmentObject private var session: Session
    @EnvironmentObject private var links: LinkRouter

    var body: some View {
        Group {
            if session.isLoggedIn {
                MainTabView()
            } else {
                LoginView()
            }
        }
        .task { if session.isLoggedIn { await session.refreshUser() } }
        .sheet(item: $links.presented) { c in LinkedContentView(content: c).appEnvironment() }
        .errorAlert($links.message)
    }
}

/// Sekmeler: Dosyalar (açılışta seçili — önce klasörler), Ana sayfa (önerilenler), Yıldızlı, Paylaşılanlar.
/// Arama her sekmenin kökünde.
enum MainTab: Hashable {
    case files, home, starred, shared
}

struct MainTabView: View {
    @EnvironmentObject private var uploads: UploadManager
    @State private var showUploads = false
    @State private var tab: MainTab = .files

    var body: some View {
        TabView(selection: $tab) {
            TabRoot(title: "Klasörler") { FolderView(folderId: nil, title: "Klasörler") }
                .tabItem { Label("Klasörler", systemImage: "folder.fill") }
                .tag(MainTab.files)
            TabRoot(title: "Dosyalar") { HomeView() }
                .tabItem { Label("Dosyalar", systemImage: "doc.on.doc") }
                .tag(MainTab.home)
            TabRoot(title: "Yıldızlı") { NodeCollectionView(source: .starred) }
                .tabItem { Label("Yıldızlı", systemImage: "star") }
                .tag(MainTab.starred)
            TabRoot(title: "Paylaşılanlar") { NodeCollectionView(source: .sharedWithMe) }
                .tabItem { Label("Paylaşılanlar", systemImage: "person.2") }
                .tag(MainTab.shared)
        }
        .overlay(alignment: .bottom) {
            // Sekme çubuğunun hemen üstünde yükleme durumu.
            if uploads.isRunning || !uploads.activeJobs.isEmpty {
                UploadBanner { showUploads = true }
                    .padding(.horizontal, 12)
                    .padding(.bottom, 58)
            }
        }
        .sheet(isPresented: $showUploads) { UploadsView().appEnvironment() }
    }
}

/// Bir sekmedeki gezinme yığını (ekmek kırıntısıyla geri dönüş için).
@MainActor
final class TabRouter: ObservableObject {
    @Published var path: [FolderRoute] = []

    func open(folderId: String, name: String) {
        path.append(FolderRoute(id: folderId, name: name))
    }

    /// Ekmek kırıntısı: yığında varsa oraya dön, yoksa (ör. aramadan gelindi) yığını o klasörle değiştir.
    func jump(to item: PathItem?) {
        guard let item else { path = []; return }
        if let i = path.firstIndex(where: { $0.id == item.id }) {
            path = Array(path.prefix(i + 1))
        } else {
            path = [FolderRoute(id: item.id, name: item.name)]
        }
    }
}

struct FolderRoute: Hashable {
    let id: String
    let name: String
}

/// Sekme kökü: gezinme yığını, arama, hesap düğmesi ve düğüm işlemleri.
struct TabRoot<Content: View>: View {
    let title: String
    @ViewBuilder var content: () -> Content
    @StateObject private var router = TabRouter()
    @StateObject private var actions = NodeActionCenter()
    @State private var showAccount = false

    var body: some View {
        NavigationStack(path: $router.path) {
            content()
                .searchHost(folder: nil)
                .navigationTitle(title)
                .toolbar {
                    ToolbarItem(placement: .topBarLeading) {
                        Button { showAccount = true } label: { Image(systemName: "person.crop.circle") }
                            .accessibilityLabel("Hesap")
                    }
                }
                .navigationDestination(for: FolderRoute.self) { r in
                    FolderView(folderId: r.id, title: r.name)
                        .searchHost(folder: r)
                }
        }
        .environmentObject(router)
        .environmentObject(actions)
        .nodeActionHost(actions, router: router)
        .sheet(isPresented: $showAccount) { AccountView().appEnvironment() }
    }
}

/// Her ekranda arama (M2): arama alanı doluyken içeriğin üstünde sonuçlar gösterilir.
/// Bir klasörün içindeyken sonuçlar varsayılan olarak o klasörle sınırlanır ("in" filtresi).
private struct SearchHost: ViewModifier {
    let folder: FolderRoute?
    @State private var query = ""

    func body(content: Content) -> some View {
        // Sonuçlar içeriğin üstünde gösterilir; içerik (yüklenmiş liste, kaydırma yeri) korunur.
        content
            .overlay {
                if !query.trimmingCharacters(in: .whitespacesAndNewlines).isEmpty {
                    SearchResultsView(query: query, folder: folder)
                        .background(Color(.systemBackground))
                }
            }
            .searchable(text: $query, placement: .navigationBarDrawer(displayMode: .automatic), prompt: prompt)
    }

    private var prompt: String {
        if let folder { return "\(folder.name) içinde ara" }
        return "OwnFiles'da ara"
    }
}

extension View {
    func searchHost(folder: FolderRoute?) -> some View {
        modifier(SearchHost(folder: folder))
    }
}
