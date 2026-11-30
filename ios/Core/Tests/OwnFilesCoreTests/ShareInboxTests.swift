import XCTest
@testable import OwnFilesCore

final class ShareInboxTests: XCTestCase {
    private var dir: URL!

    override func setUpWithError() throws {
        dir = FileManager.default.temporaryDirectory.appendingPathComponent("of-inbox-\(UUID().uuidString)", isDirectory: true)
    }

    override func tearDownWithError() throws {
        try? FileManager.default.removeItem(at: dir)
    }

    private func tempFile(_ text: String) throws -> URL {
        let src = FileManager.default.temporaryDirectory.appendingPathComponent("of-src-\(UUID().uuidString).txt")
        try Data(text.utf8).write(to: src)
        return src
    }

    func testAddMovesFileAndListsPendingOldestFirst() throws {
        let inbox = ShareInbox(directory: dir)
        XCTAssertTrue(inbox.pending().isEmpty)
        let a = try tempFile("a")
        let b = try tempFile("b")
        let eb = try inbox.add(file: b, filename: "B.txt", parentId: "f1", now: Date(timeIntervalSince1970: 20))
        let ea = try inbox.add(file: a, filename: "A.txt", parentId: nil, now: Date(timeIntervalSince1970: 10))
        XCTAssertFalse(FileManager.default.fileExists(atPath: a.path), "kaynak taşınmalı")
        let p = inbox.pending()
        XCTAssertEqual(p.map(\.id), [ea.id, eb.id])
        XCTAssertEqual(p[1].parentId, "f1")
        XCTAssertNil(p[0].parentId)
        XCTAssertEqual(try String(contentsOf: inbox.fileURL(p[0]), encoding: .utf8), "a")
        XCTAssertEqual(inbox.fileURL(p[0]).pathExtension, "txt")
    }

    func testRemoveDeletesManifestAndFile() throws {
        let inbox = ShareInbox(directory: dir)
        let e = try inbox.add(file: try tempFile("x"), filename: "X.txt", parentId: nil)
        let file = inbox.fileURL(e)
        inbox.remove(e)
        XCTAssertTrue(inbox.pending().isEmpty)
        XCTAssertFalse(FileManager.default.fileExists(atPath: file.path))
    }

    func testEntryWithoutFileIsDropped() throws {
        let inbox = ShareInbox(directory: dir)
        let e = try inbox.add(file: try tempFile("x"), filename: "X.txt", parentId: nil)
        try FileManager.default.removeItem(at: inbox.fileURL(e))
        XCTAssertTrue(inbox.pending().isEmpty)
    }

    func testCleanName() {
        XCTAssertEqual(ShareInbox.cleanName("  Rapor.pdf ", typeExtension: "pdf"), "Rapor.pdf")
        XCTAssertEqual(ShareInbox.cleanName("Rapor", typeExtension: "pdf"), "Rapor.pdf")
        XCTAssertEqual(ShareInbox.cleanName("a/b\\c:d.txt", typeExtension: nil), "a-b-c-d.txt")
        XCTAssertEqual(ShareInbox.cleanName(nil, typeExtension: "jpeg"), "Dosya.jpeg")
        XCTAssertEqual(ShareInbox.cleanName("", typeExtension: nil), "Dosya")
        XCTAssertEqual(ShareInbox.cleanName("..", typeExtension: nil), "Dosya")
        XCTAssertEqual(ShareInbox.cleanName(String(repeating: "x", count: 300) + ".txt", typeExtension: nil).count, 255)
        XCTAssertTrue(ShareInbox.cleanName(String(repeating: "x", count: 300) + ".txt", typeExtension: nil).hasSuffix(".txt"))
    }
}

final class UploadJobChunkTests: XCTestCase {
    func testChunkSizePersistsAndOldJobsDecode() throws {
        var j = UploadJob(localName: "x", filename: "x.bin", size: 10, parentId: nil)
        XCTAssertNil(j.chunkSize)
        j.chunkSize = 1_000
        let back = try JSONDecoder().decode(UploadJob.self, from: JSONEncoder().encode(j))
        XCTAssertEqual(back.chunkSize, 1_000)

        // Önceki sürümün kaydettiği iş (chunkSize alanı yok) okunabilmeli.
        var obj = try JSONSerialization.jsonObject(with: JSONEncoder().encode(j)) as! [String: Any]
        obj.removeValue(forKey: "chunkSize")
        let old = try JSONDecoder().decode(UploadJob.self, from: JSONSerialization.data(withJSONObject: obj))
        XCTAssertNil(old.chunkSize)
        XCTAssertEqual(ChunkPlan.effectiveChunk(old.chunkSize), ChunkPlan.defaultChunkSize)
    }
}
