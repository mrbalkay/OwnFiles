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
    var tint: Color {
        switch self {
        case .folder: return .gray
        case .shortcut: return .gray
        case .image: return .red
        case .video: return .pink
        case .audio: return .orange
        case .pdf: return .red
        case .document: return .blue
        case .spreadsheet: return .green
        case .presentation: return .orange
        case .archive: return .brown
        case .text: return .indigo
        case .other: return .secondary
        }
    }
}

// MARK: - Simge ve küçük resim

struct NodeIcon: View {
    let node: Node
    var size: CGFloat = 36
    @EnvironmentObject private var session: Session
    @State private var image: UIImage?

    var body: some View {
        ZStack {
            if let image {
                Image(uiImage: image)
                    .resizable()
                    .scaledToFill()
                    .frame(width: size, height: size)
                    .clipShape(RoundedRectangle(cornerRadius: size * 0.18))
            } else {
                Image(systemName: node.fileKind.symbol)
                    .font(.system(size: size * 0.6))
                    .foregroundStyle(node.isFolder ? (Color(hex: node.color) ?? .secondary) : node.fileKind.tint)
                    .frame(width: size, height: size)
            }
        }
        .task(id: "\(node.id)-\(node.version)") {
            guard node.isFile, node.hasPreview == true, let client = session.client else { return }
            image = await ThumbnailLoader.shared.image(for: node, client: client)
        }
    }
}

/// Satırdaki küçük rozetler: yıldız, paylaşılmış, çevrimdışı.
struct NodeBadges: View {
    let node: Node
    @EnvironmentObject private var offline: OfflineStore

    var body: some View {
        HStack(spacing: 4) {
            if node.isStarred { Image(systemName: "star.fill").foregroundStyle(.yellow) }
            if node.shared == true || !node.isOwner { Image(systemName: "person.2.fill").foregroundStyle(.secondary) }
            if offline.downloading.contains(node.id) {
                ProgressView().controlSize(.mini)
            } else if offline.contains(node.id) {
                Image(systemName: "arrow.down.circle.fill").foregroundStyle(.green).accessibilityLabel("Çevrimdışı kullanılabilir")
            }
        }
        .font(.caption2)
    }
}

struct NodeRow: View {
    let node: Node
    var showMenu = true
    var trashMode = false
    var siblings: [Node] = []

    var body: some View {
        HStack(spacing: 12) {
            NodeIcon(node: node, size: 36)
            VStack(alignment: .leading, spacing: 2) {
                Text(node.name).lineLimit(1).truncationMode(.middle).foregroundStyle(.primary)
                HStack(spacing: 6) {
                    NodeBadges(node: node)
                    Text(subtitle).font(.caption).foregroundStyle(.secondary).lineLimit(1)
                }
            }
            Spacer(minLength: 4)
            if showMenu {
                Menu {
                    NodeMenu(node: node, siblings: siblings, trashMode: trashMode)
                } label: {
                    Image(systemName: "ellipsis").foregroundStyle(.secondary).frame(width: 32, height: 32).contentShape(Rectangle())
                }
                .accessibilityLabel("Diğer işlemler")
            }
        }
        .contentShape(Rectangle())
    }

    private var subtitle: String {
        var parts: [String] = []
        if trashMode, let t = node.trashedAt {
            parts.append("Çöpe atıldı " + DateText.short(iso: t))
        } else if let u = node.updatedAt {
            parts.append(DateText.short(iso: u))
        }
        if node.isFile { parts.append(ByteFormat.string(node.size)) }
        if !node.isOwner, let o = node.owner?.name { parts.append(o) }
        return parts.joined(separator: " · ")
    }
}

struct NodeGridCell: View {
    let node: Node
    var siblings: [Node] = []
    var trashMode = false

    var body: some View {
        VStack(alignment: .leading, spacing: 6) {
            ZStack {
                RoundedRectangle(cornerRadius: 12).fill(Color(.secondarySystemBackground))
                NodeIcon(node: node, size: node.hasPreview == true ? 150 : 56)
                    .clipShape(RoundedRectangle(cornerRadius: 12))
            }
            .frame(height: 110)
            .clipped()
            HStack(spacing: 4) {
                Image(systemName: node.fileKind.symbol).font(.caption).foregroundStyle(node.isFolder ? (Color(hex: node.color) ?? .secondary) : node.fileKind.tint)
                Text(node.name).font(.subheadline).lineLimit(1).truncationMode(.middle)
                Spacer(minLength: 0)
                Menu {
                    NodeMenu(node: node, siblings: siblings, trashMode: trashMode)
                } label: {
                    Image(systemName: "ellipsis").foregroundStyle(.secondary).frame(width: 28, height: 28).contentShape(Rectangle())
                }
            }
            NodeBadges(node: node)
        }
        .contentShape(Rectangle())
    }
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
