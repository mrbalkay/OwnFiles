import Foundation
import CryptoKit
import UIKit

/// Yükleme kuyruğu (M6): parçalı (50 MB) ve kaldığı yerden devam eden yükleme, ilerleme.
/// İşler ve yerel kopyalar Application Support/Uploads altında kalıcıdır; uygulama kapanıp açılınca sürer.
@MainActor
final class UploadManager: ObservableObject {
    static let shared = UploadManager()

    @Published private(set) var jobs: [UploadJob] = []
    /// Gönderilmekte olan parçadaki bayt (iş kimliği → bayt).
    @Published private(set) var inFlight: [String: Int64] = [:]
    @Published private(set) var isRunning = false
    @Published var lastError: String?

    private let root: URL
    private var filesDir: URL { root.appendingPathComponent("files", isDirectory: true) }
    private var chunksDir: URL { root.appendingPathComponent("chunks", isDirectory: true) }
    private var jobsURL: URL { root.appendingPathComponent("jobs.json") }
    private var runner: Task<Void, Never>?

    private init() {
        let support = FileManager.default.urls(for: .applicationSupportDirectory, in: .userDomainMask)[0]
        root = support.appendingPathComponent("Uploads", isDirectory: true)
        let fm = FileManager.default
        try? fm.createDirectory(at: root.appendingPathComponent("files"), withIntermediateDirectories: true)
        try? fm.createDirectory(at: root.appendingPathComponent("chunks"), withIntermediateDirectories: true)
        var values = URLResourceValues()
        values.isExcludedFromBackup = true
        var r = root
        try? r.setResourceValues(values)
        if let data = try? Data(contentsOf: root.appendingPathComponent("jobs.json")),
           let saved = try? JSONDecoder().decode([UploadJob].self, from: data) {
            // Bir günden eski tamamlanmışlar listeden düşer.
            let cutoff = Date().addingTimeInterval(-86_400)
            jobs = saved.filter { !($0.state == .done && $0.createdAt < cutoff) }
        }
    }

    var activeJobs: [UploadJob] { jobs.filter(\.isActive) }
    var hasVisibleJobs: Bool { !jobs.isEmpty }

    func progress(of job: UploadJob) -> Double {
        job.state == .done ? 1 : ChunkPlan.progress(size: job.size, received: job.received, inFlight: inFlight[job.id] ?? 0)
    }

    var totalProgress: Double {
        let active = jobs.filter { $0.isActive || $0.state == .done }
        let total = active.reduce(Int64(0)) { $0 + max($1.size, 1) }
        guard total > 0 else { return 1 }
        let sent = active.reduce(Int64(0)) { sum, j in
            sum + (j.state == .done ? max(j.size, 1) : min(j.size, j.received + (inFlight[j.id] ?? 0)))
        }
        return Double(sent) / Double(total)
    }

    // MARK: Kuyruğa ekleme

    /// Dosyayı (kopyalayarak ya da taşıyarak) kuyruğa ekler.
    func enqueue(file: URL, filename: String? = nil, parentId: String?, move: Bool = false) throws {
        let name = (filename?.isEmpty == false ? filename! : file.lastPathComponent)
        let localName = UUID().uuidString + "-" + (name as NSString).pathExtension
        let dest = filesDir.appendingPathComponent(localName)
        let fm = FileManager.default
        if move { try fm.moveItem(at: file, to: dest) } else { try fm.copyItem(at: file, to: dest) }
        let size = Int64((try? dest.resourceValues(forKeys: [.fileSizeKey]).fileSize) ?? 0)
        jobs.append(UploadJob(localName: localName, filename: name, size: size, parentId: parentId))
        save()
        resume()
    }

    func enqueue(data: Data, filename: String, parentId: String?) throws {
        let localName = UUID().uuidString + "-" + (filename as NSString).pathExtension
        try data.write(to: filesDir.appendingPathComponent(localName), options: .atomic)
        jobs.append(UploadJob(localName: localName, filename: filename, size: Int64(data.count), parentId: parentId))
        save()
        resume()
    }

    // MARK: Yönetim

    func retry(_ id: String) {
        update(id) { $0.state = .queued; $0.error = nil }
        resume()
    }

    func remove(_ id: String) {
        guard let job = jobs.first(where: { $0.id == id }) else { return }
        if job.state == .uploading { stopRunner() }
        try? FileManager.default.removeItem(at: filesDir.appendingPathComponent(job.localName))
        jobs.removeAll { $0.id == id }
        inFlight[id] = nil
        save()
        resume()
    }

    func clearFinished() {
        for j in jobs where j.state == .done || j.state == .failed {
            try? FileManager.default.removeItem(at: filesDir.appendingPathComponent(j.localName))
        }
        jobs.removeAll { $0.state == .done || $0.state == .failed }
        save()
    }

    func cancelAll() {
        stopRunner()
        BackgroundUploader.shared.cancelAll()
        for j in jobs { try? FileManager.default.removeItem(at: filesDir.appendingPathComponent(j.localName)) }
        jobs = []
        inFlight = [:]
        save()
    }

    /// Kuyruğu işlet (açılışta, ağ dönünce, yeni iş eklenince).
    func resume() {
        guard runner == nil, UploadQueue.nextJob(jobs) != nil, Session.shared.isLoggedIn else { return }
        isRunning = true
        lastError = nil
        beginBackgroundTime()
        let token = UUID()
        runToken = token
        runner = Task { [weak self] in
            await self?.runLoop()
            // İptal edilip yerine yenisi başlatıldıysa yenisinin durumuna dokunma.
            guard let self, self.runToken == token else { return }
            self.runner = nil
            self.isRunning = false
            self.endBackgroundTime()
        }
    }

    private var runToken: UUID?

    private func stopRunner() {
        runner?.cancel()
        runner = nil
        runToken = nil
        isRunning = false
        endBackgroundTime()
    }

    /// Uygulama arka plana geçince parçalar arasında kuyruğun sürmesi için kısa ek süre.
    private var backgroundTask: UIBackgroundTaskIdentifier = .invalid

    private func beginBackgroundTime() {
        guard backgroundTask == .invalid else { return }
        backgroundTask = UIApplication.shared.beginBackgroundTask(withName: "ownfiles-upload") { [weak self] in
            Task { @MainActor in self?.endBackgroundTime() }
        }
    }

    private func endBackgroundTime() {
        guard backgroundTask != .invalid else { return }
        UIApplication.shared.endBackgroundTask(backgroundTask)
        backgroundTask = .invalid
    }

    private func runLoop() async {
        while !Task.isCancelled, let job = UploadQueue.nextJob(jobs) {
            guard let client = Session.shared.client else { return }
            do {
                try await process(job, client: client)
            } catch is CancellationError {
                return
            } catch let e as APIError {
                if case .unreachable = e { lastError = e.localizedDescription; return } // sonra yeniden denenir
                if case .unauthorized = e { return }
                if e.isRetryable { lastError = e.localizedDescription; return }
                fail(job.id, e.localizedDescription)
            } catch {
                if (error as NSError).domain == NSURLErrorDomain {
                    if (error as NSError).code == NSURLErrorCancelled { return }
                    lastError = ErrorText.unreachable
                    return
                }
                fail(job.id, error.localizedDescription)
            }
        }
    }

    private func process(_ job: UploadJob, client: APIClient) async throws {
        let file = filesDir.appendingPathComponent(job.localName)
        guard FileManager.default.fileExists(atPath: file.path) else {
            fail(job.id, "Yerel kopya bulunamadı.")
            return
        }
        update(job.id) { $0.state = .uploading }
        var uploadId = job.uploadId
        var received = job.received
        var chunk = ChunkPlan.defaultChunkSize

        if let id = uploadId {
            // Kaldığı yerden: sunucudaki bayt sayısını öğren.
            do {
                let r: UploadProgressResponse = try await client.send("GET", "uploads/\(id)")
                received = r.received
            } catch let e as APIError where e.status == 404 {
                uploadId = nil // süresi dolmuş (48 saat): baştan
                received = 0
            }
        }

        if uploadId == nil {
            let sha = try await Task.detached(priority: .utility) { try Self.sha256(of: file) }.value
            let body = UploadStartBody(filename: job.filename, size: job.size, parentId: job.parentId, sha256: sha, onConflict: "keep_both")
            let start: UploadStart = try await client.send("POST", "uploads", body: body)
            if let complete = start.complete {
                finish(job.id, node: complete.node)
                return
            }
            guard let id = start.id else { throw APIError.invalidResponse }
            uploadId = id
            received = start.received ?? 0
            chunk = ChunkPlan.effectiveChunk(start.chunkSize)
            update(job.id) { $0.uploadId = id; $0.received = received }
        }
        guard let uploadId else { throw APIError.invalidResponse }
        update(job.id) { $0.received = received }

        while let range = ChunkPlan.next(size: job.size, received: received, chunk: chunk) {
            try Task.checkCancellation()
            let part = chunksDir.appendingPathComponent("\(job.id).part")
            try Self.writeChunk(from: file, range: range, to: part)
            defer { try? FileManager.default.removeItem(at: part) }
            var req = client.authorized(client.url("uploads/\(uploadId)", query: ChunkPlan.query(for: range, size: job.size)), method: "PUT")
            req.setValue("application/octet-stream", forHTTPHeaderField: "Content-Type")
            req.timeoutInterval = 300
            let jobId = job.id
            let (data, resp) = try await BackgroundUploader.shared.upload(req, fromFile: part) { sent in
                Task { @MainActor in UploadManager.shared.inFlight[jobId] = sent }
            }
            inFlight[job.id] = nil
            do {
                let r: UploadProgressResponse = try APIClient.decode(data: data, response: resp)
                received = r.received
                update(job.id) { $0.received = received }
                if let complete = r.complete {
                    finish(job.id, node: complete.node)
                    return
                }
            } catch let e as APIError where e.code == "offset_mismatch" {
                if case let .server(_, _, _, got) = e, let got { received = got } else {
                    let r: UploadProgressResponse = try await client.send("GET", "uploads/\(uploadId)")
                    received = r.received
                }
                update(job.id) { $0.received = received }
            }
        }
        // Tüm bayt gönderildi ama tamamlanmadıysa (ör. boş dosya ya da önceki çalıştırmada kesilen son parça).
        let done: UploadComplete = try await client.send("POST", "uploads/\(uploadId)/complete", body: EmptyBody())
        finish(job.id, node: done.node)
    }

    private func finish(_ id: String, node: Node) {
        if let job = jobs.first(where: { $0.id == id }) {
            try? FileManager.default.removeItem(at: filesDir.appendingPathComponent(job.localName))
        }
        inFlight[id] = nil
        update(id) {
            $0.state = .done
            $0.received = $0.size
            $0.resultNodeId = node.id
            $0.error = nil
        }
        notifyChanged()
    }

    private func fail(_ id: String, _ message: String) {
        inFlight[id] = nil
        update(id) { $0.state = .failed; $0.error = message }
    }

    private func update(_ id: String, _ change: (inout UploadJob) -> Void) {
        guard let i = jobs.firstIndex(where: { $0.id == id }) else { return }
        change(&jobs[i])
        save()
    }

    private func save() {
        if let data = try? JSONEncoder().encode(jobs) { try? data.write(to: jobsURL, options: .atomic) }
    }

    // MARK: Dosya yardımcıları

    nonisolated static func sha256(of url: URL) throws -> String {
        let handle = try FileHandle(forReadingFrom: url)
        defer { try? handle.close() }
        var hasher = SHA256()
        while true {
            let chunk = try handle.read(upToCount: 4 * 1024 * 1024) ?? Data()
            if chunk.isEmpty { break }
            hasher.update(data: chunk)
        }
        return hasher.finalize().map { String(format: "%02x", $0) }.joined()
    }

    nonisolated static func writeChunk(from file: URL, range: Range<Int64>, to dest: URL) throws {
        let handle = try FileHandle(forReadingFrom: file)
        defer { try? handle.close() }
        try handle.seek(toOffset: UInt64(range.lowerBound))
        let data = try handle.read(upToCount: Int(range.upperBound - range.lowerBound)) ?? Data()
        try data.write(to: dest, options: .atomic)
    }
}
