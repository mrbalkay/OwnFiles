import SwiftUI

// MARK: - Ortak düğüm etkileşimleri

/// Dosya satırına dokunma, bağlam menüsü (önizlemeli) ve kaydırma işlemleri.
private struct FileRowInteractions: ViewModifier {
    let node: Node
    let siblings: [Node]
    var trashMode = false
    @EnvironmentObject private var actions: NodeActionCenter

    func body(content: Content) -> some View {
        content
            .onTapGesture { if !trashMode { actions.open(node, siblings: siblings) } }
            .contextMenu {
                NodeMenu(node: node, siblings: siblings, trashMode: trashMode)
            } preview: {
                NodeContextPreview(node: node)
            }
            .swipeActions(edge: .trailing, allowsFullSwipe: false) { trailingSwipe }
            .swipeActions(edge: .leading) { leadingSwipe }
    }

    @ViewBuilder
    private var trailingSwipe: some View {
        if trashMode {
            Button(role: .destructive) { actions.purging = node } label: { Label("Sil", systemImage: "trash.slash") }
            Button { actions.restore(node) } label: { Label("Geri yükle", systemImage: "arrow.uturn.backward") }.tint(.blue)
        } else {
            if node.canEdit {
                Button(role: .destructive) { actions.trash(node) } label: { Label("Çöpe at", systemImage: "trash") }
            }
            Button { actions.sheet = .details(node) } label: { Label("Ayrıntılar", systemImage: "info.circle") }.tint(.gray)
        }
    }

    @ViewBuilder
    private var leadingSwipe: some View {
        if !trashMode {
            Button { actions.toggleStar(node) } label: {
                Label(node.isStarred ? "Yıldızı kaldır" : "Yıldız ekle", systemImage: node.isStarred ? "star.slash" : "star")
            }
            .tint(.yellow)
            if node.canEdit {
                Button { actions.sheet = .link(node) } label: { Label("Paylaş", systemImage: "link") }.tint(.accentColor)
            }
        }
    }
}

/// Klasör kutucuğuna dokunma ve bağlam menüsü.
private struct FolderTileInteractions: ViewModifier {
    let node: Node
    let siblings: [Node]
    @EnvironmentObject private var actions: NodeActionCenter

    func body(content: Content) -> some View {
        content
            .onTapGesture { actions.open(node, siblings: siblings) }
            .contextMenu { NodeMenu(node: node, siblings: siblings) }
            .accessibilityAddTraits(.isButton)
            .accessibilityAction { actions.open(node, siblings: siblings) }
    }
}

extension View {
    fileprivate func fileInteractions(_ node: Node, siblings: [Node], trashMode: Bool = false) -> some View {
        modifier(FileRowInteractions(node: node, siblings: siblings, trashMode: trashMode))
    }

    fileprivate func folderInteractions(_ node: Node, siblings: [Node]) -> some View {
        modifier(FolderTileInteractions(node: node, siblings: siblings))
    }
}

// MARK: - Klasörler önce gezgin

/// Klasör içeriği iki bölümde: "Klasörler" (kutucuk ızgarası) ve "Dosyalar" (liste ya da ızgara).
struct NodeBrowser<Header: View>: View {
    let nodes: [Node]
    var grid = false
    var order: Binding<SortOrder>?
    @ViewBuilder var header: () -> Header

    var body: some View {
        let sections = NodeSections(nodes)
        if grid {
            gridBody(sections)
        } else {
            listBody(sections)
        }
    }

    private func listBody(_ s: NodeSections) -> some View {
        List {
            header()
                .listRowSeparator(.hidden)
                .listRowInsets(EdgeInsets(top: 0, leading: 16, bottom: 0, trailing: 16))
            if !s.folders.isEmpty {
                Section {
                    folderGrid(s.folders)
                        .listRowInsets(EdgeInsets(top: 4, leading: 16, bottom: 12, trailing: 16))
                        .listRowSeparator(.hidden)
                } header: {
                    SectionTitle(text: "Klasörler", count: s.folders.count).textCase(nil)
                }
            }
            if !s.files.isEmpty {
                Section {
                    ForEach(s.files) { n in
                        NodeRow(node: n, siblings: s.files)
                            .fileInteractions(n, siblings: s.files)
                            .listRowInsets(EdgeInsets(top: 6, leading: 16, bottom: 6, trailing: 8))
                    }
                } header: {
                    filesHeader(count: s.files.count)
                }
            }
            Color.clear.frame(height: 60).listRowSeparator(.hidden)
        }
        .listStyle(.plain)
    }

    private func gridBody(_ s: NodeSections) -> some View {
        ScrollView {
            VStack(alignment: .leading, spacing: 12) {
                header()
                if !s.folders.isEmpty {
                    SectionTitle(text: "Klasörler", count: s.folders.count)
                    folderGrid(s.folders)
                        .padding(.bottom, 8)
                }
                if !s.files.isEmpty {
                    filesHeader(count: s.files.count)
                    LazyVGrid(columns: FolderGrid.fileColumns, alignment: .leading, spacing: 16) {
                        ForEach(s.files) { n in
                            NodeGridCell(node: n, siblings: s.files)
                                .fileInteractions(n, siblings: s.files)
                        }
                    }
                }
            }
            .padding(.horizontal, 16)
            .padding(.top, 4)
            .padding(.bottom, 80)
        }
    }

    private func folderGrid(_ folders: [Node]) -> some View {
        LazyVGrid(columns: FolderGrid.columns, alignment: .leading, spacing: 10) {
            ForEach(folders) { f in
                FolderTile(node: f, siblings: folders)
                    .folderInteractions(f, siblings: folders)
            }
        }
    }

    private func filesHeader(count: Int) -> some View {
        HStack {
            SectionTitle(text: "Dosyalar", count: count)
            Spacer()
            if let order { SortMenu(order: order) }
        }
        .textCase(nil)
    }
}

extension NodeBrowser where Header == EmptyView {
    init(nodes: [Node], grid: Bool = false, order: Binding<SortOrder>? = nil) {
        self.init(nodes: nodes, grid: grid, order: order, header: { EmptyView() })
    }
}

/// "Tarih ↓" biçiminde sıralama menüsü (Dosyalar başlığında).
struct SortMenu: View {
    @Binding var order: SortOrder

    var body: some View {
        Menu {
            SortButtons(order: $order)
        } label: {
            HStack(spacing: 3) {
                Text(order.key.title)
                Image(systemName: order.ascending ? "arrow.up" : "arrow.down").font(.caption.weight(.semibold))
            }
            .font(.subheadline)
            .foregroundStyle(Color.accentColor)
        }
        .accessibilityLabel("Sırala: \(order.key.title), \(order.ascending ? "artan" : "azalan")")
    }
}

struct SortButtons: View {
    @Binding var order: SortOrder

    var body: some View {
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
}

/// Düz düğüm listesi (arama sonuçları, çöp, bağlantıyla açılanlar): liste ya da ızgara.
struct NodeListView<Header: View>: View {
    let nodes: [Node]
    var grid = false
    var trashMode = false
    @ViewBuilder var header: () -> Header

    var body: some View {
        if grid {
            ScrollView {
                header().padding(.horizontal)
                LazyVGrid(columns: FolderGrid.fileColumns, alignment: .leading, spacing: 16) {
                    ForEach(nodes) { n in
                        NodeGridCell(node: n, siblings: nodes, trashMode: trashMode)
                            .fileInteractions(n, siblings: nodes, trashMode: trashMode)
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
                        .fileInteractions(n, siblings: nodes, trashMode: trashMode)
                        .listRowInsets(EdgeInsets(top: 6, leading: 16, bottom: 6, trailing: 8))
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
            Section {
                Picker("Görünüm", selection: $grid) {
                    Label("Liste", systemImage: "list.bullet").tag(false)
                    Label("Izgara", systemImage: "square.grid.2x2").tag(true)
                }
            }
            Section("Sırala") {
                SortButtons(order: $order)
            }
        } label: {
            Image(systemName: "ellipsis.circle")
        }
        .accessibilityLabel("Görünüm ve sıralama")
    }
}

/// Görünüm tercihleri (AppStorage) — tüm klasör ekranlarında ortak.
private struct ViewPrefs {
    static let gridKey = "view.grid"
    static let sortKeyKey = "view.sortKey"
    static let sortAscKey = "view.sortAsc"
}

/// Klasör içeriği (M3): önce klasörler, sonra dosyalar; ekmek kırıntısı, sıralama, liste/ızgara,
/// aşağı çekip yenileme, ekleme menüsü.
struct FolderView: View {
    let folderId: String?
    let title: String

    @EnvironmentObject private var session: Session
    @EnvironmentObject private var router: TabRouter
    @AppStorage(ViewPrefs.gridKey) private var grid = false
    @AppStorage(ViewPrefs.sortKeyKey) private var sortKey = SortKey.name.rawValue
    @AppStorage(ViewPrefs.sortAscKey) private var sortAsc = true
    @State private var nodes: [Node] = []
    @State private var folder: FolderInfo?
    @State private var folderNode: Node?
    @State private var loaded = false
    @State private var error: String?
    @State private var addSource: AddSource?

    private var order: SortOrder { SortOrder(key: SortKey.stored(sortKey), ascending: sortAsc) }
    private var orderBinding: Binding<SortOrder> {
        Binding(get: { order }, set: { sortKey = $0.key.rawValue; sortAsc = $0.ascending })
    }
    /// Kök (kendi dosyalarım) ya da düzenleme yetkili klasör.
    private var canAdd: Bool { folderId == nil || (folderNode?.canEdit ?? false) }

    var body: some View {
        content
            .navigationTitle(folder?.name ?? title)
            .navigationBarTitleDisplayMode(.large)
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
            SkeletonList()
        } else if nodes.isEmpty {
            VStack(spacing: 0) {
                breadcrumb.padding(.horizontal)
                ContentUnavailableView {
                    Label("Bu klasör boş", systemImage: "folder")
                } description: {
                    Text(canAdd ? "Dosya yüklemek ya da klasör oluşturmak için + düğmesine dokunun." : "Burada henüz bir şey yok.")
                } actions: {
                    if canAdd {
                        Button { addSource = .files } label: { Label("Dosya yükle", systemImage: "square.and.arrow.up") }
                            .buttonStyle(.borderedProminent)
                        Button { addSource = .newFolder } label: { Label("Yeni klasör", systemImage: "folder.badge.plus") }
                            .buttonStyle(.bordered)
                    }
                }
            }
        } else {
            NodeBrowser(nodes: nodes, grid: grid, order: orderBinding) { breadcrumb }
        }
    }

    @ViewBuilder
    private var breadcrumb: some View {
        if let path = folder?.path, path.count > 1 {
            ScrollView(.horizontal, showsIndicators: false) {
                HStack(spacing: 4) {
                    Button("Dosyalarım") { router.jump(to: nil) }
                    ForEach(Array(path.enumerated()), id: \.element.id) { i, item in
                        Image(systemName: "chevron.right").font(.caption2).foregroundStyle(.tertiary)
                        if i == path.count - 1 {
                            Text(item.name).foregroundStyle(.secondary)
                        } else {
                            Button(item.name) { router.jump(to: item) }
                        }
                    }
                }
                .font(.footnote)
                .lineLimit(1)
                .buttonStyle(.borderless)
                .padding(.vertical, 4)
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
    @AppStorage(ViewPrefs.gridKey) private var grid = false
    @AppStorage(ViewPrefs.sortKeyKey) private var sortKey = SortKey.name.rawValue
    @AppStorage(ViewPrefs.sortAscKey) private var sortAsc = true
    @State private var nodes: [Node] = []
    @State private var loaded = false
    @State private var error: String?
    @State private var unsupported = false
    @State private var confirmEmpty = false

    private var order: SortOrder { SortOrder(key: SortKey.stored(sortKey), ascending: sortAsc) }
    private var orderBinding: Binding<SortOrder> {
        Binding(get: { order }, set: { sortKey = $0.key.rawValue; sortAsc = $0.ascending })
    }
    private var sortable: Bool { source == .starred || source == .sharedWithMe }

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
            SkeletonList(folders: sortable)
        } else if unsupported {
            ContentUnavailableView("Henüz desteklenmiyor", systemImage: source.symbol,
                                   description: Text("Sunucunuz bu özelliği desteklemiyor; OwnFiles sunucusunu güncelleyin."))
        } else if nodes.isEmpty {
            ContentUnavailableView(source.emptyTitle, systemImage: source.symbol, description: Text(source.emptyText))
        } else {
            if sortable {
                NodeBrowser(nodes: nodes, grid: grid, order: orderBinding)
            } else {
                NodeListView(nodes: nodes, grid: source == .trash ? false : grid, trashMode: source == .trash)
            }
        }
    }

    private func resort() {
        if sortable { nodes = NodeSorter.sorted(nodes, by: order) }
    }

    private func load() async {
        guard let client = session.client else { return }
        do {
            let list = try await client.nodes(source.path)
            nodes = sortable ? NodeSorter.sorted(list, by: order) : list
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
                SkeletonList()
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
                } label: { chip(filter.modified?.title ?? "Tarih", active: filter.modified != nil) }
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
