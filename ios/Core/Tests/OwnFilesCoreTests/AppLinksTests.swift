import XCTest
@testable import OwnFilesCore

final class AppLinksTests: XCTestCase {
    func testParsePairPayload() {
        let code = "DhkJaNS9wFZ-lWusadQb3A"
        let url = URL(string: "ownfiles://pair?server=https%3A%2F%2Fbalkays.taild9431e.ts.net%3A8444&code=\(code)")!
        XCTAssertEqual(AppLinks.parse(url), .pair(server: URL(string: "https://balkays.taild9431e.ts.net:8444")!, code: code))
        XCTAssertEqual(AppLinks.parse(scanned: "  " + url.absoluteString + "\n"), .pair(server: URL(string: "https://balkays.taild9431e.ts.net:8444")!, code: code))
    }

    func testRejectsBadPairPayloads() {
        XCTAssertNil(AppLinks.parse(URL(string: "ownfiles://pair?server=https%3A%2F%2Fx.example&code=kisa")!))
        XCTAssertNil(AppLinks.parse(URL(string: "ownfiles://pair?server=javascript%3Aalert(1)&code=DhkJaNS9wFZ-lWusadQb3A")!))
        XCTAssertNil(AppLinks.parse(URL(string: "ownfiles://pair?server=x.example&code=DhkJaNS9wFZ-lWusadQb3A")!), "şemasız adres kabul edilmez")
        XCTAssertNil(AppLinks.parse(URL(string: "ownfiles://pair?code=DhkJaNS9wFZ-lWusadQb3A")!))
        XCTAssertNil(AppLinks.parse(URL(string: "ownmemories://pair?server=https%3A%2F%2Fx.example&code=DhkJaNS9wFZ-lWusadQb3A")!), "başka uygulamanın yükü")
        XCTAssertNil(AppLinks.parse(scanned: "merhaba dünya"))
    }

    func testParseDeepLinks() {
        let id = "8e69c89e-67da-4e48-9752-18c61991da31"
        XCTAssertEqual(AppLinks.parse(URL(string: "ownfiles://folder/\(id)")!), .folder(id))
        XCTAssertEqual(AppLinks.parse(URL(string: "ownfiles://file/\(id.uppercased())")!), .file(id))
        XCTAssertEqual(AppLinks.parse(URL(string: "ownfiles://day/2026-11-30")!), .day("2026-11-30"))
        XCTAssertEqual(AppLinks.parse(URL(string: "ownfiles://search?q=kira%20s%C3%B6zle%C5%9Fmesi")!), .search("kira sözleşmesi"))
        XCTAssertNil(AppLinks.parse(URL(string: "ownfiles://day/2026-13-01")!))
        XCTAssertNil(AppLinks.parse(URL(string: "ownfiles://day/2026-02-30")!))
        XCTAssertNil(AppLinks.parse(URL(string: "ownfiles://folder/abc")!))
        XCTAssertNil(AppLinks.parse(URL(string: "ownfiles://search?q=%20")!))
        XCTAssertNil(AppLinks.parse(URL(string: "ownfiles://bilinmeyen")!))
    }

    func testSiblingDayURLs() {
        XCTAssertEqual(SiblingApp.owncalendar.dayURL("2026-11-30")?.absoluteString, "owncalendar://day/2026-11-30")
        XCTAssertEqual(SiblingApp.ownmemories.dayURL("2026-11-30")?.absoluteString, "ownmemories://day/2026-11-30")
        XCTAssertNil(SiblingApp.ownmemories.dayURL("dün"))
        XCTAssertEqual(SiblingApp.owncalendar.notInstalledMessage, "OwnCalendar yüklü değil — TestFlight'tan yükleyin")
    }

    func testDayInTimeZone() {
        // 2026-11-29 22:30 UTC = İstanbul'da 30 Kasım 01:30
        let d = Date(timeIntervalSince1970: 1_795_991_400)
        XCTAssertEqual(AppLinks.day(of: d, timeZone: TimeZone(identifier: "UTC")), "2026-11-29")
        XCTAssertEqual(AppLinks.day(of: d, timeZone: TimeZone(identifier: "Europe/Istanbul")), "2026-11-30")
    }

    func testEncodePairBody() throws {
        let data = try JSONEncoder().encode(PairBody(code: "abc", deviceName: "iPhone"))
        let obj = try JSONSerialization.jsonObject(with: data) as? [String: String]
        XCTAssertEqual(obj, ["code": "abc", "device_name": "iPhone", "platform": "ios"])
    }

    func testSearchFilterDay() {
        var f = SearchFilter()
        XCTAssertTrue(f.isEmpty)
        f.day = "2026-11-30"
        XCTAssertFalse(f.isEmpty)
        XCTAssertEqual(f.query, ["day": "2026-11-30"])
    }

    func testInvalidCodeMessage() {
        XCTAssertEqual(ErrorText.forCode("invalid_code"), "Kodun süresi dolmuş, web'de yeni kod üretin")
    }
}
