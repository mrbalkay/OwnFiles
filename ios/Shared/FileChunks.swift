import Foundation
import CryptoKit

/// Yükleme için dosya yardımcıları (uygulama ve paylaşım uzantısı ortak).
enum FileChunks {
    /// Dosyanın SHA-256 özeti (onaltılık), 4 MB'lık parçalarla okunur.
    static func sha256(of url: URL) throws -> String {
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

    /// `range` aralığını ayrı bir dosyaya yazar (parça dosyadan yüklenir; bellek dostu).
    static func writeChunk(from file: URL, range: Range<Int64>, to dest: URL) throws {
        let handle = try FileHandle(forReadingFrom: file)
        defer { try? handle.close() }
        try handle.seek(toOffset: UInt64(range.lowerBound))
        let data = try handle.read(upToCount: Int(range.upperBound - range.lowerBound)) ?? Data()
        try data.write(to: dest, options: .atomic)
    }

    static func size(of url: URL) -> Int64 {
        Int64((try? url.resourceValues(forKeys: [.fileSizeKey]).fileSize) ?? 0)
    }
}
