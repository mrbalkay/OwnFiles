import SwiftUI

/// Hesap: kullanıcı, depolama kullanımı, çevrimdışı dosyalar, çöp kutusu, yüklemeler, çıkış.
struct AccountView: View {
    @EnvironmentObject private var session: Session
    @EnvironmentObject private var offline: OfflineStore
    @EnvironmentObject private var uploads: UploadManager
    @Environment(\.dismiss) private var dismiss
    @State private var usage: UsageResponse?
    @State private var cacheBytes: Int64 = 0
    @State private var confirmLogout = false
    @State private var showUploads = false
    @StateObject private var actions = NodeActionCenter()
    @StateObject private var router = TabRouter()

    var body: some View {
        NavigationStack(path: $router.path) {
            List {
                Section {
                    HStack(spacing: 12) {
                        Image(systemName: "person.crop.circle.fill").font(.system(size: 44)).foregroundStyle(.tint)
                        VStack(alignment: .leading) {
                            Text(session.user?.name ?? "–").font(.headline)
                            Text(session.user?.email ?? "").font(.subheadline).foregroundStyle(.secondary)
                        }
                    }
                }
                Section("Depolama") {
                    if let usage {
                        VStack(alignment: .leading, spacing: 6) {
                            if let f = ByteFormat.fraction(used: usage.usedBytes, quota: usage.quotaBytes) {
                                ProgressView(value: f)
                            }
                            Text(ByteFormat.usage(used: usage.usedBytes, quota: usage.quotaBytes))
                            if let t = usage.trashBytes, let v = usage.versionsBytes {
                                Text("Çöp: \(ByteFormat.string(t)) · Eski sürümler: \(ByteFormat.string(v))")
                                    .font(.caption).foregroundStyle(.secondary)
                            }
                        }
                    } else {
                        ProgressView()
                    }
                }
                Section {
                    NavigationLink { OfflineFilesView() } label: {
                        LabeledContent {
                            Text("\(offline.index.entries.count)")
                        } label: {
                            Label("Çevrimdışı dosyalar", systemImage: "arrow.down.circle")
                        }
                    }
                    NavigationLink {
                        NodeCollectionView(source: .trash).navigationTitle("Çöp kutusu")
                    } label: {
                        Label("Çöp kutusu", systemImage: "trash")
                    }
                    NavigationLink {
                        NodeCollectionView(source: .recent).navigationTitle("Son dosyalar")
                    } label: {
                        Label("Son dosyalar", systemImage: "clock")
                    }
                    Button { showUploads = true } label: {
                        LabeledContent {
                            if !uploads.activeJobs.isEmpty { Text("\(uploads.activeJobs.count)") }
                        } label: {
                            Label("Yüklemeler", systemImage: "arrow.up.circle")
                        }
                    }
                    .foregroundStyle(Color.primary)
                }
                SiblingAppsSection()
                Section {
                    LabeledContent("Sunucu", value: session.serverURL?.host ?? "–")
                    LabeledContent("Önbellek", value: ByteFormat.string(cacheBytes))
                    Button("Önbelleği temizle") {
                        FileCache.clear()
                        cacheBytes = 0
                    }
                    LabeledContent("Sürüm", value: Self.appVersion)
                }
                Section {
                    Button("Çıkış yap", role: .destructive) { confirmLogout = true }
                }
            }
            .navigationTitle("Hesap")
            .navigationBarTitleDisplayMode(.inline)
            .navigationDestination(for: FolderRoute.self) { r in FolderView(folderId: r.id, title: r.name) }
            .toolbar { ToolbarItem(placement: .confirmationAction) { Button("Bitti") { dismiss() } } }
            .confirmationDialog("Çıkış yapılsın mı?", isPresented: $confirmLogout, titleVisibility: .visible) {
                Button("Çıkış yap", role: .destructive) {
                    Task {
                        await session.logout()
                        dismiss()
                    }
                }
            } message: {
                Text("Bu cihazdaki çevrimdışı kopyalar ve bekleyen yüklemeler silinir.")
            }
            .sheet(isPresented: $showUploads) { UploadsView().appEnvironment() }
            .task {
                cacheBytes = FileCache.size()
                if let client = session.client {
                    usage = try? await client.send("GET", "usage")
                }
            }
        }
        .environmentObject(actions)
        .environmentObject(router)
        .nodeActionHost(actions, router: router)
    }

    static var appVersion: String {
        let v = Bundle.main.infoDictionary?["CFBundleShortVersionString"] as? String ?? "?"
        let b = Bundle.main.infoDictionary?["CFBundleVersion"] as? String ?? "?"
        return "\(v) (\(b))"
    }
}

/// Çevrimdışı kullanılabilir dosyalar (M8): sunucuya ulaşılamasa da açılır.
struct OfflineFilesView: View {
    @EnvironmentObject private var offline: OfflineStore
    @State private var opened: VersionsView.OpenedFile?

    var body: some View {
        List {
            if offline.index.entries.isEmpty {
                ContentUnavailableView("Çevrimdışı dosya yok", systemImage: "arrow.down.circle",
                                       description: Text("Bir dosyanın menüsünden \"Çevrimdışı kullanılabilir yap\"ı seçin."))
            } else {
                Section {
                    ForEach(offline.index.sortedEntries) { e in
                        HStack(spacing: 12) {
                            Image(systemName: FileKind.of(name: e.name, mime: e.mime).symbol)
                                .foregroundStyle(FileKind.of(name: e.name, mime: e.mime).tint)
                                .frame(width: 32)
                            VStack(alignment: .leading) {
                                Text(e.name).lineLimit(1).truncationMode(.middle)
                                Text("\(ByteFormat.string(e.size)) · indirildi \(DateText.short(e.downloadedAt))")
                                    .font(.caption).foregroundStyle(.secondary)
                            }
                            Spacer()
                            if offline.downloading.contains(e.nodeId) { ProgressView() }
                        }
                        .contentShape(Rectangle())
                        .onTapGesture { opened = .init(url: offline.fileURL(e), title: e.name) }
                        .swipeActions {
                            Button(role: .destructive) { offline.remove(e.nodeId) } label: { Label("Kaldır", systemImage: "xmark") }
                        }
                    }
                } footer: {
                    Text("Toplam \(ByteFormat.string(offline.index.totalBytes)). Uygulama açıldığında sunucudaki yeni sürümler indirilir.")
                }
            }
        }
        .navigationTitle("Çevrimdışı dosyalar")
        .refreshable { await offline.refresh() }
        .fullScreenCover(item: $opened) { f in LocalPreviewScreen(url: f.url, title: f.title) }
    }
}
