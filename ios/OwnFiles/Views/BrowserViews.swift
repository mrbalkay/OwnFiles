import SwiftUI

/// Düğüm listesi: liste ya da ızgara (M3), bağlam menüsü, kaydırma işlemleri.
struct NodeListView<Header: View>: View {
    let nodes: [Node]
    var grid = false
    var trashMode = false
    @ViewBuilder var header: () -> Header
    @EnvironmentObject private var actions: NodeActionCenter

    var body: some View {
        if grid {
            ScrollView {
                header().padding(.horizontal)
                LazyVGrid(columns: [GridItem(.adaptive(minimum: 150), spacing: 12)], spacing: 16) {
                    ForEach(nodes) { n in
                        NodeGridCell(node: n, siblings: nodes, trashMode: trashMode)
                            .onTapGesture { if !trashMode { actions.open(n, siblings: nodes) } }
                            .contextMenu { NodeMenu(node: n, siblings: nodes, trashMode: trashMode) }
                    }
                }
                .padding(.horizontal)
                .padding(.bottom, 80)
            }
        } else {
            List {
                header().listRowSeparator(.hidden)
                ForEach(nodes) { n in
                    NodeRow(node: n, trashMode: trashMode, siblings: nodes)
                        .onTapGesture { if !trashMode { actions.open(n, siblings: nodes) } }
                        .contextMenu { NodeMenu(node: n, siblings: nodes, trashMode: trashMode) }
                        .swipeActions(edge: .trailing, allowsFullSwipe: false) {
                            if trashMode {
                                Button(role: .destructive) { actions.purging = n } label: { Label("Sil", systemImage: "trash.slash") }
                                Button { actions.restore(n) } label: { Label("Geri yükle", systemImage: "arrow.uturn.backward") }.tint(.blue)
                            } else if n.canEdit {
                                Button(role: .destructive) { actions.trash(n) } label: { Label("Çöpe at", systemImage: "trash") }
                            }
                        }
                        .swipeActions(edge: .leading) {
                            if !trashMode {
                                Button { actions.toggleStar(n) } label: {
                                    Label(n.isStarred ? "Yıldızı kaldır" : "Yıldız ekle", systemImage: n.isStarred ? "star.slash" : "star")
                                }
                                .tint(.yellow)
                            }
                        }
                }
                Color.clear.frame(height: 60).listRowSeparator(.hidden)
            }
            .listStyle(.plain)
        }
    }
}

extension NodeListView where Header == EmptyView {
    init(nodes: [Node], grid: Bool = false, trashMode: Bool = false) {
        self.init(nodes: nodes, grid: grid, trashMode: trashMode, header: { EmptyView() })
    }
}

/// Görünüm ayarları (tüm ekranlarda ortak): liste/ızgara ve sıralama.
struct ViewOptionsMenu: View {
    @Binding var grid: Bool
    @Binding var order: SortOrder

    var body: some View {
        Menu {
            Section("Sırala") {
                ForEach(SortKey.allCases) { k in
                    Button {
                        order = order.toggled(k)
                    } label: {
                        if order.key == k {
                            Label(k.title, systemImage: order.ascending ? "chevron.up" : "chevron.down")
                        } else {
                            Text(k.title)
                        }
                    }
                }
            }
            Section {
                Button { grid.toggle() } label: {
                    Label(grid ? "Liste görünümü" : "Izgara görünümü", systemImage: grid ? "list.bullet" : "square.grid.2x2")
                }
            }
        } label: {
            Image(systemName: "arrow.up.arrow.down.circle")
        }
        .accessibilityLabel("Görünüm ve sıralama")
    }
}

/// Klasör içeriği (M3): ekmek kırıntısı, sıralama, liste/ızgara, aşağı çekip yenileme, ekleme menüsü.
struct FolderView: View {
    let folderId: String?
    let title: String

    @EnvironmentObject private var session: Session
    @EnvironmentObject private var router: TabRouter
    @AppStorage("view.grid") private var grid = false
    @AppStorage("view.sortKey") private var sortKey = SortKey.name.rawValue
    @AppStorage("view.sortAsc") private var sortAsc = true
    @State private var nodes: [Node] = []
    @State private var folder: FolderInfo?
    @State private var folderNode: Node?
    @State private var loaded = false
    @State private var error: String?
    @State private var addSource: AddSource?

    private var order: SortOrder { SortOrder(key: SortKey(rawValue: sortKey) ?? .name, ascending: sortAsc) }
    private var orderBinding: Binding<SortOrder> {
        Binding(get: { order }, set: { sortKey = $0.key.rawValue; sortAsc = $0.ascending })
    }
    /// Kök (kendi dosyalarım) ya da düzenleme yetkili klasör.
    private var canAdd: Bool { folderId == nil || (folderNode?.canEdit ?? false) }

    var body: some View {
        content
            .navigationTitle(folder?.name ?? title)
            .navigationBarTitleDisplayMode(folderId == nil ? .large : .inline)
            .toolbar {
                ToolbarItemGroup(placement: .topBarTrailing) {
                    ViewOptionsMenu(grid: $grid, order: orderBinding)
                    if canAdd {
                        AddMenu(selection: $addSource)
                    }
                }
            }
            .uploadSources($addSource, parentId: folderId)
            .refreshable { await load() }
            .task { if !loaded { await load() } }
            .onChange(of: sortKey) { _, _ in nodes = NodeSorter.sorted(nodes, by: order) }
            .onChange(of: sortAsc) { _, _ in nodes = NodeSorter.sorted(nodes, by: order) }
            .onReceive(NotificationCenter.default.publisher(for: .ownFilesDidChange)) { _ in Task { await load() } }
    }

    @ViewBuilder
    private var content: some View {
        if let error, nodes.isEmpty {
            ErrorStateView(message: error) { Task { await load() } }
        } else if !loaded {
            ProgressView().frame(maxWidth: .infinity, maxHeight: .infinity)
        } else if nodes.isEmpty {
            VStack(spacing: 0) {
                breadcrumb.padding(.horizontal)
                ContentUnavailableView {
                    Label("Bu klasör boş", systemImage: "folder")
                } description: {
                    Text(canAdd ? "Dosya yüklemek ya da klasör oluşturmak için + düğmesine dokunun." : "Burada henüz bir şey yok.")
                }
            }
        } else {
            NodeListView(nodes: nodes, grid: grid) { breadcrumb }
        }
    }

    @ViewBuilder
    private var breadcrumb: some View {
        if let path = folder?.path, path.count > 1 {
            ScrollView(.horizontal, showsIndicators: false) {
                HStack(spacing: 4) {
                    Button("Dosyalarım") { router.jump(to: nil) }
                    ForEach(Array(path.enumerated()), id: \.element.id) { i, item in
                        Image(systemName: "chevron.right").font(.caption2).foregroundStyle(.secondary)
                        if i == path.count - 1 {
                            Text(item.name).foregroundStyle(.secondary)
                        } else {
                            Button(item.name) { router.jump(to: item) }
                        }
                    }
                }
                .font(.footnote)
                .lineLimit(1)
            }
        }
    }

    private func load() async {
        guard let client = session.client else { return }
        do {
            if let folderId {
                async let list = client.list(parent: folderId, order: order)
                async let info = client.node(folderId)
                let (l, n) = try await (list, info)
                folder = l.folder
                folderNode = n.node
                nodes = NodeSorter.sorted(l.nodes, by: order)
            } else {
                let l = try await client.list(parent: nil, order: order)
                folder = nil
                nodes = NodeSorter.sorted(l.nodes, by: order)
            }
            error = nil
        } catch is CancellationError {
            return
        } catch {
            self.error = error.localizedDescription
        }
        loaded = true
    }
}

/// Düz listeler: Yıldızlı, Benimle paylaşılanlar, Son, Çöp.
struct NodeCollectionView: View {
    enum Source {
        case starred, sharedWithMe, recent, trash

        var path: String {
            switch self {
            case .starred: return "starred"
            case .sharedWithMe: return "shared-with-me"
            case .recent: return "recent"
            case .trash: return "trash"
            }
        }

        var emptyTitle: String {
            switch self {
            case .starred: return "Yıldızlı öğe yok"
            case .sharedWithMe: return "Sizinle paylaşılan öğe yok"
            case .recent: return "Son dosya yok"
            case .trash: return "Çöp kutusu boş"
            }
        }

        var emptyText: String {
            switch self {
            case .starred: return "Kolayca bulmak istediğiniz dosya ve klasörlere yıldız ekleyin."
            case .sharedWithMe: return "Başkaları sizinle dosya ya da klasör paylaştığında burada görünür."
            case .recent: return "Yüklediğiniz ve değiştirdiğiniz dosyalar burada görünür."
            case .trash: return "Çöpteki öğeler 30 gün sonra kalıcı olarak silinir."
            }
        }

        var symbol: String {
            switch self {
            case .starred: return "star"
            case .sharedWithMe: return "person.2"
            case .recent: return "clock"
            case .trash: return "trash"
            }
        }
    }

    let source: Source
    @EnvironmentObject private var session: Session
    @EnvironmentObject private var actions: NodeActionCenter
    @AppStorage("view.grid") private var grid = false
    @AppStorage("view.sortKey") private var sortKey = SortKey.name.rawValue
    @AppStorage("view.sortAsc") private var sortAsc = true
    @State private var nodes: [Node] = []
    @State private var loaded = false
    @State private var error: String?
    @State private var unsupported = false
    @State private var confirmEmpty = false

    private var order: SortOrder { SortOrder(key: SortKey(rawValue: sortKey) ?? .name, ascending: sortAsc) }
    private var orderBinding: Binding<SortOrder> {
        Binding(get: { order }, set: { sortKey = $0.key.rawValue; sortAsc = $0.ascending })
    }

    var body: some View {
        content
            .toolbar {
                ToolbarItemGroup(placement: .topBarTrailing) {
                    if source != .trash { ViewOptionsMenu(grid: $grid, order: orderBinding) }
                    if source == .trash && !nodes.isEmpty {
                        Button("Boşalt", role: .destructive) { confirmEmpty = true }
                    }
                }
            }
            .confirmationDialog("Çöp kutusu boşaltılsın mı?", isPresented: $confirmEmpty, titleVisibility: .visible) {
                Button("Çöpü boşalt", role: .destructive) { Task { await emptyTrash() } }
            } message: {
                Text("Çöpteki tüm öğeler kalıcı olarak silinir. Bu işlem geri alınamaz.")
            }
            .refreshable { await load() }
            .task { if !loaded { await load() } }
            .onChange(of: sortKey) { _, _ in resort() }
            .onChange(of: sortAsc) { _, _ in resort() }
            .onReceive(NotificationCenter.default.publisher(for: .ownFilesDidChange)) { _ in Task { await load() } }
    }

    @ViewBuilder
    private var content: some View {
        if let error, nodes.isEmpty {
            ErrorStateView(message: error) { Task { await load() } }
        } else if !loaded {
            ProgressView().frame(maxWidth: .infinity, maxHeight: .infinity)
        } else if unsupported {
            ContentUnavailableView("Henüz desteklenmiyor", systemImage: source.symbol,
                                   description: Text("Sunucunuz bu özelliği desteklemiyor; OwnFiles sunucusunu güncelleyin."))
        } else if nodes.isEmpty {
            ContentUnavailableView(source.emptyTitle, systemImage: source.symbol, description: Text(source.emptyText))
        } else {
            NodeListView(nodes: nodes, grid: source == .trash ? false : grid, trashMode: source == .trash)
        }
    }

    private func resort() {
        if source == .starred || source == .sharedWithMe { nodes = NodeSorter.sorted(nodes, by: order) }
    }

    private func load() async {
        guard let client = session.client else { return }
        do {
            let list = try await client.nodes(source.path)
            nodes = (source == .starred || source == .sharedWithMe) ? NodeSorter.sorted(list, by: order) : list
            error = nil
            unsupported = false
        } catch let e as APIError where source == .sharedWithMe && e.isMissingEndpoint {
            unsupported = true
            nodes = []
        } catch is CancellationError {
            return
        } catch {
            self.error = error.localizedDescription
        }
        loaded = true
    }

    private func emptyTrash() async {
        guard let client = session.client else { return }
        do {
            let _: PurgedResponse = try await client.send("POST", "trash/empty", body: EmptyBody())
            notifyChanged()
        } catch {
            actions.error = error.localizedDescription
        }
    }
}

/// Ana sayfa (Önerilen): son dosyalar ve sık kullanılan klasörler (GET home; eski sunucuda GET recent).
struct HomeView: View {
    @EnvironmentObject private var session: Session
    @EnvironmentObject private var actions: NodeActionCenter
    @EnvironmentObject private var router: TabRouter
    @State private var recent: [Node] = []
    @State private var folders: [Node] = []
    @State private var loaded = false
    @State private var error: String?

    var body: some View {
        Group {
            if let error, recent.isEmpty, folders.isEmpty {
                ErrorStateView(message: error) { Task { await load() } }
            } else if !loaded {
                ProgressView().frame(maxWidth: .infinity, maxHeight: .infinity)
            } else if recent.isEmpty && folders.isEmpty {
                ContentUnavailableView("Hoş geldiniz", systemImage: "house",
                                       description: Text("Dosyalar sekmesinden yükleme yaptığınızda son dosyalarınız burada görünür."))
            } else {
                List {
                    if !folders.isEmpty {
                        Section("Önerilen klasörler") {
                            ScrollView(.horizontal, showsIndicators: false) {
                                HStack(spacing: 10) {
                                    ForEach(folders) { f in
                                        Button { actions.open(f, siblings: folders) } label: {
                                            HStack(spacing: 8) {
                                                Image(systemName: "folder.fill").foregroundStyle(Color(hex: f.color) ?? .secondary)
                                                Text(f.name).lineLimit(1)
                                            }
                                            .padding(.horizontal, 12)
                                            .padding(.vertical, 10)
                                            .background(Color(.secondarySystemBackground), in: RoundedRectangle(cornerRadius: 10))
                                        }
                                        .buttonStyle(.plain)
                                        .contextMenu { NodeMenu(node: f, siblings: folders) }
                                    }
                                }
                                .padding(.vertical, 4)
                            }
                            .listRowInsets(EdgeInsets(top: 4, leading: 16, bottom: 4, trailing: 16))
                        }
                    }
                    if !recent.isEmpty {
                        Section("Son dosyalar") {
                            ForEach(recent) { n in
                                NodeRow(node: n, siblings: recent)
                                    .onTapGesture { actions.open(n, siblings: recent) }
                                    .contextMenu { NodeMenu(node: n, siblings: recent) }
                            }
                        }
                    }
                    Color.clear.frame(height: 60).listRowSeparator(.hidden).listRowBackground(Color.clear)
                }
                .listStyle(.insetGrouped)
            }
        }
        .refreshable { await load() }
        .task { if !loaded { await load() } }
        .onReceive(NotificationCenter.default.publisher(for: .ownFilesDidChange)) { _ in Task { await load() } }
    }

    private func load() async {
        guard let client = session.client else { return }
        do {
            do {
                let h: HomeResponse = try await client.send("GET", "home")
                recent = h.recent
                folders = h.folders
            } catch let e as APIError where e.isMissingEndpoint {
                let r = try await client.nodes("recent")
                recent = Array(r.prefix(30))
                folders = []
            }
            error = nil
        } catch is CancellationError {
            return
        } catch {
            self.error = error.localizedDescription
        }
        loaded = true
    }
}

/// Arama sonuçları (spec §4 GET search): ad içinde, tür/tarih/sahip/yıldız filtreleri.
struct SearchResultsView: View {
    let query: String
    /// Arama bir klasörün içinden başlatıldıysa o klasör ("Konum" filtresi; kapatılabilir).
    var folder: FolderRoute? = nil
    @EnvironmentObject private var session: Session
    @State private var filter = SearchFilter()
    @State private var onlyInFolder = true
    @State private var nodes: [Node] = []
    @State private var searching = false
    @State private var error: String?

    var body: some View {
        VStack(spacing: 0) {
            filterBar
            Divider()
            Group {
                if let error {
                    ErrorStateView(message: error) { Task { await search() } }
                } else if searching && nodes.isEmpty {
                    ProgressView().frame(maxWidth: .infinity, maxHeight: .infinity)
                } else if nodes.isEmpty {
                    ContentUnavailableView.search(text: query)
                } else {
                    NodeListView(nodes: nodes)
                }
            }
        }
        .task(id: taskKey) {
            try? await Task.sleep(nanoseconds: 300_000_000) // yazarken her harfte istek atma
            if Task.isCancelled { return }
            await search()
        }
    }

    private var taskKey: String {
        "\(query)|\(filter.type?.rawValue ?? "")|\(filter.modified?.rawValue ?? "")|\(filter.owner?.rawValue ?? "")|\(filter.starredOnly)|\(onlyInFolder)"
    }

    private var filterBar: some View {
        ScrollView(.horizontal, showsIndicators: false) {
            HStack(spacing: 8) {
                if let folder {
                    Menu {
                        Button("Her yerde") { onlyInFolder = false }
                        Button(folder.name) { onlyInFolder = true }
                    } label: { chip(onlyInFolder ? folder.name : "Konum", active: onlyInFolder) }
                }
                Menu {
                    Button("Tümü") { filter.type = nil }
                    ForEach(SearchFilter.TypeFilter.allCases) { t in Button(t.title) { filter.type = t } }
                } label: { chip(filter.type?.title ?? "Tür", active: filter.type != nil) }
                Menu {
                    Button("Herhangi bir zaman") { filter.modified = nil }
                    ForEach(SearchFilter.Modified.allCases) { m in Button(m.title) { filter.modified = m } }
                } label: { chip(filter.modified?.title ?? "Değiştirilme", active: filter.modified != nil) }
                Menu {
                    Button("Herkes") { filter.owner = nil }
                    ForEach(SearchFilter.Owner.allCases) { o in Button(o.title) { filter.owner = o } }
                } label: { chip(filter.owner?.title ?? "Sahip", active: filter.owner != nil) }
                Button { filter.starredOnly.toggle() } label: { chip("Yıldızlı", active: filter.starredOnly) }
            }
            .padding(.horizontal)
            .padding(.vertical, 8)
        }
    }

    private func chip(_ text: String, active: Bool) -> some View {
        HStack(spacing: 4) {
            Text(text)
            Image(systemName: "chevron.down").font(.caption2)
        }
        .font(.subheadline)
        .padding(.horizontal, 12)
        .padding(.vertical, 6)
        .background(active ? Color.accentColor.opacity(0.18) : Color(.secondarySystemBackground), in: Capsule())
        .foregroundStyle(active ? Color.accentColor : Color.primary)
    }

    private func search() async {
        guard let client = session.client else { return }
        var f = filter
        f.text = query
        f.inFolder = (onlyInFolder ? folder?.id : nil)
        guard !f.isEmpty else { nodes = []; return }
        searching = true
        defer { searching = false }
        do {
            var q = f.query
            q["limit"] = "200"
            nodes = try await client.nodes("search", query: q)
            error = nil
        } catch is CancellationError {
        } catch {
            self.error = error.localizedDescription
        }
    }
}
