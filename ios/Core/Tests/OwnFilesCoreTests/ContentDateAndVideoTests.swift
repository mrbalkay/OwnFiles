import XCTest
@testable import OwnFilesCore

/// Dosyanın kendi tarihi (ARCHITECTURE §3.1), klasörler-önce bölümleri, yüklemede modified_at ve hızlı video uçları.
final class ContentDateTests: XCTestCase {
    func decode<T: Decodable>(_ type: T.Type, _ json: String) throws -> T {
        try JSONDecoder().decode(T.self, from: Data(json.utf8))
    }

    func testNodeDecodesDateAndSource() throws {
        let n = try decode(Node.self, """
        {"id":"a","parent_id":null,"kind":"file","name":"IMG_1.HEIC","size":10,"mime":"image/heic","is_starred":false,
         "trashed_at":null,"created_at":"2026-11-30T10:00:00Z","updated_at":"2026-11-30T10:00:00Z","version":1,
         "has_preview":true,"date":"2022-03-08T15:48:25Z","date_source":"exif"}
        """)
        XCTAssertEqual(n.date, "2022-03-08T15:48:25Z")
        XCTAssertEqual(n.dateSource, .exif)
        XCTAssertEqual(n.contentDate, ISODate.parse("2022-03-08T15:48:25Z"))
        XCTAssertEqual(n.dateISO, "2022-03-08T15:48:25Z")
    }

    func testOldServerFallsBackToCreatedAt() throws {
        let n = try decode(Node.self, """
        {"id":"a","parent_id":null,"kind":"file","name":"x.txt","size":1,"mime":null,"is_starred":false,"trashed_at":null,
         "created_at":"2026-01-02T03:04:05Z","updated_at":"2026-11-30T10:00:00Z","version":1,"has_preview":false}
        """)
        XCTAssertNil(n.date)
        XCTAssertNil(n.dateSource)
        XCTAssertEqual(n.dateISO, "2026-01-02T03:04:05Z")
        XCTAssertEqual(n.contentDate, ISODate.parse("2026-01-02T03:04:05Z"))
    }

    func testUnknownDateSourceIsNil() throws {
        let n = try decode(Node.self, #"{"id":"a","kind":"file","name":"x","date":"2022-03-08T15:48:25Z","date_source":"martian"}"#)
        XCTAssertNil(n.dateSource)
        XCTAssertNotNil(n.contentDate)
    }

    func testDateSourceTitles() {
        XCTAssertEqual(DateSource.exif.title, "Fotoğrafın çekildiği tarih")
        XCTAssertEqual(DateSource.video.title, "Videonun kaydedildiği tarih")
        XCTAssertEqual(DateSource.upload.title, "Yükleme tarihi")
        for s in DateSource.allCases { XCTAssertFalse(s.title.isEmpty) }
    }

    func node(_ name: String, kind: String = "file", date: String?, created: String = "2020-01-01T00:00:00Z") -> Node {
        Node(id: name, kind: kind, name: name, createdAt: created, updatedAt: "2026-11-30T10:00:00Z", date: date)
    }

    func testSortByContentDate() {
        let nodes = [node("a", date: "2022-03-08T15:48:25Z"), node("b", date: "2024-01-01T00:00:00Z"),
                     node("c", date: nil, created: "2023-06-01T00:00:00Z"), node("K", kind: "folder", date: nil)]
        let desc = NodeSorter.sorted(nodes, by: SortOrder(key: .date, ascending: false)).map(\.name)
        XCTAssertEqual(desc, ["K", "b", "c", "a"])
        let asc = NodeSorter.sorted(nodes, by: SortOrder(key: .date, ascending: true)).map(\.name)
        XCTAssertEqual(asc, ["K", "a", "c", "b"])
    }

    func testSortWithFractionalSecondsComparesAsDates() {
        let nodes = [node("a", date: "2022-03-08T15:48:25.900Z"), node("b", date: "2022-03-08T15:48:26Z")]
        XCTAssertEqual(NodeSorter.sorted(nodes, by: SortOrder(key: .date, ascending: false)).map(\.name), ["b", "a"])
    }

    func testSortKeysAndLegacyStoredValue() {
        XCTAssertEqual(SortKey.allCases, [.name, .date, .size])
        XCTAssertEqual(SortKey.date.title, "Tarih")
        XCTAssertEqual(SortKey.stored("updated"), .date, "eski 'Değiştirilme' tercihi Tarih olur")
        XCTAssertEqual(SortKey.stored("size"), .size)
        XCTAssertEqual(SortKey.stored("bogus"), .name)
        XCTAssertEqual(SortOrder(key: .date, ascending: false).query, ["sort": "date", "dir": "desc"])
        XCTAssertFalse(SortKey.date.defaultAscending)
    }

    func testSectionsSplitFoldersAndFiles() {
        let nodes = [node("b.txt", date: nil), node("Z", kind: "folder", date: nil), node("s", kind: "shortcut", date: nil),
                     node("A", kind: "folder", date: nil)]
        let s = NodeSections(nodes)
        XCTAssertEqual(s.folders.map(\.name), ["Z", "A"], "sıra korunur")
        XCTAssertEqual(s.files.map(\.name), ["b.txt", "s"], "kısayollar dosyalarla")
        XCTAssertFalse(s.isEmpty)
        XCTAssertTrue(NodeSections([]).isEmpty)
    }

    func testRowSubtitle() {
        let now = ISODate.parse("2026-11-30T12:00:00Z")!
        let tz = TimeZone(identifier: "Europe/Istanbul")!
        let n = Node(id: "a", kind: "file", name: "a.jpg", size: 2048, createdAt: "2026-11-30T10:00:00Z", date: "2022-03-08T15:48:25Z")
        XCTAssertEqual(NodeText.subtitle(n, now: now, timeZone: tz), "8 Mar 2022 · 2 KB")
        let f = Node(id: "f", kind: "folder", name: "Tatil", createdAt: "2026-11-30T10:00:00Z", date: "2026-11-30T10:00:00Z")
        XCTAssertEqual(NodeText.subtitle(f, now: now, timeZone: tz), "13:00")
    }
}

final class UploadModifiedAtTests: XCTestCase {
    func testUploadStartSendsModifiedAtWhenPresent() throws {
        let body = UploadStartBody(filename: "a.jpg", size: 5, parentId: nil, sha256: nil, onConflict: "keep_both",
                                   modifiedAt: "2022-03-08T15:48:25Z")
        let o = try JSONSerialization.jsonObject(with: JSONEncoder().encode(body)) as! [String: Any]
        XCTAssertEqual(o["modified_at"] as? String, "2022-03-08T15:48:25Z")
        let plain = try JSONSerialization.jsonObject(with: JSONEncoder().encode(
            UploadStartBody(filename: "a.jpg", size: 5, parentId: nil, sha256: nil, onConflict: nil))) as! [String: Any]
        XCTAssertNil(plain["modified_at"])
    }

    func testUploadJobKeepsModifiedAtAndDecodesOldJobs() throws {
        let d = ISODate.parse("2022-03-08T15:48:25Z")!
        let job = UploadJob(localName: "x", filename: "a.jpg", size: 1, parentId: nil, modifiedAt: d)
        let back = try JSONDecoder().decode(UploadJob.self, from: JSONEncoder().encode(job))
        XCTAssertEqual(back.modifiedAt, d)
        XCTAssertEqual(back.modifiedAtISO, "2022-03-08T15:48:25Z")

        // Eski sürümün kaydettiği iş (modifiedAt yok) çözülebilmeli.
        var o = try JSONSerialization.jsonObject(with: JSONEncoder().encode(job)) as! [String: Any]
        o["modifiedAt"] = nil
        let old = try JSONDecoder().decode(UploadJob.self, from: JSONSerialization.data(withJSONObject: o))
        XCTAssertNil(old.modifiedAt)
        XCTAssertNil(old.modifiedAtISO)
    }

    func testClientDateSanity() {
        let now = ISODate.parse("2026-11-30T12:00:00Z")!
        XCTAssertNil(UploadDates.sane(nil, now: now))
        XCTAssertNil(UploadDates.sane(ISODate.parse("1970-06-01T00:00:00Z"), now: now), "1971 öncesi yok sayılır")
        XCTAssertNil(UploadDates.sane(ISODate.parse("2027-06-01T00:00:00Z"), now: now), "gelecek yok sayılır")
        XCTAssertEqual(UploadDates.sane(ISODate.parse("2022-03-08T15:48:25Z"), now: now), ISODate.parse("2022-03-08T15:48:25Z"))
        // En eski makul tarih: oluşturma ve değiştirme arasından küçüğü (kopyalama değiştirme tarihini öne alabilir).
        let c = ISODate.parse("2022-03-08T15:48:25Z")!, m = ISODate.parse("2024-01-01T00:00:00Z")!
        XCTAssertEqual(UploadDates.fileDate(created: c, modified: m, now: now), c)
        XCTAssertEqual(UploadDates.fileDate(created: nil, modified: m, now: now), m)
        XCTAssertEqual(UploadDates.fileDate(created: ISODate.parse("1969-01-01T00:00:00Z"), modified: m, now: now), m)
        XCTAssertNil(UploadDates.fileDate(created: nil, modified: nil, now: now))
    }
}

final class VideoStreamTests: XCTestCase {
    func testVideoInfoDecode() throws {
        let i = try JSONDecoder().decode(VideoInfo.self, from: Data("""
        {"auto":"proxy","original":"faststart","proxy":"ready","playable":true,"width":1920,"height":1080,"duration":61.5,"vcodec":"h264"}
        """.utf8))
        XCTAssertEqual(i.auto, "proxy")
        XCTAssertEqual(i.original, "faststart")
        XCTAssertTrue(i.isReady(.auto))
        XCTAssertTrue(i.isReady(.original))
        XCTAssertEqual(i.resolutionText, "1920×1080")
        XCTAssertEqual(i.label(for: .auto), "Otomatik (720p)")
        XCTAssertEqual(i.label(for: .original), "Orijinal (1080p)")
    }

    func testVideoInfoPendingAndNulls() throws {
        let i = try JSONDecoder().decode(VideoInfo.self, from: Data("""
        {"auto":null,"original":null,"proxy":"pending","playable":false,"width":null,"height":null,"duration":null,"vcodec":"hevc"}
        """.utf8))
        XCTAssertFalse(i.isReady(.auto))
        XCTAssertFalse(i.isReady(.original))
        XCTAssertNil(i.resolutionText)
        XCTAssertEqual(i.label(for: .auto), "Otomatik")
        XCTAssertEqual(i.label(for: .original), "Orijinal")
    }

    func testSmallVideoAutoIsOriginal() throws {
        let i = try JSONDecoder().decode(VideoInfo.self, from: Data("""
        {"auto":"original","original":"original","proxy":"not_needed","playable":true,"width":640,"height":360,"duration":5,"vcodec":"h264"}
        """.utf8))
        XCTAssertEqual(i.label(for: .auto), "Otomatik (360p)")
    }

    func testPortraitShortEdge() throws {
        let i = try JSONDecoder().decode(VideoInfo.self, from: Data(#"{"auto":"proxy","original":"original","proxy":"ready","playable":true,"width":1080,"height":1920}"#.utf8))
        XCTAssertEqual(i.label(for: .original), "Orijinal (1080p)")
    }

    func testQualityQueryAndPaths() {
        XCTAssertEqual(VideoQuality.auto.rawValue, "auto")
        XCTAssertEqual(VideoQuality.original.rawValue, "original")
        XCTAssertEqual(VideoQuality.auto.title, "Otomatik")
        XCTAssertEqual(VideoQuality.original.title, "Orijinal")
        XCTAssertEqual(VideoQuality.path(nodeId: "n1"), "nodes/n1/video")
        XCTAssertEqual(VideoQuality.infoPath(nodeId: "n1"), "nodes/n1/video/info")
        XCTAssertEqual(VideoQuality.original.query, ["quality": "original"])
    }

    func testDurationText() {
        XCTAssertEqual(VideoInfo.durationText(61.5), "1:01")
        XCTAssertEqual(VideoInfo.durationText(3725), "1:02:05")
        XCTAssertNil(VideoInfo.durationText(nil))
    }
}
