import SwiftUI
import UIKit

/// Bağlantıyla paylaşım (M5): süre, parola, indirme izni; oluştur, kopyala, iptal et.
struct LinkShareView: View {
    let node: Node
    @EnvironmentObject private var session: Session
    @Environment(\.dismiss) private var dismiss
    @State private var shares: [LinkShare] = []
    @State private var expires: Int? = 7
    @State private var password = ""
    @State private var allowDownload = true
    @State private var createdURL: String?
    @State private var copied = false
    @State private var busy = false
    @State private var error: String?

    var body: some View {
        NavigationStack {
            Form {
                if let createdURL {
                    Section {
                        Text(createdURL).font(.callout.monospaced()).textSelection(.enabled)
                        Button {
                            UIPasteboard.general.string = createdURL
                            copied = true
                        } label: {
                            Label(copied ? "Kopyalandı" : "Bağlantıyı kopyala", systemImage: copied ? "checkmark" : "doc.on.doc")
                        }
                        if let url = URL(string: createdURL) {
                            ShareLink(item: url) { Label("Bağlantıyı gönder…", systemImage: "square.and.arrow.up") }
                        }
                    } header: {
                        Text("Yeni bağlantı hazır")
                    } footer: {
                        Text("Güvenlik için bağlantı adresi yalnız şimdi gösterilir; daha sonra yeniden görüntülenemez.")
                    }
                }
                Section("Yeni bağlantı oluştur") {
                    Picker("Geçerlilik", selection: $expires) {
                        ForEach(LinkShareBody.expiryChoices, id: \.self) { d in
                            Text(Self.expiryTitle(d)).tag(d)
                        }
                    }
                    SecureField("Parola (isteğe bağlı, en az 6 karakter)", text: $password)
                        .textContentType(.newPassword)
                    if node.isFile || node.isFolder {
                        Toggle("İndirmeye izin ver", isOn: $allowDownload)
                    }
                    Button {
                        Task { await create() }
                    } label: {
                        HStack {
                            if busy { ProgressView() }
                            Text("Bağlantı oluştur").bold()
                        }
                    }
                    .disabled(busy || (!password.isEmpty && password.count < 6))
                }
                if !shares.isEmpty {
                    Section {
                        ForEach(shares) { s in
                            VStack(alignment: .leading, spacing: 4) {
                                HStack {
                                    Image(systemName: s.hasPassword ? "lock.fill" : "link")
                                    Text("Oluşturuldu: \(DateText.short(iso: s.createdAt))")
                                }
                                .font(.subheadline)
                                Text(details(s)).font(.caption).foregroundStyle(.secondary)
                            }
                            .swipeActions {
                                Button(role: .destructive) { Task { await revoke(s) } } label: { Label("İptal et", systemImage: "xmark.circle") }
                            }
                        }
                    } header: {
                        Text("Etkin bağlantılar")
                    } footer: {
                        Text("Bir bağlantıyı kapatmak için sola kaydırıp İptal et'e dokunun.")
                    }
                }
            }
            .navigationTitle("Bağlantıyı paylaş")
            .navigationBarTitleDisplayMode(.inline)
            .toolbar { ToolbarItem(placement: .confirmationAction) { Button("Bitti") { dismiss() } } }
            .task { await load() }
            .errorAlert($error)
        }
    }

    static func expiryTitle(_ d: Int?) -> String {
        switch d {
        case nil: return "Süresiz"
        case 1: return "1 gün"
        case 365: return "1 yıl"
        case let n?: return "\(n) gün"
        }
    }

    private func details(_ s: LinkShare) -> String {
        var parts: [String] = []
        parts.append(s.expiresAt.map { "Son geçerlilik: " + DateText.short(iso: $0) } ?? "Süresiz")
        if !s.allowDownload { parts.append("indirme kapalı") }
        parts.append("\(s.accessCount) açılma")
        return parts.joined(separator: " · ")
    }

    private func load() async {
        guard let client = session.client else { return }
        do {
            let r: LinkSharesResponse = try await client.send("GET", "shares", query: ["node_id": node.id])
            shares = r.shares
        } catch is CancellationError {
        } catch {
            self.error = error.localizedDescription
        }
    }

    private func create() async {
        guard let client = session.client else { return }
        busy = true
        defer { busy = false }
        do {
            let body = LinkShareBody(nodeId: node.id, expiresInDays: expires, password: password.isEmpty ? nil : password, allowDownload: allowDownload)
            let r: LinkShareCreated = try await client.send("POST", "shares", body: body)
            createdURL = r.url
            copied = false
            password = ""
            UIPasteboard.general.string = r.url
            copied = true
            await load()
        } catch {
            self.error = error.localizedDescription
        }
    }

    private func revoke(_ s: LinkShare) async {
        guard let client = session.client else { return }
        do {
            let _: LinkShareEnvelope = try await client.send("DELETE", "shares/\(s.id)")
            await load()
        } catch {
            self.error = error.localizedDescription
        }
    }
}

/// Kişilerle paylaşım (W1/M5): Görüntüleyen / Yorumcu / Düzenleyen.
struct MembersView: View {
    let node: Node
    @EnvironmentObject private var session: Session
    @Environment(\.dismiss) private var dismiss
    @State private var owner: NodeOwner?
    @State private var members: [Member] = []
    @State private var email = ""
    @State private var role: NodeAccess = .viewer
    @State private var loaded = false
    @State private var unsupported = false
    @State private var busy = false
    @State private var error: String?

    private let roles: [NodeAccess] = [.viewer, .commenter, .editor]

    var body: some View {
        NavigationStack {
            Form {
                if unsupported {
                    Section {
                        Text("Sunucunuz kişilerle paylaşımı henüz desteklemiyor; OwnFiles sunucusunu güncelleyin.")
                            .foregroundStyle(.secondary)
                    }
                } else {
                    if node.canManageMembers {
                        Section {
                            TextField("E-posta adresi", text: $email)
                                .keyboardType(.emailAddress).textContentType(.emailAddress)
                                .textInputAutocapitalization(.never).autocorrectionDisabled()
                            Picker("Rol", selection: $role) {
                                ForEach(roles, id: \.self) { r in Text(r.title).tag(r) }
                            }
                            Button {
                                Task { await add() }
                            } label: {
                                HStack {
                                    if busy { ProgressView() }
                                    Text("Paylaş").bold()
                                }
                            }
                            .disabled(busy || !email.contains("@"))
                        } header: {
                            Text("Kişi ekle")
                        } footer: {
                            Text(node.isFolder ? "Klasör paylaşımı içindeki tüm öğelere geçerlidir." : "Kişi bu OwnFiles sunucusunda kayıtlı olmalı.")
                        }
                    }
                    Section("Erişimi olanlar") {
                        if let owner {
                            row(name: owner.name, email: owner.email ?? "", trailing: Text("Sahip").foregroundStyle(.secondary))
                        }
                        ForEach(members) { m in
                            memberRow(m)
                        }
                        if loaded && members.isEmpty {
                            Text("Henüz kimseyle paylaşılmadı.").foregroundStyle(.secondary)
                        }
                    }
                }
            }
            .navigationTitle("Kişilerle paylaş")
            .navigationBarTitleDisplayMode(.inline)
            .toolbar { ToolbarItem(placement: .confirmationAction) { Button("Bitti") { dismiss() } } }
            .task { await load() }
            .errorAlert($error)
        }
    }

    private func row<T: View>(name: String, email: String, trailing: T) -> some View {
        HStack {
            Image(systemName: "person.crop.circle.fill").font(.title2).foregroundStyle(.secondary)
            VStack(alignment: .leading) {
                Text(name)
                if !email.isEmpty { Text(email).font(.caption).foregroundStyle(.secondary) }
            }
            Spacer()
            trailing
        }
    }

    @ViewBuilder
    private func memberRow(_ m: Member) -> some View {
        let isMe = m.userId == session.user?.id
        if m.isInherited {
            row(name: m.name, email: m.email, trailing: VStack(alignment: .trailing) {
                Text(m.access.title)
                Text("Üst klasörden").font(.caption2)
            }.foregroundStyle(.secondary))
        } else if node.canManageMembers || isMe {
            row(name: m.name, email: m.email, trailing: Menu {
                if node.canManageMembers {
                    ForEach(roles, id: \.self) { r in
                        Button {
                            Task { await change(m, to: r) }
                        } label: {
                            if r == m.access { Label(r.title, systemImage: "checkmark") } else { Text(r.title) }
                        }
                    }
                    Divider()
                }
                Button(role: .destructive) {
                    Task { await remove(m) }
                } label: {
                    Label(isMe ? "Paylaşımdan çık" : "Erişimi kaldır", systemImage: "person.badge.minus")
                }
            } label: {
                HStack(spacing: 2) {
                    Text(m.access.title)
                    Image(systemName: "chevron.up.chevron.down").font(.caption2)
                }
            })
        } else {
            row(name: m.name, email: m.email, trailing: Text(m.access.title).foregroundStyle(.secondary))
        }
    }

    private func load() async {
        guard let client = session.client else { return }
        do {
            let r: MembersResponse = try await client.send("GET", "nodes/\(node.id)/members")
            owner = r.owner
            members = r.members
            unsupported = false
        } catch let e as APIError where e.isMissingEndpoint {
            // Düğüm az önce listelendi; 404/405 burada eski sunucuda ucun olmaması demektir.
            unsupported = true
        } catch is CancellationError {
        } catch {
            self.error = error.localizedDescription
        }
        loaded = true
    }

    private func add() async {
        guard let client = session.client else { return }
        busy = true
        defer { busy = false }
        do {
            let _: MemberEnvelope = try await client.send("POST", "nodes/\(node.id)/members",
                                                          body: MemberAddBody(email: email.trimmingCharacters(in: .whitespaces), role: role.rawValue))
            email = ""
            await load()
            notifyChanged()
        } catch {
            self.error = error.localizedDescription
        }
    }

    private func change(_ m: Member, to r: NodeAccess) async {
        guard let client = session.client, r != m.access else { return }
        do {
            let _: MemberEnvelope = try await client.send("PATCH", "nodes/\(node.id)/members/\(m.userId)", body: RoleBody(role: r.rawValue))
            await load()
        } catch {
            self.error = error.localizedDescription
        }
    }

    private func remove(_ m: Member) async {
        guard let client = session.client else { return }
        do {
            let _: OkResponse = try await client.send("DELETE", "nodes/\(node.id)/members/\(m.userId)")
            notifyChanged()
            if m.userId == session.user?.id {
                dismiss()
            } else {
                await load()
            }
        } catch {
            self.error = error.localizedDescription
        }
    }
}
