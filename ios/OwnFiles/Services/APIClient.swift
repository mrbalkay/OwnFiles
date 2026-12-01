import Foundation

enum APIError: LocalizedError {
    case unreachable(String)
    case unauthorized
    case server(status: Int, code: String, message: String, received: Int64?)
    case invalidResponse

    var errorDescription: String? {
        switch self {
        case .unreachable: return ErrorText.unreachable
        case .unauthorized: return ErrorText.unauthorized
        case let .server(_, code, message, _): return ErrorText.forCode(code, fallback: message.isEmpty ? nil : message)
        case .invalidResponse: return ErrorText.invalidResponse
        }
    }

    var status: Int? {
        if case let .server(status, _, _, _) = self { return status }
        return nil
    }

    var code: String? {
        if case let .server(_, code, _, _) = self { return code }
        return nil
    }

    /// Uç sunucuda yok olabilir (eski sunucu): 404 ya da 405.
    var isMissingEndpoint: Bool {
        guard case let .server(status, _, _, _) = self else { return false }
        return status == 404 || status == 405
    }

    var isRetryable: Bool {
        switch self {
        case .unreachable: return true
        case let .server(status, _, _, _): return status >= 500 || status == 429
        default: return false
        }
    }

    /// Ağ hatasını sınıflandırır: iptal → CancellationError; diğerleri (Tailscale kapalı, ağ yok, zaman aşımı,
    /// TLS) → "Sunucuya ulaşılamıyor — Tailscale bağlı mı?".
    static func wrap(transport error: Error) -> Error {
        let ns = error as NSError
        if error is CancellationError || (ns.domain == NSURLErrorDomain && ns.code == NSURLErrorCancelled) {
            return CancellationError()
        }
        return APIError.unreachable(error.localizedDescription)
    }
}

extension Notification.Name {
    /// Sunucuda bir şey değişti (yükleme bitti, taşındı, silindi…): görünen listeler yenilenir.
    static let ownFilesDidChange = Notification.Name("net.balkay.ownfiles.didChange")
    /// Jeton geçersiz (401): oturum kapatılır.
    static let ownFilesUnauthorized = Notification.Name("net.balkay.ownfiles.unauthorized")
}

/// OwnFiles REST API istemcisi (/api/v1). Bearer jeton ile.
final class APIClient {
    let baseURL: URL
    let token: String?
    private let session: URLSession

    init(baseURL: URL, token: String?, session: URLSession = .shared) {
        self.baseURL = baseURL
        self.token = token
        self.session = session
    }

    func url(_ path: String, query: [String: String] = [:]) -> URL {
        ServerAddress.apiURL(base: baseURL, path: path, query: query) ?? baseURL
    }

    func authorized(_ url: URL, method: String = "GET") -> URLRequest {
        var r = URLRequest(url: url)
        r.httpMethod = method
        r.timeoutInterval = 60
        if let token { r.setValue("Bearer " + token, forHTTPHeaderField: "Authorization") }
        r.setValue("application/json", forHTTPHeaderField: "Accept")
        return r
    }

    func send<T: Decodable>(_ method: String, _ path: String, query: [String: String] = [:], body: Encodable? = nil, as type: T.Type = T.self) async throws -> T {
        var req = authorized(url(path, query: query), method: method)
        if let body {
            req.setValue("application/json", forHTTPHeaderField: "Content-Type")
            req.httpBody = try JSONEncoder().encode(AnyEncodable(body))
        }
        return try await perform(req)
    }

    func perform<T: Decodable>(_ req: URLRequest) async throws -> T {
        let data: Data
        let resp: URLResponse
        do {
            (data, resp) = try await session.data(for: req)
        } catch {
            throw APIError.wrap(transport: error)
        }
        return try Self.decode(data: data, response: resp)
    }

    static func decode<T: Decodable>(data: Data, response: URLResponse) throws -> T {
        try check(data: data, response: response)
        do {
            return try JSONDecoder().decode(T.self, from: data)
        } catch {
            throw APIError.invalidResponse
        }
    }

    /// Durum kodunu denetler; 2xx değilse sözleşmedeki hata gövdesini APIError'a çevirir.
    static func check(data: Data, response: URLResponse) throws {
        guard let http = response as? HTTPURLResponse else { throw APIError.invalidResponse }
        if http.statusCode == 401 {
            // Giriş isteğindeki 401 (yanlış parola, geçersiz QR kodu) oturum kapatmaz; gövdedeki koda bakılır.
            if let e = try? JSONDecoder().decode(APIErrorEnvelope.self, from: data), ["invalid_credentials", "invalid_code"].contains(e.error.code) {
                throw APIError.server(status: 401, code: e.error.code, message: e.error.message, received: nil)
            }
            NotificationCenter.default.post(name: .ownFilesUnauthorized, object: nil)
            throw APIError.unauthorized
        }
        guard (200..<300).contains(http.statusCode) else {
            if let e = try? JSONDecoder().decode(APIErrorEnvelope.self, from: data) {
                throw APIError.server(status: http.statusCode, code: e.error.code, message: e.error.message, received: e.error.received)
            }
            throw APIError.server(status: http.statusCode, code: "http_\(http.statusCode)", message: "Sunucu hatası (\(http.statusCode))", received: nil)
        }
    }

    /// Ham veri (küçük resimler için). 202 (henüz hazır değil) → nil.
    func data(_ path: String, query: [String: String] = [:]) async throws -> Data? {
        let req = authorized(url(path, query: query))
        let data: Data
        let resp: URLResponse
        do {
            (data, resp) = try await session.data(for: req)
        } catch {
            throw APIError.wrap(transport: error)
        }
        try Self.check(data: data, response: resp)
        if (resp as? HTTPURLResponse)?.statusCode == 202 { return nil }
        return data
    }

    /// Akış ucunun durumunu öğrenir (yalnız ilk 2 bayt istenir): 200/206 hazır, 202 hazırlanıyor, 409 oynatılamıyor.
    /// 401 ve ağ hataları fırlatılır; diğer durum kodları döner.
    func probe(_ path: String, query: [String: String] = [:]) async throws -> Int {
        var req = authorized(url(path, query: query))
        req.setValue("bytes=0-1", forHTTPHeaderField: "Range")
        req.setValue("*/*", forHTTPHeaderField: "Accept")
        let data: Data
        let resp: URLResponse
        do {
            (data, resp) = try await session.data(for: req)
        } catch {
            throw APIError.wrap(transport: error)
        }
        guard let http = resp as? HTTPURLResponse else { throw APIError.invalidResponse }
        if http.statusCode == 401 { try Self.check(data: data, response: resp) }
        return http.statusCode
    }

    /// Dosyayı indirir ve `destination`'a taşır (varsa üzerine yazar).
    func download(_ path: String, query: [String: String] = [:], to destination: URL, delegate: URLSessionTaskDelegate? = nil) async throws {
        var req = authorized(url(path, query: query))
        req.timeoutInterval = 300
        req.setValue("*/*", forHTTPHeaderField: "Accept")
        let tmp: URL
        let resp: URLResponse
        do {
            (tmp, resp) = try await session.download(for: req, delegate: delegate)
        } catch {
            throw APIError.wrap(transport: error)
        }
        if let http = resp as? HTTPURLResponse, !(200..<300).contains(http.statusCode) || http.statusCode == 202 {
            let body = (try? Data(contentsOf: tmp)) ?? Data()
            try? FileManager.default.removeItem(at: tmp)
            try Self.check(data: body, response: resp)
            throw APIError.server(status: http.statusCode, code: "pending", message: "Dosya henüz hazır değil.", received: nil)
        }
        let fm = FileManager.default
        try fm.createDirectory(at: destination.deletingLastPathComponent(), withIntermediateDirectories: true)
        if fm.fileExists(atPath: destination.path) { try fm.removeItem(at: destination) }
        try fm.moveItem(at: tmp, to: destination)
    }
}

private struct AnyEncodable: Encodable {
    let value: Encodable
    init(_ v: Encodable) { value = v }
    func encode(to encoder: Encoder) throws { try value.encode(to: encoder) }
}

// MARK: - Uç kısayolları (sözleşme §4)

extension APIClient {
    func list(parent: String?, order: SortOrder) async throws -> NodeListResponse {
        var q = order.query
        q["parent"] = parent ?? "root"
        return try await send("GET", "nodes", query: q)
    }

    func node(_ id: String) async throws -> NodeEnvelope {
        try await send("GET", "nodes/\(id)")
    }

    func nodes(_ path: String, query: [String: String] = [:]) async throws -> [Node] {
        let r: NodesResponse = try await send("GET", path, query: query)
        return r.nodes
    }

    @discardableResult
    func createFolder(parent: String?, name: String) async throws -> Node {
        let r: NodeEnvelope = try await send("POST", "folders", body: CreateFolderBody(parentId: parent, name: name))
        return r.node
    }

    @discardableResult
    func patch(_ id: String, _ patch: NodePatch) async throws -> Node {
        let r: NodeEnvelope = try await send("PATCH", "nodes/\(id)", body: patch)
        return r.node
    }

    /// nodes/trash|restore|purge
    func bulk(_ op: String, ids: [String]) async throws -> BulkResult {
        try await send("POST", "nodes/\(op)", body: IdsBody(ids: ids))
    }

    /// nodes/copy|move
    func bulk(_ op: String, ids: [String], parent: String?) async throws -> BulkResult {
        try await send("POST", "nodes/\(op)", body: IdsParentBody(ids: ids, parentId: parent))
    }

    /// "ad kopyası" aynı klasörde (spec §4); eski sunucuda nodes/copy ile aynı klasöre kopyalar.
    func duplicate(_ node: Node) async throws -> Node? {
        do {
            let r: NodeEnvelope = try await send("POST", "nodes/\(node.id)/copy-here", body: EmptyBody())
            return r.node
        } catch let e as APIError where e.isMissingEndpoint {
            // Yönlendiricinin 404'ü düğümün 404'ünden ayırt edilemez; düğüm gerçekten yoksa
            // nodes/copy de failed döner ve hata yine gösterilir.
            let r = try await bulk("copy", ids: [node.id], parent: node.parentId)
            if let f = r.failed.first { throw APIError.server(status: 409, code: f.code, message: "", received: nil) }
            return r.done.first
        }
    }
}

/// Bir şey değişti; görünen listeler yenilensin.
func notifyChanged() {
    NotificationCenter.default.post(name: .ownFilesDidChange, object: nil)
}
