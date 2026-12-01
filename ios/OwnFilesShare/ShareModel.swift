import Foundation
import UniformTypeIdentifiers

/// Paylaşılan ve kaydedilmeye hazırlanan dosya (App Group'taki hazırlık klasöründe bir kopya).
struct StagedFile: Identifiable, Equatable {
    let id = UUID()
    let url: URL
    let name: String
    let size: Int64
}

/// "OwnFiles'a kaydet" (M9): paylaşılan dosyaları hazırlar, seçilen klasöre yükler. Sunucuya ulaşılamazsa
/// dosyalar App Group gelen kutusuna bırakılır; uygulama açıldığında yükleme kuyruğuna alınır.
@MainActor
final class ShareModel: ObservableObject {
    enum Phase: Equatable {
        case loading
        case notLoggedIn
        case ready
        case uploading
        case done(String)
        case handedOff(String)
        case failed(String)
    }

    @Published var phase: Phase = .loading
    @Published var files: [StagedFile] = []
    @Published var folderId: String?
    @Published var folderName = "Dosyalarım"
    @Published var sentBytes: Int64 = 0
    @Published var currentIndex = 0
    @Published var skipped = 0

    let client: APIClient?
    private let stagingDir: URL
    private var uploadTask: Task<Void, Never>?

    init() {
        if let server = AppGroup.storedServer(), let token = Keychain.get("token") {
            client = APIClient(baseURL: server, token: token)
        } else {
            client = nil
        }
        stagingDir = AppGroup.stagingURL.appendingPathComponent(UUID().uuidString, isDirectory: true)
        if let last = AppGroup.lastShareFolder() {
            folderId = last.id
            folderName = last.name
        }
    }

    var totalBytes: Int64 { files.reduce(0) { $0 + $1.size } }

    var progress: Double {
        let total = totalBytes
        return total > 0 ? min(1, Double(sentBytes) / Double(total)) : 0
    }

    func choose(folderId: String?, name: String) {
        self.folderId = folderId
        folderName = name
        AppGroup.setLastShareFolder(id: folderId, name: name)
    }

    // MARK: Ekleri hazırla

    func load(from providers: [NSItemProvider]) async {
        guard client != nil else {
            phase = .notLoggedIn
            return
        }
        try? FileManager.default.createDirectory(at: stagingDir, withIntermediateDirectories: true)
        var out: [StagedFile] = []
        for p in providers {
            if let f = try? await Self.stage(p, into: stagingDir) {
                out.append(f)
            } else {
                skipped += 1
            }
        }
        files = out
        phase = out.isEmpty ? .failed("Paylaşılan öğeler dosya olarak alınamadı.") : .ready
    }

    /// Ekin dosya temsilini (özgün biçimiyle) hazırlık klasörüne kopyalar.
    nonisolated static func stage(_ provider: NSItemProvider, into dir: URL) async throws -> StagedFile? {
        let types = provider.registeredTypeIdentifiers.compactMap(UTType.init)
        // Web bağlantısı ya da düz metin bağlantısı dosya değildir; dosyanın kendi türü tercih edilir.
        guard let type = types.first(where: { ($0.conforms(to: .data) || $0.conforms(to: .package)) && !$0.conforms(to: .url) })
        else { return nil }
        let suggested = provider.suggestedName
        return try await withCheckedThrowingContinuation { (cont: CheckedContinuation<StagedFile?, Error>) in
            _ = provider.loadFileRepresentation(forTypeIdentifier: type.identifier) { url, error in
                guard let url else {
                    cont.resume(throwing: error ?? CocoaError(.fileReadUnknown))
                    return
                }
                // Sağlanan dosya bu blok bitince silinir: hemen kopyalanır.
                let raw = suggested ?? url.lastPathComponent
                let name = ShareInbox.cleanName(raw, typeExtension: type.preferredFilenameExtension)
                let folder = dir.appendingPathComponent(UUID().uuidString, isDirectory: true)
                do {
                    try FileManager.default.createDirectory(at: folder, withIntermediateDirectories: true)
                    let dest = folder.appendingPathComponent(name)
                    try FileManager.default.copyItem(at: url, to: dest)
                    cont.resume(returning: StagedFile(url: dest, name: name, size: FileChunks.size(of: dest)))
                } catch {
                    cont.resume(throwing: error)
                }
            }
        }
    }

    // MARK: Yükle

    func save(onFinish: @escaping () -> Void) {
        guard let client, phase == .ready || isFailed else { return }
        phase = .uploading
        sentBytes = 0
        let target = folderId
        uploadTask = Task {
            var done: Int64 = 0
            var uploaded = 0
            for (i, f) in files.enumerated() {
                currentIndex = i
                let base = done
                do {
                    try await ShareUploader(client: client).upload(file: f.url, filename: f.name, parentId: target) { [weak self] sent in
                        self?.sentBytes = base + sent
                    }
                    done += f.size
                    sentBytes = done
                    uploaded += 1
                    try? FileManager.default.removeItem(at: f.url.deletingLastPathComponent())
                } catch is CancellationError {
                    return
                } catch let e as APIError {
                    if case .unreachable = e {
                        handOff(from: i)
                    } else if e.isRetryable {
                        handOff(from: i)
                    } else {
                        files = Array(files[i...])
                        phase = .failed(e.localizedDescription)
                    }
                    return
                } catch {
                    if (error as NSError).domain == NSURLErrorDomain {
                        handOff(from: i)
                    } else {
                        files = Array(files[i...])
                        phase = .failed(error.localizedDescription)
                    }
                    return
                }
            }
            cleanup()
            phase = .done(uploaded == 1 ? "\(folderName) klasörüne kaydedildi." : "\(uploaded) dosya \(folderName) klasörüne kaydedildi.")
            try? await Task.sleep(nanoseconds: 900_000_000)
            onFinish()
        }
    }

    private var isFailed: Bool {
        if case .failed = phase { return true }
        return false
    }

    /// Kalan dosyaları uygulamanın gelen kutusuna bırakır (uygulama açılınca yüklenir).
    private func handOff(from index: Int) {
        let remaining = Array(files[index...])
        guard let inbox = AppGroup.inbox else {
            files = remaining
            phase = .failed(ErrorText.unreachable)
            return
        }
        var moved = 0
        for f in remaining {
            if (try? inbox.add(file: f.url, filename: f.name, parentId: folderId)) != nil { moved += 1 }
        }
        cleanup()
        phase = .handedOff("\(ErrorText.unreachable)\n\(moved) dosya, OwnFiles uygulaması açıldığında \(folderName) klasörüne yüklenecek.")
    }

    func cancel() {
        uploadTask?.cancel()
        cleanup()
    }

    func cleanup() {
        try? FileManager.default.removeItem(at: stagingDir)
    }
}

/// Uzantı içi parçalı yükleme (sözleşme §4: POST uploads → PUT uploads/{id}?offset=N[&complete=1]).
/// Uzantı kısa ömürlü olduğundan ön plan URLSession'ı kullanılır; kesilirse dosya uygulamaya devredilir.
struct ShareUploader {
    let client: APIClient

    @discardableResult
    func upload(file: URL, filename: String, parentId: String?, progress: @escaping @MainActor (Int64) -> Void) async throws -> Node {
        let size = FileChunks.size(of: file)
        let sha = try await Task.detached(priority: .userInitiated) { try FileChunks.sha256(of: file) }.value
        let values = try? file.resourceValues(forKeys: [.creationDateKey, .contentModificationDateKey])
        let original = UploadDates.fileDate(created: values?.creationDate, modified: values?.contentModificationDate)
        let body = UploadStartBody(filename: filename, size: size, parentId: parentId, sha256: sha, onConflict: "keep_both",
                                   modifiedAt: original.map(ISODate.string))
        let start: UploadStart = try await client.send("POST", "uploads", body: body)
        if let complete = start.complete { return complete.node }
        guard let id = start.id else { throw APIError.invalidResponse }
        var received = start.received ?? 0
        let chunk = ChunkPlan.effectiveChunk(start.chunkSize)
        let part = FileManager.default.temporaryDirectory.appendingPathComponent(UUID().uuidString + ".part")
        defer { try? FileManager.default.removeItem(at: part) }

        while let range = ChunkPlan.next(size: size, received: received, chunk: chunk) {
            try Task.checkCancellation()
            try FileChunks.writeChunk(from: file, range: range, to: part)
            var req = client.authorized(client.url("uploads/\(id)", query: ChunkPlan.query(for: range, size: size)), method: "PUT")
            req.setValue("application/octet-stream", forHTTPHeaderField: "Content-Type")
            req.timeoutInterval = 300
            let data: Data
            let resp: URLResponse
            do {
                (data, resp) = try await URLSession.shared.upload(for: req, fromFile: part)
            } catch {
                throw APIError.wrap(transport: error)
            }
            do {
                let r: UploadProgressResponse = try APIClient.decode(data: data, response: resp)
                received = r.received
                await progress(received)
                if let complete = r.complete { return complete.node }
            } catch let e as APIError where e.code == "offset_mismatch" {
                if case let .server(_, _, _, got) = e, let got {
                    received = got
                } else {
                    let r: UploadProgressResponse = try await client.send("GET", "uploads/\(id)")
                    received = r.received
                }
            }
        }
        let done: UploadComplete = try await client.send("POST", "uploads/\(id)/complete", body: EmptyBody())
        return done.node
    }
}
