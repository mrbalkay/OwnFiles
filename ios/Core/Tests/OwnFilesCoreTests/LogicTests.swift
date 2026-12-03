import XCTest
@testable import OwnFilesCore

final class ChunkPlanTests: XCTestCase {
    let mb: Int64 = 1_048_576

    func testRangesSplitAt50MB() {
        let size = 120 * mb
        let r = ChunkPlan.ranges(size: size)
        XCTAssertEqual(r.count, 3)
        XCTAssertEqual(r[0], 0..<52_428_800)
        XCTAssertEqual(r[1], 52_428_800..<104_857_600)
        XCTAssertEqual(r[2], 104_857_600..<size)
    }

    func testRangesEdgeCases() {
        XCTAssertTrue(ChunkPlan.ranges(size: 0).isEmpty)
        XCTAssertEqual(ChunkPlan.ranges(size: 10), [0..<10])
        XCTAssertEqual(ChunkPlan.ranges(size: 52_428_800), [0..<52_428_800])
        XCTAssertEqual(ChunkPlan.ranges(size: 52_428_801).count, 2)
        XCTAssertTrue(ChunkPlan.ranges(size: 10, from: 10).isEmpty)
    }

    func testResumeFromReceived() {
        XCTAssertEqual(ChunkPlan.next(size: 120 * mb, received: 52_428_800), 52_428_800..<104_857_600)
        XCTAssertEqual(ChunkPlan.next(size: 100, received: 40, chunk: 50), 40..<90)
        XCTAssertNil(ChunkPlan.next(size: 100, received: 100))
    }

    func testQueryMarksLastChunkComplete() {
        XCTAssertEqual(ChunkPlan.query(for: 0..<50, size: 100), ["offset": "0"])
        XCTAssertEqual(ChunkPlan.query(for: 50..<100, size: 100), ["offset": "50", "complete": "1"])
    }

    func testEffectiveChunk() {
        XCTAssertEqual(ChunkPlan.effectiveChunk(nil), 52_428_800)
        XCTAssertEqual(ChunkPlan.effectiveChunk(0), 52_428_800)
        XCTAssertEqual(ChunkPlan.effectiveChunk(1_000), 1_000)
        XCTAssertEqual(ChunkPlan.effectiveChunk(200 * mb), 52_428_800)
    }

    func testProgress() {
        XCTAssertEqual(ChunkPlan.progress(size: 100, received: 50), 0.5, accuracy: 0.0001)
        XCTAssertEqual(ChunkPlan.progress(size: 100, received: 50, inFlight: 25), 0.75, accuracy: 0.0001)
        XCTAssertEqual(ChunkPlan.progress(size: 0, received: 0), 1)
        XCTAssertEqual(ChunkPlan.progress(size: 100, received: 150), 1)
    }

    func testUploadQueuePicksInterruptedFirstThenOldest() {
        var a = UploadJob(localName: "a", filename: "a", size: 10, parentId: nil, createdAt: Date(timeIntervalSince1970: 10))
        let b = UploadJob(localName: "b", filename: "b", size: 10, parentId: nil, createdAt: Date(timeIntervalSince1970: 5))
        XCTAssertEqual(UploadQueue.nextJob([a, b])?.filename, "b")
        a.state = .uploading
        XCTAssertEqual(UploadQueue.nextJob([a, b])?.filename, "a")
        a.state = .done
        var bb = b
        bb.state = .failed
        XCTAssertNil(UploadQueue.nextJob([a, bb]))
    }

    func testUploadJobCodableRoundTripAndProgress() throws {
        var j = UploadJob(localName: "x.part", filename: "Rapor.pdf", size: 200, parentId: "p")
        j.uploadId = "u1"
        j.received = 50
        j.state = .uploading
        let back = try JSONDecoder().decode(UploadJob.self, from: JSONEncoder().encode(j))
        XCTAssertEqual(back, j)
        XCTAssertEqual(back.progress, 0.25, accuracy: 0.0001)
        var done = UploadJob(localName: "y", filename: "y", size: 100, parentId: nil)
        done.state = .done
        XCTAssertEqual(UploadQueue.totalProgress([back, done]), (50.0 + 100) / 300, accuracy: 0.0001)
    }
}

final class FormattingTests: XCTestCase {
    func testBytes() {
        XCTAssertEqual(ByteFormat.string(0), "0 B")
        XCTAssertEqual(ByteFormat.string(512), "512 B")
        XCTAssertEqual(ByteFormat.string(1024), "1 KB")
        XCTAssertEqual(ByteFormat.string(1536), "1,5 KB")
        XCTAssertEqual(ByteFormat.string(52_428_800), "50 MB")
        XCTAssertEqual(ByteFormat.string(1_288_490_189), "1,2 GB")
        XCTAssertEqual(ByteFormat.string(10_239), "10 KB")
    }

    func testUsage() {
        XCTAssertEqual(ByteFormat.usage(used: 1024, quota: 10_737_418_240), "1 KB / 10 GB")
        XCTAssertEqual(ByteFormat.usage(used: 1024, quota: nil), "1 KB kullanılıyor")
        XCTAssertNil(ByteFormat.fraction(used: 1, quota: nil))
        XCTAssertEqual(ByteFormat.fraction(used: 50, quota: 100)!, 0.5, accuracy: 0.0001)
    }

    func testISODate() {
        let d = ISODate.parse("2026-11-30T10:00:00Z")
        XCTAssertNotNil(d)
        XCTAssertEqual(ISODate.string(d!), "2026-11-30T10:00:00Z")
        XCTAssertNil(ISODate.parse("dün"))
    }

    func testDateTextTurkish() {
        let tz = TimeZone(identifier: "Europe/Istanbul")!
        let now = ISODate.parse("2026-11-30T12:00:00Z")!
        XCTAssertEqual(DateText.short(iso: "2026-11-30T08:05:00Z", now: now, timeZone: tz), "11:05")
        XCTAssertEqual(DateText.short(iso: "2026-11-29T08:05:00Z", now: now, timeZone: tz), "Dün 11:05")
        XCTAssertEqual(DateText.short(iso: "2026-03-12T08:05:00Z", now: now, timeZone: tz), "12 Mar")
        XCTAssertEqual(DateText.short(iso: "2025-08-02T08:05:00Z", now: now, timeZone: tz), "2 Ağu 2025")
        XCTAssertEqual(DateText.long(iso: "2026-11-30T08:05:00Z", timeZone: tz), "30 Kasım 2026 11:05")
        XCTAssertEqual(DateText.short(iso: nil), "")
    }

    func testFileKind() {
        XCTAssertEqual(FileKind.of(name: "a.PDF", mime: nil), .pdf)
        XCTAssertEqual(FileKind.of(name: "Rapor.docx", mime: "application/octet-stream"), .document)
        XCTAssertEqual(FileKind.of(name: "Bütçe.xlsx", mime: nil), .spreadsheet)
        XCTAssertEqual(FileKind.of(name: "IMG_1.HEIC", mime: "image/heic"), .image)
        XCTAssertEqual(FileKind.of(name: "noext", mime: "video/mp4"), .video)
        XCTAssertEqual(FileKind.of(name: "noext", mime: nil), .other)
        XCTAssertEqual(FileKind.of(name: "a.zip", mime: nil).symbol, "doc.zipper")
    }

    func testNameRules() {
        XCTAssertNil(NameRules.problem("Tatil 2026"))
        XCTAssertNotNil(NameRules.problem(""))
        XCTAssertNotNil(NameRules.problem(".."))
        XCTAssertNotNil(NameRules.problem("a/b"))
        XCTAssertNotNil(NameRules.problem("ad."))
        XCTAssertNotNil(NameRules.problem("CON"))
        XCTAssertNotNil(NameRules.problem("com1.txt"))
        XCTAssertNil(NameRules.problem("console.txt"))
        XCTAssertNotNil(NameRules.problem(String(repeating: "ş", count: 200)))
    }

    func testServerAddress() {
        XCTAssertEqual(ServerAddress.normalize(" makine.tailnet.ts.net:8444/ ")?.absoluteString, "https://makine.tailnet.ts.net:8444")
        XCTAssertEqual(ServerAddress.normalize("http://10.0.0.2:8092")?.absoluteString, "http://10.0.0.2:8092")
        XCTAssertNil(ServerAddress.normalize("   "))
        XCTAssertEqual(ServerAddress.normalize(ServerAddress.placeholder.replacingOccurrences(of: "<", with: "").replacingOccurrences(of: ">", with: ""))?.port, 8444)
        let base = URL(string: "https://h.ts.net:8444")!
        XCTAssertEqual(ServerAddress.apiURL(base: base, path: "nodes", query: ["parent": "root", "dir": "asc"])?.absoluteString,
                       "https://h.ts.net:8444/api/v1/nodes?dir=asc&parent=root")
        XCTAssertEqual(ServerAddress.apiURL(base: base, path: "search", query: ["q": "a+b ç"])?.absoluteString,
                       "https://h.ts.net:8444/api/v1/search?q=a%2Bb%20%C3%A7")
    }

    func testErrorText() {
        XCTAssertEqual(ErrorText.unreachable, "Sunucuya ulaşılamıyor — Tailscale bağlı mı?")
        XCTAssertEqual(ErrorText.forCode("name_exists"), "Bu klasörde aynı adda bir öğe var.")
        XCTAssertEqual(ErrorText.forCode("weird", fallback: "Sunucunun mesajı"), "Sunucunun mesajı")
        XCTAssertEqual(ErrorText.forCode("validation_failed", fallback: "password_too_short"), "Parola en az 6 karakter olmalı.")
        XCTAssertEqual(ErrorText.forCode("validation_failed", fallback: "some_unknown_code"), "Geçersiz değer.")
        XCTAssertEqual(ErrorText.forCode("download_disabled", fallback: "Bu bağlantıda indirme kapalı."), "Bu bağlantıda indirme kapalı.")
        XCTAssertEqual(ErrorText.forCode("weird_code", fallback: "weird_code"), "Sunucu hatası.")
        XCTAssertTrue(ErrorText.isUnreachable(urlErrorCode: -1004))
        XCTAssertFalse(ErrorText.isUnreachable(urlErrorCode: -999))
    }
}

final class SortingTests: XCTestCase {
    func node(_ name: String, kind: String = "file", size: Int64 = 0, updated: String = "2026-11-30T10:00:00Z", id: String? = nil) -> Node {
        Node(id: id ?? name, kind: kind, name: name, size: size, updatedAt: updated)
    }

    func testFoldersFirstAndNaturalTurkishOrder() {
        let nodes = [node("dosya 10"), node("Zeytin", kind: "folder"), node("dosya 2"), node("Çanta"), node("ağaç", kind: "folder")]
        let names = NodeSorter.sorted(nodes, by: .default).map(\.name)
        XCTAssertEqual(names, ["ağaç", "Zeytin", "Çanta", "dosya 2", "dosya 10"])
    }

    func testCaseInsensitive() {
        XCTAssertEqual(NodeSorter.compareNames("abc", "ABC"), .orderedSame)
        XCTAssertEqual(NodeSorter.compareNames("a2", "a10"), .orderedAscending)
    }

    func testSizeAndUpdatedDescending() {
        let nodes = [node("a", size: 5, updated: "2026-11-01T00:00:00Z"), node("b", size: 50, updated: "2026-11-30T00:00:00Z"),
                     node("c", size: 20, updated: "2026-11-15T00:00:00Z"), node("K", kind: "folder", size: 0)]
        XCTAssertEqual(NodeSorter.sorted(nodes, by: SortOrder(key: .size, ascending: false)).map(\.name), ["K", "b", "c", "a"])
        XCTAssertEqual(NodeSorter.sorted(nodes, by: SortOrder(key: .date, ascending: false)).map(\.name), ["K", "b", "c", "a"])
        XCTAssertEqual(NodeSorter.sorted(nodes, by: SortOrder(key: .size, ascending: true)).map(\.name), ["K", "a", "c", "b"])
    }

    func testTiesAreStable() {
        let nodes = [node("b", size: 1, id: "2"), node("a", size: 1, id: "1")]
        XCTAssertEqual(NodeSorter.sorted(nodes, by: SortOrder(key: .size, ascending: false)).map(\.name), ["a", "b"])
    }

    func testToggleAndQuery() {
        let o = SortOrder.default
        XCTAssertEqual(o.toggled(.name), SortOrder(key: .name, ascending: false))
        XCTAssertEqual(o.toggled(.size), SortOrder(key: .size, ascending: false))
        XCTAssertEqual(SortOrder(key: .date, ascending: false).query, ["sort": "date", "dir": "desc"])
    }

    func testSearchFilterQuery() {
        var f = SearchFilter()
        XCTAssertTrue(f.isEmpty)
        XCTAssertEqual(f.query, [:])
        f.text = "  kira  "
        f.type = .pdf
        f.modified = .d7
        f.owner = .others
        f.starredOnly = true
        f.inFolder = "f1"
        XCTAssertEqual(f.query, ["q": "kira", "type": "pdf", "modified": "7d", "owner": "others", "starred": "1", "in": "f1"])
        f = SearchFilter(text: String(repeating: "a", count: 300))
        XCTAssertEqual(f.query["q"]?.count, 200)
    }
}

final class OfflineIndexTests: XCTestCase {
    func node(_ id: String, version: Int = 1, size: Int64 = 10, name: String = "a.pdf", trashed: String? = nil) -> Node {
        Node(id: id, kind: "file", name: name, size: size, trashedAt: trashed, version: version)
    }

    func testRecordAndNeedsUpdate() {
        var idx = OfflineIndex()
        let n = node("1")
        XCTAssertFalse(idx.contains("1"))
        XCTAssertFalse(idx.needsUpdate(n), "dizinde olmayan güncellenmez")
        idx.record(n)
        XCTAssertTrue(idx.contains("1"))
        XCTAssertFalse(idx.needsUpdate(n))
        XCTAssertTrue(idx.needsUpdate(node("1", version: 2)))
        XCTAssertTrue(idx.needsUpdate(node("1", name: "b.pdf")))
        XCTAssertEqual(idx.entry("1")?.relativePath, "1/a.pdf")
        XCTAssertEqual(idx.totalBytes, 10)
        idx.remove("1")
        XCTAssertFalse(idx.contains("1"))
    }

    func testRefreshPlan() {
        var idx = OfflineIndex()
        idx.record(node("1"))
        idx.record(node("2"))
        idx.record(node("3"))
        let plan = idx.refreshPlan(current: [node("1", version: 5), node("2", trashed: "2026-11-30T10:00:00Z"), node("9")], missing: ["3", "8"])
        XCTAssertEqual(plan.update.map(\.id), ["1"])
        XCTAssertEqual(plan.remove, ["2", "3"])
    }

    func testRelativePathIsSafe() {
        XCTAssertEqual(OfflineIndex.relativePath(nodeId: "x", name: "../a/b"), "x/.._a_b")
        XCTAssertEqual(OfflineIndex.relativePath(nodeId: "x", name: ".."), "x/dosya")
    }

    func testPersistence() throws {
        let dir = FileManager.default.temporaryDirectory.appendingPathComponent("of-test-\(UUID().uuidString)")
        defer { try? FileManager.default.removeItem(at: dir) }
        let url = dir.appendingPathComponent("offline.json")
        XCTAssertEqual(OfflineIndex.load(from: url), OfflineIndex())
        var idx = OfflineIndex()
        idx.record(node("1"), at: Date(timeIntervalSince1970: 1_000_000))
        try idx.save(to: url)
        XCTAssertEqual(OfflineIndex.load(from: url), idx)
    }
}

final class StorageChartTests: XCTestCase {
    private func usage(_ json: String) throws -> UsageResponse {
        try JSONDecoder().decode(UsageResponse.self, from: Data(json.utf8))
    }

    func testQuotaBasis() throws {
        let m = StorageChartModel(try usage(#"{"used_bytes":80,"quota_bytes":100,"trash_bytes":5,"versions_bytes":15}"#))
        XCTAssertEqual(m.basis, .quota)
        XCTAssertEqual(m.free, 20)
        XCTAssertEqual(m.segments.map(\.bytes), [60, 15, 5])
        XCTAssertEqual(m.fraction!, 0.8, accuracy: 0.0001)
        XCTAssertFalse(m.isWarning)
    }

    func testAdminDiskBasisAddsOtherData() throws {
        let m = StorageChartModel(try usage(#"{"used_bytes":100,"quota_bytes":null,"trash_bytes":0,"versions_bytes":0,"disk":{"total_bytes":1000,"free_bytes":600}}"#))
        XCTAssertEqual(m.basis, .disk)
        XCTAssertEqual(m.capacity, 1000)
        XCTAssertEqual(m.free, 600)
        XCTAssertEqual(m.segments.last?.kind, .other)
        XCTAssertEqual(m.segments.last?.bytes, 300)
        XCTAssertEqual(m.visibleSegments.map(\.kind), [.files, .other])
    }

    func testNoQuotaNoDisk() throws {
        let m = StorageChartModel(try usage(#"{"used_bytes":10,"quota_bytes":null,"trash_bytes":1,"versions_bytes":2}"#))
        XCTAssertEqual(m.basis, .none)
        XCTAssertNil(m.free)
        XCTAssertNil(m.fraction)
        XCTAssertNil(m.disk)
    }

    func testWarningAtNinetyPercent() throws {
        XCTAssertTrue(StorageChartModel(try usage(#"{"used_bytes":95,"quota_bytes":100}"#)).isWarning)
    }
}
