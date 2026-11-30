import SwiftUI

/// "OwnFiles'a kaydet" sayfası: dosyalar, hedef klasör, Kaydet.
struct ShareRootView: View {
    @ObservedObject var model: ShareModel
    let close: () -> Void
    let cancel: () -> Void
    @State private var path: [ShareFolderRoute] = []

    var body: some View {
        NavigationStack(path: $path) {
            content
                .navigationTitle("OwnFiles'a kaydet")
                .navigationBarTitleDisplayMode(.inline)
                .toolbar {
                    ToolbarItem(placement: .cancellationAction) {
                        if !isFinished { Button("Vazgeç", action: cancel) }
                    }
                    ToolbarItem(placement: .confirmationAction) {
                        if isFinished {
                            Button("Bitti", action: close).bold()
                        } else if model.phase == .ready || isFailed {
                            Button(isFailed ? "Yeniden dene" : "Kaydet") { model.save(onFinish: close) }
                                .bold()
                                .disabled(model.files.isEmpty)
                        }
                    }
                }
                .navigationDestination(for: ShareFolderRoute.self) { r in
                    if r.isSharedWithMe {
                        ShareSharedList(model: model)
                    } else {
                        ShareFolderList(model: model, folderId: r.id, name: r.name) { path = [] }
                    }
                }
        }
    }

    private var isFinished: Bool {
        switch model.phase {
        case .done, .handedOff, .notLoggedIn: return true
        default: return false
        }
    }

    private var isFailed: Bool {
        if case .failed = model.phase { return !model.files.isEmpty }
        return false
    }

    @ViewBuilder
    private var content: some View {
        switch model.phase {
        case .loading:
            ProgressView("Hazırlanıyor…").frame(maxWidth: .infinity, maxHeight: .infinity)
        case .notLoggedIn:
            ContentUnavailableView {
                Label("Giriş yapılmamış", systemImage: "person.crop.circle.badge.exclamationmark")
            } description: {
                Text("Önce OwnFiles uygulamasını açıp sunucunuza giriş yapın; sonra yeniden paylaşın.")
            }
        case let .done(message):
            ContentUnavailableView {
                Label("Kaydedildi", systemImage: "checkmark.circle.fill")
            } description: {
                Text(message)
            }
        case let .handedOff(message):
            ContentUnavailableView {
                Label("Sonra yüklenecek", systemImage: "clock.arrow.circlepath")
            } description: {
                Text(message)
            }
        case .ready, .uploading, .failed:
            form
        }
    }

    private var form: some View {
        Form {
            if case let .failed(message) = model.phase {
                Section {
                    Label(message, systemImage: "exclamationmark.triangle").foregroundStyle(.red)
                }
            }
            Section {
                ForEach(model.files) { f in
                    HStack(spacing: 12) {
                        Image(systemName: FileKind.of(name: f.name, mime: nil).symbol)
                            .foregroundStyle(.secondary)
                            .frame(width: 28)
                        Text(f.name).lineLimit(1).truncationMode(.middle)
                        Spacer()
                        Text(ByteFormat.string(f.size)).font(.caption).foregroundStyle(.secondary)
                    }
                }
            } header: {
                Text(model.files.count == 1 ? "Dosya" : "\(model.files.count) dosya")
            } footer: {
                if model.skipped > 0 {
                    Text("\(model.skipped) öğe dosya olarak alınamadığı için atlandı.")
                }
            }
            Section("Klasör") {
                if model.phase == .uploading {
                    Label(model.folderName, systemImage: "folder.fill")
                } else {
                    NavigationLink(value: ShareFolderRoute(id: nil, name: "Dosyalarım")) {
                        LabeledContent {
                            Text(model.folderName)
                        } label: {
                            Label("Kaydedilecek yer", systemImage: "folder.fill")
                        }
                    }
                }
            }
            if model.phase == .uploading {
                Section {
                    VStack(alignment: .leading, spacing: 8) {
                        ProgressView(value: model.progress)
                        Text("\(model.currentIndex + 1) / \(model.files.count) yükleniyor · \(ByteFormat.string(model.sentBytes)) / \(ByteFormat.string(model.totalBytes))")
                            .font(.caption).foregroundStyle(.secondary)
                    }
                } footer: {
                    Text("Yükleme bitene kadar bu sayfayı açık tutun. Bağlantı kesilirse dosyalar OwnFiles uygulaması açıldığında yüklenir.")
                }
            }
        }
    }
}

struct ShareFolderRoute: Hashable {
    let id: String?
    let name: String
    /// "Benimle paylaşılanlar" listesi (klasör değil, giriş noktası).
    var isSharedWithMe = false

    static let sharedWithMe = ShareFolderRoute(id: nil, name: "Benimle paylaşılanlar", isSharedWithMe: true)
}

/// Hedef klasör seçimi: kendi dosyalarımın klasör ağacı; kökte "Benimle paylaşılanlar" girişi.
struct ShareFolderList: View {
    @ObservedObject var model: ShareModel
    let folderId: String?
    let name: String
    /// Seçim yapıldı: tüm klasör seviyeleri kapanır.
    let chosen: () -> Void
    @State private var folders: [Node] = []
    @State private var loaded = false
    @State private var error: String?

    var body: some View {
        List {
            Section {
                Button {
                    model.choose(folderId: folderId, name: name)
                    chosen()
                } label: {
                    Label("Buraya kaydet: \(name)", systemImage: "checkmark.circle")
                }
            }
            if folderId == nil {
                Section {
                    NavigationLink(value: ShareFolderRoute.sharedWithMe) {
                        Label("Benimle paylaşılanlar", systemImage: "person.2")
                    }
                }
            }
            Section {
                if let error {
                    Text(error).foregroundStyle(.red)
                    Button("Yeniden dene") { Task { await load() } }
                } else if !loaded {
                    ProgressView()
                } else if folders.isEmpty {
                    Text("Alt klasör yok").foregroundStyle(.secondary)
                }
                ForEach(folders) { f in
                    NavigationLink(value: ShareFolderRoute(id: f.id, name: f.name)) {
                        Label(f.name, systemImage: "folder.fill")
                    }
                }
            }
        }
        .navigationTitle(name)
        .navigationBarTitleDisplayMode(.inline)
        .task { if !loaded { await load() } }
    }

    private func load() async {
        guard let client = model.client else { return }
        do {
            let l = try await client.list(parent: folderId, order: .default)
            folders = l.nodes.filter { $0.isFolder && $0.canEdit }
            error = nil
        } catch is CancellationError {
            return
        } catch {
            self.error = error.localizedDescription
        }
        loaded = true
    }
}

/// Düzenleme yetkim olan, benimle paylaşılmış klasörler (yükleme yalnız bunlara yapılabilir).
struct ShareSharedList: View {
    @ObservedObject var model: ShareModel
    @State private var folders: [Node] = []
    @State private var loaded = false
    @State private var error: String?

    var body: some View {
        List {
            if let error {
                Text(error).foregroundStyle(.red)
                Button("Yeniden dene") { Task { await load() } }
            } else if !loaded {
                ProgressView()
            } else if folders.isEmpty {
                Text("Düzenleyebileceğiniz paylaşılan klasör yok").foregroundStyle(.secondary)
            }
            ForEach(folders) { f in
                NavigationLink(value: ShareFolderRoute(id: f.id, name: f.name)) {
                    Label(f.name, systemImage: "folder.fill.badge.person.crop")
                }
            }
        }
        .navigationTitle("Benimle paylaşılanlar")
        .navigationBarTitleDisplayMode(.inline)
        .task { if !loaded { await load() } }
    }

    private func load() async {
        guard let client = model.client else { return }
        do {
            let list = try await client.nodes("shared-with-me")
            folders = NodeSorter.sorted(list.filter { $0.isFolder && $0.canEdit && !$0.isTrashed }, by: .default)
            error = nil
        } catch is CancellationError {
            return
        } catch let e as APIError where e.isMissingEndpoint {
            folders = []
            error = nil
        } catch {
            self.error = error.localizedDescription
        }
        loaded = true
    }
}
