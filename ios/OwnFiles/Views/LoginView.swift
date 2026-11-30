import SwiftUI

/// Giriş (M1): sunucu adresi, e-posta, parola → auth/login (platform "ios").
/// Ya da "QR kodu okut": web'deki "Mobil uygulamayı bağla" kodu → auth/pair (docs/INTEGRATION.md).
struct LoginView: View {
    @EnvironmentObject private var session: Session
    @EnvironmentObject private var links: LinkRouter
    @State private var scanning = false
    @AppStorage("lastServer") private var server = ""
    @AppStorage("lastEmail") private var email = ""
    @State private var password = ""
    @State private var busy = false
    @State private var error: String?
    @FocusState private var focus: Field?

    private enum Field: Hashable { case server, email, password }

    var body: some View {
        NavigationStack {
          ScrollViewReader { proxy in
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
                    Button {
                        error = nil
                        scanning = true
                    } label: {
                        HStack {
                            Spacer()
                            Label("QR kodu okut", systemImage: "qrcode.viewfinder").bold()
                            Spacer()
                        }
                    }
                    .disabled(busy)
                } footer: {
                    Text("Web'de hesap menüsünden \"Mobil uygulamayı bağla\"yı açın ve QR kodu okutun; parola gerekmez.")
                }
                Section {
                    TextField(ServerAddress.placeholder, text: $server)
                        .textContentType(.URL).keyboardType(.URL).textInputAutocapitalization(.never).autocorrectionDisabled()
                        .focused($focus, equals: .server).submitLabel(.next)
                        .onSubmit { focus = .email }
                        .id(Field.server)
                } header: {
                    Text("Sunucu adresi")
                } footer: {
                    Text("Tailscale ile yayınladığınız adres. Telefonda Tailscale uygulaması bağlı olmalı.")
                }
                Section("Hesap") {
                    TextField("E-posta", text: $email)
                        .textContentType(.username).keyboardType(.emailAddress).textInputAutocapitalization(.never).autocorrectionDisabled()
                        .focused($focus, equals: .email).submitLabel(.next)
                        .onSubmit { focus = .password }
                        .id(Field.email)
                    SecureField("Parola", text: $password).textContentType(.password)
                        .focused($focus, equals: .password).submitLabel(.go)
                        .onSubmit { Task { await login() } }
                        .id(Field.password)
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
                    .id("loginButton")
                }
            }
            // Klavye açılınca odaklanan alan (parolada "Giriş yap" düğmesi de) klavyenin üstüne kaydırılır.
            .scrollDismissesKeyboard(.interactively)
            .onChange(of: focus) { _, f in
                guard let f else { return }
                DispatchQueue.main.asyncAfter(deadline: .now() + 0.35) {
                    withAnimation(.easeOut(duration: 0.25)) {
                        if f == .password {
                            proxy.scrollTo("loginButton", anchor: .bottom)
                        } else {
                            proxy.scrollTo(f, anchor: .center)
                        }
                    }
                }
            }
          }
            .sheet(isPresented: $scanning) {
                QRScannerSheet { text in Task { await pair(scanned: text) } }
            }
            .onChange(of: links.pendingPair) { _, req in
                guard let req else { return }
                links.pendingPair = nil
                Task { await pair(req) }
            }
            .onAppear {
                if let req = links.pendingPair {
                    links.pendingPair = nil
                    Task { await pair(req) }
                }
            }
        }
    }

    private func pair(scanned text: String) async {
        guard case let .pair(server, code)? = AppLinks.parse(scanned: text) else {
            error = "Bu bir OwnFiles eşleştirme kodu değil. Web'de \"Mobil uygulamayı bağla\"daki QR kodu okutun."
            return
        }
        await pair(PairRequest(server: server, code: code))
    }

    private func pair(_ req: PairRequest) async {
        guard !busy else { return }
        busy = true
        error = nil
        defer { busy = false }
        server = req.server.absoluteString
        do {
            try await session.pair(server: req.server, code: req.code)
        } catch let e as APIError {
            switch e {
            case .unreachable: error = "Sunucuya ulaşılamıyor"
            case .server(_, "invalid_code", _, _): error = "Kodun süresi dolmuş, web'de yeni kod üretin"
            default: error = e.localizedDescription
            }
        } catch {
            self.error = error.localizedDescription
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
