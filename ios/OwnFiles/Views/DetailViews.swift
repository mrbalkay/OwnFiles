import SwiftUI

/// Hedef klasör seçici (taşı / kopyala). Kendi dosyalarımın ağacında ve "Benimle paylaşılanlar" altındaki,
/// düzenleme yetkim olan paylaşılan klasörlerde gezinir. Paylaşılan bir ağaçtaki öğe taşınırken seçici o ağacın
/// içinde (öğenin bulunduğu klasörde) açılır: düzenleyen yalnız paylaşılan ağaç içinde taşıyabilir (W1).
struct FolderPicker: View {
    let title: String
    let actionTitle: String
    /// Taşınan klasörün kendisi listede gösterilmez (kendi içine taşınamaz; asıl denetim sunucuda).
    let excluding: String?
    /// Taşınan öğe; başkasına aitse seçici paylaşılan ağacın içinde başlar.
    var source: Node? = nil
    let onPick: (String?) -> Void
    @EnvironmentObject private var session: Session
    @Environment(\.dismiss) private var dismiss
    @State private var path: [PickerRoute] = []
    @State private var located = false

    var body: some View {
        NavigationStack(path: $path) {
            FolderPickerLevel(folderId: nil, name: "Dosyalarım", actionTitle: actionTitle, excluding: excluding, choose: pick)
                .navigationDestination(for: PickerRoute.self) { r in
                    switch r {
                    case let .folder(id, name):
                        FolderPickerLevel(folderId: id, name: name, actionTitle: actionTitle, excluding: excluding, choose: pick)
                    case .sharedWithMe:
                        SharedFolderPickerList(excluding: excluding)
                    }
                }
                .toolbar {
                    ToolbarItem(placement: .cancellationAction) { Button("Vazgeç") { dismiss() } }
                }
        }
        .task { await locate() }
    }

    private func pick(_ id: String?) {
        onPick(id)
        dismiss()
    }

    /// Başkasına ait öğe: GET nodes/{id} `path` (sunucuda paylaşılan köke kırpılır) ile ağacın içinde aç.
    private func locate() async {
        guard !located, let source, !source.isOwner, let client = session.client else { return }
        located = true
        guard let env = try? await client.node(source.id) else { return }
        let stack = FolderPickerStart.stack(for: source, path: env.path ?? [])
        guard !stack.isEmpty, path.isEmpty else { return }
        path = [PickerRoute.sharedWithMe] + stack.map { PickerRoute.folder(id: $0.id, name: $0.name) }
    }
}

enum PickerRoute: Hashable {
    case folder(id: String, name: String)
    case sharedWithMe
}

/// "Benimle paylaşılanlar": düzenleme yetkim olan paylaşılan klasörler (hedef seçmek için içine girilir).
private struct SharedFolderPickerList: View {
    let excluding: String?
    @EnvironmentObject private var session: Session
    @State private var folders: [Node] = []
    @State private var loaded = false
    @State private var error: String?

    var body: some View {
        Group {
            if let error {
                ErrorStateView(message: error) { Task { await load() } }
            } else if !loaded {
                ProgressView().frame(maxWidth: .infinity, maxHeight: .infinity)
            } else {
                List {
                    if folders.isEmpty {
                        Text("Düzenleyebileceğiniz paylaşılan klasör yok").foregroundStyle(.secondary)
                    }
                    ForEach(folders) { f in
                        NavigationLink(value: PickerRoute.folder(id: f.id, name: f.name)) {
                            Label(f.name, systemImage: "folder.fill.badge.person.crop")
                        }
                    }
                }
            }
        }
        .navigationTitle("Benimle paylaşılanlar")
        .navigationBarTitleDisplayMode(.inline)
        .task { if !loaded { await load() } }
    }

    private func load() async {
        guard let client = session.client else { return }
        do {
            let list = try await client.nodes("shared-with-me")
            folders = NodeSorter.sorted(list.filter { $0.isFolder && $0.canEdit && !$0.isTrashed && $0.id != excluding }, by: .default)
            error = nil
        } catch is CancellationError {
            return
        } catch let e as APIError where e.isMissingEndpoint {
            folders = [] // eski sunucu: paylaşım yok
            error = nil
        } catch {
            self.error = error.localizedDescription
        }
        loaded = true
    }
}

private struct FolderPickerLevel: View {
    let folderId: String?
    let name: String
    let actionTitle: String
    let excluding: String?
    let choose: (String?) -> Void
    @EnvironmentObject private var session: Session
    @State private var folders: [Node] = []
    @State private var loaded = false
    @State private var error: String?
    @State private var newFolder = false
    @State private var newName = ""

    var body: some View {
        Group {
            if let error {
                ErrorStateView(message: error) { Task { await load() } }
            } else if !loaded {
                ProgressView().frame(maxWidth: .infinity, maxHeight: .infinity)
            } else {
                List {
                    if folderId == nil {
                        Section {
                            NavigationLink(value: PickerRoute.sharedWithMe) {
                                Label("Benimle paylaşılanlar", systemImage: "person.2")
                            }
                        }
                    }
                    Section {
                        if folders.isEmpty {
                            Text("Alt klasör yok").foregroundStyle(.secondary)
                        }
                        ForEach(folders) { f in
                            NavigationLink(value: PickerRoute.folder(id: f.id, name: f.name)) {
                                Label(f.name, systemImage: "folder.fill")
                            }
                        }
                    }
                }
            }
        }
        .navigationTitle(name)
        .navigationBarTitleDisplayMode(.inline)
        .toolbar {
            ToolbarItem(placement: .topBarTrailing) {
                Button { newFolder = true } label: { Image(systemName: "folder.badge.plus") }.accessibilityLabel("Yeni klasör")
            }
            ToolbarItem(placement: .bottomBar) {
                Button(actionTitle) { choose(folderId) }.bold()
            }
        }
        .alert("Yeni klasör", isPresented: $newFolder) {
            TextField("Klasör adı", text: $newName)
            Button("İptal", role: .cancel) { newName = "" }
            Button("Oluştur") { Task { await create() } }
        }
        .task { if !loaded { await load() } }
    }

    private func load() async {
        guard let client = session.client else { return }
        do {
            let l = try await client.list(parent: folderId, order: .default)
            folders = l.nodes.filter { $0.isFolder && $0.canEdit && $0.id != excluding }
            error = nil
        } catch is CancellationError {
            return
        } catch {
            self.error = error.localizedDescription
        }
        loaded = true
    }

    private func create() async {
        let n = newName.trimmingCharacters(in: .whitespacesAndNewlines)
        newName = ""
        guard !n.isEmpty, let client = session.client else { return }
        if let p = NameRules.problem(n) { error = p; return }
        do {
            try await client.createFolder(parent: folderId, name: n)
            notifyChanged()
            await load()
        } catch {
            self.error = error.localizedDescription
        }
    }
}

/// Ayrıntılar ve etkinlik (M7, W2).
struct DetailsView: View {
    let node: Node
    @EnvironmentObject private var session: Session
    @Environment(\.dismiss) private var dismiss
    @State private var current: Node?
    @State private var path: [PathItem] = []
    @State private var versionCount: Int?
    @State private var activity: [ActivityItem] = []
    @State private var descriptionText = ""
    @State private var editingDescription = false
    @State private var error: String?

    private var n: Node { current ?? node }

    /// Dosyanın kendi tarihi (çekildiği/oluşturulduğu an) ve kaynağı.
    private var dateItem: some View {
        LabeledContent {
            Text(DateText.long(iso: n.dateISO)).multilineTextAlignment(.trailing).textSelection(.enabled)
        } label: {
            Text("Tarih")
            if n.isFile, let src = n.dateSource {
                Text(src.title)
            }
        }
    }

    var body: some View {
        NavigationStack {
            List {
                Section {
                    HStack(spacing: 14) {
                        NodeIcon(node: n, size: 48)
                        Text(n.name).font(.headline).textSelection(.enabled)
                    }
                }
                Section("Ayrıntılar") {
                    item("Tür", n.isFile ? (n.mime.map { "\(n.fileKind.title) (\($0))" } ?? n.fileKind.title) : n.fileKind.title)
                    if n.isFile { item("Boyut", "\(ByteFormat.string(n.size)) (\(n.size) bayt)") }
                    item("Konum", path.isEmpty ? "Dosyalarım" : (["Dosyalarım"] + path.dropLast().map(\.name)).joined(separator: " › "))
                    item("Sahip", n.isOwner ? "Ben" : (n.owner?.name ?? "–"))
                    item("Erişiminiz", n.access.title)
                    dateItem
                    item(n.isFile ? "Yüklenme" : "Oluşturulma", DateText.long(iso: n.createdAt))
                    item("Değiştirilme", DateText.long(iso: n.updatedAt))
                    if let versionCount { item("Sürüm sayısı", "\(versionCount)") }
                    item("Paylaşım", n.shared == true ? "Kişilerle paylaşıldı" : (n.isOwner ? "Paylaşılmadı" : "Sizinle paylaşıldı"))
                    if let c = n.commentCount { item("Yorumlar", "\(c)") }
                }
                Section("Açıklama") {
                    if editingDescription {
                        TextField("Açıklama ekleyin", text: $descriptionText, axis: .vertical)
                            .lineLimit(3...8)
                        Button("Kaydet") { Task { await saveDescription() } }
                    } else {
                        Text((n.description?.isEmpty == false) ? n.description! : "Açıklama yok")
                            .foregroundStyle(n.description?.isEmpty == false ? Color.primary : Color.secondary)
                        if n.canEdit {
                            Button("Düzenle") {
                                descriptionText = n.description ?? ""
                                editingDescription = true
                            }
                        }
                    }
                }
                if !activity.isEmpty {
                    Section("Etkinlik") {
                        ForEach(Array(activity.enumerated()), id: \.offset) { _, a in
                            VStack(alignment: .leading, spacing: 2) {
                                Text("\(a.user?.name ?? "Sistem") · \(Self.actionTitle(a.action, detail: a.detail))")
                                if let d = Self.detailText(a) { Text(d).font(.caption).foregroundStyle(.secondary) }
                                Text(DateText.long(iso: a.at)).font(.caption2).foregroundStyle(.secondary)
                            }
                        }
                    }
                }
            }
            .navigationTitle("Ayrıntılar")
            .navigationBarTitleDisplayMode(.inline)
            .toolbar { ToolbarItem(placement: .confirmationAction) { Button("Bitti") { dismiss() } } }
            .task { await load() }
            .errorAlert($error)
        }
    }

    private func item(_ label: String, _ value: String) -> some View {
        LabeledContent(label) {
            Text(value).multilineTextAlignment(.trailing).textSelection(.enabled)
        }
    }

    /// Etkinlik eylemleri (sözleşme §4.2). Bilinmeyen eylem olduğu gibi gösterilir.
    static func actionTitle(_ action: String, detail: String? = nil) -> String {
        switch action {
        case "create": return "oluşturdu"
        case "upload": return detail == "restore" ? "eski bir sürümü geri yükledi" : "yeni sürüm yükledi"
        case "edit": return "düzenledi"
        case "rename": return "yeniden adlandırdı"
        case "move": return "taşıdı"
        case "copy": return "kopyaladı"
        case "trash": return "çöpe attı"
        case "restore": return "geri yükledi"
        case "shortcut": return "kısayol oluşturdu"
        case "share": return "bağlantıyla paylaştı"
        case "member_add": return "kişiyle paylaştı"
        case "member_update": return "erişimi değiştirdi"
        case "member_remove": return "paylaşımı kaldırdı"
        case "comment": return "yorum yaptı"
        default: return action
        }
    }

    /// Ayrıntı satırı; "upload/restore" ve "share/link" gibi yalnız eylemi niteleyenler ayrıca gösterilmez.
    static func detailText(_ a: ActivityItem) -> String? {
        guard let d = a.detail, !d.isEmpty else { return nil }
        if (a.action == "upload" && d == "restore") || (a.action == "share" && d == "link") { return nil }
        if a.action == "edit" {
            let names = d.split(separator: ",").map { f -> String in
                switch f.trimmingCharacters(in: .whitespaces) {
                case "color": return "renk"
                case "description": return "açıklama"
                case "content": return "içerik"
                default: return String(f)
                }
            }
            return names.joined(separator: ", ")
        }
        return d
    }

    private func load() async {
        guard let client = session.client else { return }
        if let r = try? await client.node(node.id) {
            current = r.node
            path = r.path ?? []
        }
        if node.isFile, let v: VersionsResponse = try? await client.send("GET", "nodes/\(node.id)/versions") {
            versionCount = v.versions.count
        }
        if let a: ActivityResponse = try? await client.send("GET", "nodes/\(node.id)/activity", query: ["limit": "50"]) {
            activity = a.activity.filter { $0.action != "open" } // "open" yalnız Ana sayfa önerileri içindir
        }
    }

    private func saveDescription() async {
        guard let client = session.client else { return }
        let text = String(descriptionText.prefix(1000))
        do {
            current = try await client.patch(node.id, NodePatch(description: text))
            editingDescription = false
            notifyChanged()
        } catch {
            self.error = error.localizedDescription
        }
    }
}

/// Sürümler (M7): liste, eski sürümü aç, geri yükle.
struct VersionsView: View {
    let node: Node
    @EnvironmentObject private var session: Session
    @Environment(\.dismiss) private var dismiss
    @State private var versions: [NodeVersion] = []
    @State private var loaded = false
    @State private var error: String?
    @State private var busy: String?
    @State private var opened: OpenedFile?

    struct OpenedFile: Identifiable {
        let id = UUID()
        let url: URL
        let title: String
    }

    var body: some View {
        NavigationStack {
            List {
                if loaded && versions.isEmpty { Text("Sürüm yok").foregroundStyle(.secondary) }
                ForEach(versions) { v in
                    HStack {
                        VStack(alignment: .leading, spacing: 2) {
                            Text(DateText.long(iso: v.createdAt))
                            Text("\(ByteFormat.string(v.size)) · \(v.sourceTitle)").font(.caption).foregroundStyle(.secondary)
                        }
                        Spacer()
                        if v.isCurrent {
                            Text("Güncel").font(.caption.bold()).foregroundStyle(.green)
                        }
                    }
                    .contentShape(Rectangle())
                    .onTapGesture { Task { await open(v) } }
                    .contextMenu {
                        Button { Task { await open(v) } } label: { Label("Aç", systemImage: "eye") }
                        if !v.isCurrent && node.canEdit {
                            Button { Task { await restore(v) } } label: { Label("Bu sürümü geri yükle", systemImage: "arrow.uturn.backward") }
                        }
                    }
                    .swipeActions {
                        if !v.isCurrent && node.canEdit {
                            Button { Task { await restore(v) } } label: { Label("Geri yükle", systemImage: "arrow.uturn.backward") }.tint(.blue)
                        }
                    }
                }
            }
            .navigationTitle("Sürümler")
            .navigationBarTitleDisplayMode(.inline)
            .toolbar { ToolbarItem(placement: .confirmationAction) { Button("Bitti") { dismiss() } } }
            .task { await load() }
            .refreshable { await load() }
            .overlay { if let busy { BusyOverlay(text: busy) } }
            .errorAlert($error)
            .fullScreenCover(item: $opened) { f in LocalPreviewScreen(url: f.url, title: f.title) }
        }
    }

    private func load() async {
        guard let client = session.client else { return }
        do {
            let r: VersionsResponse = try await client.send("GET", "nodes/\(node.id)/versions")
            versions = r.versions
        } catch is CancellationError {
            return
        } catch {
            self.error = error.localizedDescription
        }
        loaded = true
    }

    private func open(_ v: NodeVersion) async {
        guard let client = session.client else { return }
        busy = "İndiriliyor…"
        defer { busy = nil }
        do {
            let url = try await FileCache.local(for: node, versionId: v.isCurrent ? nil : v.id, client: client)
            opened = OpenedFile(url: url, title: DateText.long(iso: v.createdAt))
        } catch {
            self.error = error.localizedDescription
        }
    }

    private func restore(_ v: NodeVersion) async {
        guard let client = session.client else { return }
        do {
            let _: NodeEnvelope = try await client.send("POST", "nodes/\(node.id)/versions/\(v.id)/restore", body: EmptyBody())
            notifyChanged()
            await load()
        } catch {
            self.error = error.localizedDescription
        }
    }
}

/// Yorumlar (M7, W3): okuma, yazma (yorumcu ve üstü), silme (yorum sahibi ya da dosya sahibi).
struct CommentsView: View {
    let node: Node
    @EnvironmentObject private var session: Session
    @Environment(\.dismiss) private var dismiss
    @State private var comments: [Comment] = []
    @State private var text = ""
    @State private var loaded = false
    @State private var unsupported = false
    @State private var sending = false
    @State private var error: String?

    var body: some View {
        NavigationStack {
            VStack(spacing: 0) {
                List {
                    if unsupported {
                        Text("Sunucunuz yorumları henüz desteklemiyor; OwnFiles sunucusunu güncelleyin.").foregroundStyle(.secondary)
                    } else if loaded && comments.isEmpty {
                        Text("Henüz yorum yok.").foregroundStyle(.secondary)
                    }
                    ForEach(comments) { c in
                        VStack(alignment: .leading, spacing: 4) {
                            HStack {
                                Text(c.user.name).bold()
                                Spacer()
                                Text(DateText.short(iso: c.createdAt)).font(.caption).foregroundStyle(.secondary)
                            }
                            Text(c.body).textSelection(.enabled)
                        }
                        .swipeActions {
                            if canDelete(c) {
                                Button(role: .destructive) { Task { await delete(c) } } label: { Label("Sil", systemImage: "trash") }
                            }
                        }
                    }
                }
                if node.canComment && !unsupported {
                    Divider()
                    HStack(alignment: .bottom, spacing: 8) {
                        TextField("Yorum ekleyin", text: $text, axis: .vertical)
                            .lineLimit(1...5)
                            .textFieldStyle(.roundedBorder)
                        Button {
                            Task { await send() }
                        } label: {
                            if sending { ProgressView() } else { Image(systemName: "paperplane.fill") }
                        }
                        .disabled(sending || text.trimmingCharacters(in: .whitespacesAndNewlines).isEmpty)
                        .accessibilityLabel("Gönder")
                    }
                    .padding()
                }
            }
            .navigationTitle("Yorumlar")
            .navigationBarTitleDisplayMode(.inline)
            .toolbar { ToolbarItem(placement: .confirmationAction) { Button("Bitti") { dismiss() } } }
            .task { await load() }
            .refreshable { await load() }
            .errorAlert($error)
        }
    }

    private func canDelete(_ c: Comment) -> Bool {
        c.user.id == session.user?.id || node.isOwner
    }

    private func load() async {
        guard let client = session.client else { return }
        do {
            let r: CommentsResponse = try await client.send("GET", "nodes/\(node.id)/comments")
            comments = r.comments
        } catch let e as APIError where e.isMissingEndpoint {
            unsupported = true
        } catch is CancellationError {
            return
        } catch {
            self.error = error.localizedDescription
        }
        loaded = true
    }

    private func send() async {
        guard let client = session.client else { return }
        let body = String(text.trimmingCharacters(in: .whitespacesAndNewlines).prefix(CommentBody.maxLength))
        guard !body.isEmpty else { return }
        sending = true
        defer { sending = false }
        do {
            let r: CommentEnvelope = try await client.send("POST", "nodes/\(node.id)/comments", body: CommentBody(body: body))
            comments.append(r.comment)
            text = ""
            notifyChanged()
        } catch {
            self.error = error.localizedDescription
        }
    }

    private func delete(_ c: Comment) async {
        guard let client = session.client else { return }
        do {
            let _: OkResponse = try await client.send("DELETE", "comments/\(c.id)")
            comments.removeAll { $0.id == c.id }
            notifyChanged()
        } catch {
            self.error = error.localizedDescription
        }
    }
}
