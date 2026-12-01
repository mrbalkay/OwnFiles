import SwiftUI
import UIKit

// MARK: - Ortam

extension View {
    /// Sayfa ve tam ekran sunumlarında paylaşılan nesneleri açıkça yeniden verir.
    @MainActor
    func appEnvironment() -> some View {
        self
            .environmentObject(Session.shared)
            .environmentObject(UploadManager.shared)
            .environmentObject(OfflineStore.shared)
    }

    /// Hata uyarısı (nil değilse gösterilir).
    func errorAlert(_ error: Binding<String?>) -> some View {
        alert("Hata", isPresented: Binding(get: { error.wrappedValue != nil }, set: { if !$0 { error.wrappedValue = nil } })) {
            Button("Tamam", role: .cancel) {}
        } message: {
            Text(error.wrappedValue ?? "")
        }
    }
}

extension Color {
    /// "#4285f4" biçiminde renk (klasör rengi). Geçersizse nil.
    init?(hex: String?) {
        guard var s = hex?.trimmingCharacters(in: .whitespaces), !s.isEmpty else { return nil }
        if s.hasPrefix("#") { s.removeFirst() }
        guard s.count == 6, let v = UInt32(s, radix: 16) else { return nil }
        self.init(red: Double((v >> 16) & 0xff) / 255, green: Double((v >> 8) & 0xff) / 255, blue: Double(v & 0xff) / 255)
    }
}

extension FileKind {
    /// Dosya türü rengi: sakin, sistem renkleri (Drive / Dosyalar uygulamasındaki gibi yalnız simgede).
    var tint: Color {
        switch self {
        case .folder: return .accentColor
        case .shortcut: return .gray
        case .image: return .teal
        case .video: return .purple
        case .audio: return .pink
        case .pdf: return .red
        case .document: return .blue
        case .spreadsheet: return .green
        case .presentation: return .orange
        case .archive: return .brown
        case .text: return .indigo
        case .other: return .gray
        }
    }
}

extension Node {
    /// Klasör rengi (kullanıcı seçtiyse) ya da türün rengi.
    var iconTint: Color {
        if isFolder { return Color(hex: color) ?? .accentColor }
        return fileKind.tint
    }
}

// MARK: - Simge ve küçük resim

/// Türün simgesi: hafif renkli yuvarlatılmış kare içinde SF Symbol.
struct FileTypeGlyph: View {
    let node: Node
    var size: CGFloat = 40

    var body: some View {
        ZStack {
            RoundedRectangle(cornerRadius: size * 0.22, style: .continuous)
                .fill(node.iconTint.opacity(0.12))
            Image(systemName: node.fileKind.symbol)
                .font(.system(size: size * 0.46, weight: .medium))
                .foregroundStyle(node.iconTint)
        }
        .frame(width: size, height: size)
        .accessibilityHidden(true)
    }
}

/// Küçük resim (varsa) ya da tür simgesi.
struct NodeIcon: View {
    let node: Node
    var size: CGFloat = 40
    @EnvironmentObject private var session: Session
    @State private var image: UIImage?

    var body: some View {
        ZStack {
            if let image {
                Image(uiImage: image)
                    .resizable()
                    .scaledToFill()
                    .frame(width: size, height: size)
                    .clipShape(RoundedRectangle(cornerRadius: size * 0.18, style: .continuous))
                    .overlay(alignment: .bottomLeading) { videoBadge }
            } else {
                FileTypeGlyph(node: node, size: size)
            }
        }
        .frame(width: size, height: size)
        .task(id: "\(node.id)-\(node.version)") {
            guard node.isFile, node.hasPreview == true, let client = session.client else { return }
            image = await ThumbnailLoader.shared.image(for: node, client: client)
        }
    }

    @ViewBuilder
    private var videoBadge: some View {
        if node.fileKind == .video {
            Image(systemName: "play.fill")
                .font(.system(size: max(7, size * 0.2), weight: .bold))
                .foregroundStyle(.white)
                .padding(max(2, size * 0.06))
                .background(Color.black.opacity(0.55), in: Circle())
                .padding(max(2, size * 0.06))
        }
    }
}

/// Büyük küçük resim (ızgara hücresi ve bağlam menüsü önizlemesi). Ortam nesnesine bağlı değildir:
/// bağlam menüsü önizlemesi ayrı bir barındırıcıda çizilir.
struct NodeThumbnail: View {
    let node: Node
    var cornerRadius: CGFloat = 10
    @State private var image: UIImage?

    var body: some View {
        ZStack {
            Rectangle().fill(Color(.secondarySystemFill))
            if let image {
                Image(uiImage: image)
                    .resizable()
                    .scaledToFill()
            } else {
                Image(systemName: node.fileKind.symbol)
                    .font(.system(size: 34, weight: .regular))
                    .foregroundStyle(node.iconTint)
            }
            if node.fileKind == .video && image != nil {
                Image(systemName: "play.circle.fill")
                    .font(.system(size: 34))
                    .symbolRenderingMode(.palette)
                    .foregroundStyle(Color.white, Color.black.opacity(0.45))
            }
        }
        .clipShape(RoundedRectangle(cornerRadius: cornerRadius, style: .continuous))
        .task(id: "\(node.id)-\(node.version)") {
            guard node.isFile, node.hasPreview == true, let client = Session.shared.client else { return }
            image = await ThumbnailLoader.shared.image(for: node, client: client)
        }
    }
}

/// Bağlam menüsü önizlemesi: küçük resim, ad ve tarih.
struct NodeContextPreview: View {
    let node: Node

    var body: some View {
        VStack(alignment: .leading, spacing: 10) {
            NodeThumbnail(node: node, cornerRadius: 12)
                .frame(width: 300, height: node.hasPreview == true ? 300 : 160)
            VStack(alignment: .leading, spacing: 2) {
                Text(node.name).font(.headline).lineLimit(2)
                Text(NodeText.subtitle(node)).font(.subheadline).foregroundStyle(.secondary)
            }
            .padding(.horizontal, 4)
        }
        .padding(12)
        .frame(width: 324)
        .background(Color(.systemBackground))
    }
}

/// Satırdaki küçük rozetler: yıldız, paylaşılmış, çevrimdışı.
struct NodeBadges: View {
    let node: Node
    @EnvironmentObject private var offline: OfflineStore

    var body: some View {
        HStack(spacing: 4) {
            if node.isStarred { Image(systemName: "star.fill").foregroundStyle(.yellow).accessibilityLabel("Yıldızlı") }
            if node.shared == true || !node.isOwner {
                Image(systemName: "person.2.fill").foregroundStyle(.secondary).accessibilityLabel("Paylaşılmış")
            }
            if offline.downloading.contains(node.id) {
                ProgressView().controlSize(.mini)
            } else if offline.contains(node.id) {
                Image(systemName: "arrow.down.circle.fill").foregroundStyle(.green).accessibilityLabel("Çevrimdışı kullanılabilir")
            }
        }
        .font(.caption2)
    }
}

/// "…" düğmesi (satır ve hücrelerde).
struct NodeMoreButton: View {
    let node: Node
    var siblings: [Node] = []
    var trashMode = false

    var body: some View {
        Menu {
            NodeMenu(node: node, siblings: siblings, trashMode: trashMode)
        } label: {
            Image(systemName: "ellipsis")
                .font(.body.weight(.medium))
                .foregroundStyle(.secondary)
                .frame(width: 32, height: 32)
                .contentShape(Rectangle())
        }
        .accessibilityLabel("Diğer işlemler")
    }
}

/// Dosya satırı: küçük resim, ad, dosyanın kendi tarihi ve boyut.
struct NodeRow: View {
    let node: Node
    var showMenu = true
    var trashMode = false
    var siblings: [Node] = []

    var body: some View {
        HStack(spacing: 12) {
            NodeIcon(node: node, size: 40)
            VStack(alignment: .leading, spacing: 3) {
                Text(node.name)
                    .font(.body)
                    .lineLimit(1)
                    .truncationMode(.middle)
                    .foregroundStyle(.primary)
                HStack(spacing: 5) {
                    NodeBadges(node: node)
                    Text(subtitle).font(.footnote).foregroundStyle(.secondary).lineLimit(1)
                }
            }
            Spacer(minLength: 4)
            if showMenu { NodeMoreButton(node: node, siblings: siblings, trashMode: trashMode) }
        }
        .padding(.vertical, 2)
        .contentShape(Rectangle())
    }

    private var subtitle: String {
        if trashMode, let t = node.trashedAt {
            var parts = ["Çöpe atıldı " + DateText.short(iso: t)]
            if node.isFile { parts.append(ByteFormat.string(node.size)) }
            return parts.joined(separator: " · ")
        }
        return NodeText.subtitle(node)
    }
}

/// Klasör kutucuğu ("Klasörler" ızgarası): simge, ad, rozetler.
struct FolderTile: View {
    let node: Node
    var siblings: [Node] = []

    var body: some View {
        HStack(spacing: 10) {
            Image(systemName: node.isShared ? "folder.fill.badge.person.crop" : "folder.fill")
                .font(.system(size: 22))
                .foregroundStyle(node.iconTint)
                .frame(width: 28)
            VStack(alignment: .leading, spacing: 1) {
                Text(node.name)
                    .font(.subheadline.weight(.medium))
                    .lineLimit(1)
                    .truncationMode(.middle)
                    .foregroundStyle(.primary)
                if !node.isOwner, let o = node.owner?.name {
                    Text(o).font(.caption).foregroundStyle(.secondary).lineLimit(1)
                }
            }
            Spacer(minLength: 0)
            if node.isStarred {
                Image(systemName: "star.fill").font(.caption2).foregroundStyle(.yellow)
            }
            NodeMoreButton(node: node, siblings: siblings)
        }
        .padding(.leading, 12)
        .padding(.trailing, 4)
        .frame(height: 56)
        .background(Color(.secondarySystemBackground), in: RoundedRectangle(cornerRadius: 12, style: .continuous))
        .overlay(
            RoundedRectangle(cornerRadius: 12, style: .continuous)
                .strokeBorder(Color(.separator).opacity(0.5), lineWidth: 0.5)
        )
        .contentShape(RoundedRectangle(cornerRadius: 12, style: .continuous))
    }
}

extension Node {
    var isShared: Bool { shared == true || !isOwner }
}

/// Izgara hücresi (dosyalar): kare küçük resim, ad, tarih.
struct NodeGridCell: View {
    let node: Node
    var siblings: [Node] = []
    var trashMode = false

    var body: some View {
        VStack(alignment: .leading, spacing: 6) {
            Color.clear
                .aspectRatio(1, contentMode: .fit)
                .overlay { NodeThumbnail(node: node, cornerRadius: 10) }
                .overlay(alignment: .topTrailing) {
                    NodeBadges(node: node)
                        .padding(4)
                        .background(.thinMaterial, in: Capsule())
                        .padding(6)
                        .opacity(hasBadges ? 1 : 0)
                }
            HStack(alignment: .top, spacing: 2) {
                VStack(alignment: .leading, spacing: 1) {
                    Text(node.name).font(.footnote.weight(.medium)).lineLimit(1).truncationMode(.middle)
                    Text(dateText).font(.caption2).foregroundStyle(.secondary).lineLimit(1)
                }
                Spacer(minLength: 0)
                NodeMoreButton(node: node, siblings: siblings, trashMode: trashMode)
                    .frame(width: 24, height: 28)
            }
        }
        .contentShape(Rectangle())
    }

    private var hasBadges: Bool { node.isStarred || node.isShared }

    private var dateText: String {
        guard let d = node.contentDate else { return "" }
        return DateText.short(d)
    }
}

// MARK: - Yükleniyor iskeleti

/// İçerik yüklenirken sabit yer tutucular (klasör kutucukları ve dosya satırları).
struct SkeletonList: View {
    var folders = true

    var body: some View {
        ScrollView {
            VStack(alignment: .leading, spacing: 16) {
                if folders {
                    SectionTitle(text: "Klasörler")
                    LazyVGrid(columns: FolderGrid.columns, spacing: 10) {
                        ForEach(0..<4, id: \.self) { _ in
                            RoundedRectangle(cornerRadius: 12, style: .continuous)
                                .fill(Color(.secondarySystemFill))
                                .frame(height: 56)
                        }
                    }
                }
                SectionTitle(text: "Dosyalar")
                VStack(spacing: 14) {
                    ForEach(0..<8, id: \.self) { i in skeletonRow(i) }
                }
            }
            .padding(.horizontal, 16)
            .padding(.top, 8)
        }
        .scrollDisabled(true)
        .redacted(reason: .placeholder)
        .accessibilityLabel("Yükleniyor")
    }

    private func skeletonRow(_ i: Int) -> some View {
        HStack(spacing: 12) {
            RoundedRectangle(cornerRadius: 8, style: .continuous)
                .fill(Color(.secondarySystemFill))
                .frame(width: 40, height: 40)
            VStack(alignment: .leading, spacing: 6) {
                RoundedRectangle(cornerRadius: 4).fill(Color(.secondarySystemFill))
                    .frame(width: CGFloat(140 + (i * 37) % 90), height: 12)
                RoundedRectangle(cornerRadius: 4).fill(Color(.tertiarySystemFill))
                    .frame(width: 96, height: 10)
            }
            Spacer()
        }
    }
}

/// Bölüm başlığı ("Klasörler", "Dosyalar").
struct SectionTitle: View {
    let text: String
    var count: Int?

    var body: some View {
        HStack(spacing: 6) {
            Text(text).font(.subheadline.weight(.semibold)).foregroundStyle(.primary)
            if let count {
                Text("\(count)").font(.subheadline).foregroundStyle(.secondary).monospacedDigit()
            }
        }
        .accessibilityElement(children: .combine)
    }
}

enum FolderGrid {
    /// 390 pt genişlikte iki sütun; iPad/yatayda daha fazla.
    static let columns = [GridItem(.adaptive(minimum: 160), spacing: 10)]
    static let fileColumns = [GridItem(.adaptive(minimum: 104), spacing: 12)]
}

// MARK: - Durum görünümleri

struct ErrorStateView: View {
    let message: String
    var retry: (() -> Void)?

    var body: some View {
        ContentUnavailableView {
            Label(message == ErrorText.unreachable ? "Bağlantı yok" : "Bir sorun oluştu",
                  systemImage: message == ErrorText.unreachable ? "wifi.exclamationmark" : "exclamationmark.triangle")
        } description: {
            Text(message)
        } actions: {
            if let retry { Button("Yeniden dene", action: retry).buttonStyle(.borderedProminent) }
        }
    }
}

struct BusyOverlay: View {
    let text: String

    var body: some View {
        ZStack {
            Color.black.opacity(0.15).ignoresSafeArea()
            VStack(spacing: 10) {
                ProgressView()
                Text(text).font(.callout)
            }
            .padding(20)
            .background(.regularMaterial, in: RoundedRectangle(cornerRadius: 14))
        }
    }
}

/// iOS paylaşım menüsü (dosyanın kendisini WhatsApp, Mail vb. ile göndermek için).
struct ActivityView: UIViewControllerRepresentable {
    let items: [Any]

    func makeUIViewController(context: Context) -> UIActivityViewController {
        UIActivityViewController(activityItems: items, applicationActivities: nil)
    }

    func updateUIViewController(_ controller: UIActivityViewController, context: Context) {}
}
