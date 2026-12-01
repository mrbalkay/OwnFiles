import Foundation

/// Parçalı yükleme planı (sözleşme: PUT uploads/{id}?offset=N, parça ≤ 50 MB).
enum ChunkPlan {
    /// Sunucunun parça boyutu (POST uploads yanıtındaki chunk_size; varsayılan 50 MB).
    static let defaultChunkSize: Int64 = 52_428_800

    /// `from` baytından başlayarak dosyayı en fazla `chunk` baytlık aralıklara böler.
    static func ranges(size: Int64, chunk: Int64 = defaultChunkSize, from: Int64 = 0) -> [Range<Int64>] {
        guard size > 0, chunk > 0, from < size else { return [] }
        var out: [Range<Int64>] = []
        var start = max(0, from)
        while start < size {
            let end = min(size, start + chunk)
            out.append(start..<end)
            start = end
        }
        return out
    }

    /// Sunucuda `received` bayt varken gönderilecek sıradaki parça; bitti ise nil.
    static func next(size: Int64, received: Int64, chunk: Int64 = defaultChunkSize) -> Range<Int64>? {
        ranges(size: size, chunk: chunk, from: received).first
    }

    /// Sunucunun bildirdiği parça boyutu geçersizse varsayılana döner (0, negatif ya da 50 MB'tan büyük).
    static func effectiveChunk(_ serverValue: Int64?) -> Int64 {
        guard let v = serverValue, v > 0, v <= defaultChunkSize else { return defaultChunkSize }
        return v
    }

    /// PUT isteğinin sorgu parametreleri: son parçada complete=1.
    static func query(for range: Range<Int64>, size: Int64) -> [String: String] {
        var q = ["offset": String(range.lowerBound)]
        if range.upperBound >= size { q["complete"] = "1" }
        return q
    }

    /// 0...1 ilerleme (tamamlanan bayt + gönderilmekte olan parçadaki bayt).
    static func progress(size: Int64, received: Int64, inFlight: Int64 = 0) -> Double {
        guard size > 0 else { return 1 }
        return min(1, max(0, Double(received + inFlight) / Double(size)))
    }
}

/// Kalıcı yükleme işi (uygulama kapansa da kaldığı yerden devam eder).
struct UploadJob: Codable, Identifiable, Hashable {
    enum State: String, Codable {
        case queued, uploading, done, failed
    }

    let id: String
    /// Uygulamanın yükleme klasöründeki yerel kopyanın dosya adı.
    let localName: String
    let filename: String
    let size: Int64
    let parentId: String?
    var uploadId: String?
    /// Sunucunun bu oturum için bildirdiği parça boyutu (uygulama yeniden açılınca da aynı boyutla sürer).
    var chunkSize: Int64?
    var received: Int64
    var state: State
    var error: String?
    var resultNodeId: String?
    var createdAt: Date
    /// Dosyanın özgün tarihi (PHAsset creationDate ya da dosyanın tarihi); yoksa sunucu dosyanın içine bakar.
    var modifiedAt: Date?

    init(id: String = UUID().uuidString, localName: String, filename: String, size: Int64, parentId: String?,
         createdAt: Date = Date(), modifiedAt: Date? = nil) {
        self.id = id
        self.localName = localName
        self.filename = filename
        self.size = size
        self.parentId = parentId
        self.uploadId = nil
        self.chunkSize = nil
        self.received = 0
        self.state = .queued
        self.error = nil
        self.resultNodeId = nil
        self.createdAt = createdAt
        self.modifiedAt = modifiedAt
    }

    var modifiedAtISO: String? { modifiedAt.map(ISODate.string) }

    var progress: Double { state == .done ? 1 : ChunkPlan.progress(size: size, received: received) }
    var isActive: Bool { state == .queued || state == .uploading }
}

/// Yükleme kuyruğunun saf mantığı (dosya ve ağ işlemleri uygulamadadır).
enum UploadQueue {
    /// Sıradaki iş: önce yarıda kalmış (uploading), sonra en eski bekleyen.
    static func nextJob(_ jobs: [UploadJob]) -> UploadJob? {
        if let j = jobs.first(where: { $0.state == .uploading }) { return j }
        return jobs.filter { $0.state == .queued }.sorted { $0.createdAt < $1.createdAt }.first
    }

    /// Toplam ilerleme (yalnız etkin ve bu oturumda biten işler).
    static func totalProgress(_ jobs: [UploadJob]) -> Double {
        let total = jobs.reduce(Int64(0)) { $0 + max($1.size, 1) }
        guard total > 0 else { return 1 }
        let done = jobs.reduce(Int64(0)) { $0 + ($1.state == .done ? max($1.size, 1) : min($1.received, $1.size)) }
        return Double(done) / Double(total)
    }
}
