import SwiftUI

/// Giriş (M1): sunucu adresi, e-posta, parola → auth/login (platform "ios").
struct LoginView: View {
    @EnvironmentObject private var session: Session
    @AppStorage("lastServer") private var server = ServerAddress.defaultURL
    @AppStorage("lastEmail") private var email = ""
    @State private var password = ""
    @State private var busy = false
    @State private var error: String?

    var body: some View {
        NavigationStack {
            Form {
                Section {
                    VStack(alignment: .leading, spacing: 6) {
                        HStack(spacing: 10) {
                            Image(systemName: "folder.fill").font(.largeTitle).foregroundStyle(.tint)
                            Text("OwnFiles").font(.largeTitle.bold())
                        }
                        Text("Dosyalarınız kendi sunucunuzda.").foregroundStyle(.secondary)
                    }
                    .padding(.vertical, 8)
                    .listRowBackground(Color.clear)
                }
                Section {
                    TextField(ServerAddress.defaultURL, text: $server)
                        .textContentType(.URL).keyboardType(.URL).textInputAutocapitalization(.never).autocorrectionDisabled()
                } header: {
                    Text("Sunucu adresi")
                } footer: {
                    Text("Tailscale ile yayınladığınız adres. Telefonda Tailscale uygulaması bağlı olmalı.")
                }
                Section("Hesap") {
                    TextField("E-posta", text: $email)
                        .textContentType(.username).keyboardType(.emailAddress).textInputAutocapitalization(.never).autocorrectionDisabled()
                    SecureField("Parola", text: $password).textContentType(.password)
                        .onSubmit { Task { await login() } }
                }
                if let error {
                    Section { Label(error, systemImage: "exclamationmark.triangle").foregroundStyle(.red) }
                }
                Section {
                    Button {
                        Task { await login() }
                    } label: {
                        HStack {
                            Spacer()
                            if busy { ProgressView() } else { Text("Giriş yap").bold() }
                            Spacer()
                        }
                    }
                    .disabled(busy || server.isEmpty || email.isEmpty || password.isEmpty)
                }
            }
        }
    }

    private func login() async {
        guard !busy, !server.isEmpty, !email.isEmpty, !password.isEmpty else { return }
        busy = true
        error = nil
        defer { busy = false }
        do {
            try await session.login(server: server, email: email, password: password)
            password = ""
        } catch {
            self.error = error.localizedDescription
        }
    }
}
