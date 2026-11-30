import XCTest
@testable import OwnFilesCore

/// Sözleşmedeki (docs/ARCHITECTURE.md §4, spec §4) örnek JSON'ların çözülmesi.
final class ModelTests: XCTestCase {
    // ARCHITECTURE.md "Node nesnesi" — birebir.
    let baseNodeJSON = """
    {"id":"uuid","parent_id":null,"kind":"file","name":"Kira Sözleşmesi.pdf","size":123456,"mime":"application/pdf",
     "is_starred":false,"trashed_at":null,"created_at":"2026-11-30T10:00:00Z","updated_at":"2026-11-30T10:00:00Z",
     "version":3,"has_preview":true}
    """

    // Spec §4 alanlarıyla genişletilmiş hali.
    let fullNodeJSON = """
    {"id":"0b8f2d6a-1111-4222-8333-444455556666","parent_id":"9a8f2d6a-1111-4222-8333-444455556666","kind":"folder",
     "name":"Tatil","size":0,"mime":null,"is_starred":true,"trashed_at":null,"created_at":"2026-11-30T10:00:00Z",
     "updated_at":"2026-11-30T11:00:00Z","version":1,"has_preview":false,"owner":{"id":7,"name":"Ayşe"},
     "access":"commenter","shared":true,"color":"#4285f4","description":"Yaz 2026","shortcut_target_id":null,"comment_count":2}
    """

    func decode<T: Decodable>(_ type: T.Type, _ json: String) throws -> T {
        try JSONDecoder().decode(T.self, from: Data(json.utf8))
    }

    func testDecodeBaseNode() throws {
        let n = try decode(Node.self, baseNodeJSON)
        XCTAssertEqual(n.name, "Kira Sözleşmesi.pdf")
        XCTAssertEqual(n.size, 123_456)
        XCTAssertTrue(n.isFile)
        XCTAssertNil(n.parentId)
        XCTAssertEqual(n.version, 3)
        XCTAssertEqual(n.hasPreview, true)
        XCTAssertEqual(n.fileKind, .pdf)
        // Eski sunucu: erişim alanı yok → sahip.
        XCTAssertEqual(n.access, .owner)
        XCTAssertTrue(n.canEdit)
        XCTAssertNil(n.owner)
        XCTAssertNotNil(n.updatedDate)
    }

    func testDecodeExtendedNode() throws {
        let n = try decode(Node.self, fullNodeJSON)
        XCTAssertTrue(n.isFolder)
        XCTAssertTrue(n.isStarred)
        XCTAssertEqual(n.owner?.name, "Ayşe")
        XCTAssertEqual(n.access, .commenter)
        XCTAssertFalse(n.canEdit)
        XCTAssertTrue(n.canComment)
        XCTAssertFalse(n.isOwner)
        XCTAssertEqual(n.shared, true)
        XCTAssertEqual(n.color, "#4285f4")
        XCTAssertEqual(n.description, "Yaz 2026")
        XCTAssertEqual(n.commentCount, 2)
    }

    func testShortcutNode() throws {
        let n = try decode(Node.self, #"{"id":"s","parent_id":null,"kind":"shortcut","name":"Kısayol","size":0,"mime":null,"is_starred":false,"trashed_at":null,"created_at":"2026-11-30T10:00:00Z","updated_at":"2026-11-30T10:00:00Z","version":1,"has_preview":false,"shortcut_target_id":"t1"}"#)
        XCTAssertTrue(n.isShortcut)
        XCTAssertEqual(n.shortcutTargetId, "t1")
        XCTAssertEqual(n.fileKind, .shortcut)
    }

    func testUnknownAccessFallsBackToOwner() throws {
        let json = baseNodeJSON.replacingOccurrences(of: "\"has_preview\":true", with: "\"has_preview\":true,\"access\":\"weird\"")
        XCTAssertEqual(try decode(Node.self, json).access, .owner)
    }

    func testAccessOrdering() {
        XCTAssertTrue(NodeAccess.viewer < .commenter)
        XCTAssertTrue(NodeAccess.commenter < .editor)
        XCTAssertTrue(NodeAccess.editor < .owner)
        XCTAssertEqual(NodeAccess.editor.title, "Düzenleyen")
    }

    func testDecodeNodeList() throws {
        let r = try decode(NodeListResponse.self, """
        {"folder":{"id":"f1","name":"Belgeler","path":[{"id":"r1","name":"Ev"},{"id":"f1","name":"Belgeler"}]},"nodes":[\(baseNodeJSON)]}
        """)
        XCTAssertEqual(r.folder?.path.map(\.name), ["Ev", "Belgeler"])
        XCTAssertEqual(r.nodes.count, 1)
        let root = try decode(NodeListResponse.self, #"{"folder":null,"nodes":[]}"#)
        XCTAssertNil(root.folder)
    }

    func testDecodeNodeEnvelopeWithAndWithoutPath() throws {
        let a = try decode(NodeEnvelope.self, "{\"node\":\(baseNodeJSON),\"path\":[{\"id\":\"a\",\"name\":\"A\"}]}")
        XCTAssertEqual(a.path?.count, 1)
        let b = try decode(NodeEnvelope.self, "{\"node\":\(baseNodeJSON)}")
        XCTAssertNil(b.path)
    }

    func testDecodeUserAndLogin() throws {
        let r = try decode(LoginResponse.self, #"{"token":"abc","user":{"id":1,"email":"a@b.c","name":"Mehmet","is_admin":true,"locale":"tr","timezone":"Europe/Istanbul","quota_bytes":null,"used_bytes":1024}}"#)
        XCTAssertEqual(r.token, "abc")
        XCTAssertEqual(r.user.name, "Mehmet")
        XCTAssertTrue(r.user.isAdmin)
        XCTAssertNil(r.user.quotaBytes)
        XCTAssertEqual(r.user.usedBytes, 1024)
    }

    func testEncodeLoginBody() throws {
        let data = try JSONEncoder().encode(LoginBody(email: "a@b.c", password: "p", deviceName: "iPhone"))
        let obj = try JSONSerialization.jsonObject(with: data) as! [String: Any]
        XCTAssertEqual(obj["platform"] as? String, "ios")
        XCTAssertEqual(obj["device_name"] as? String, "iPhone")
    }

    func testDecodeErrors() throws {
        let e = try decode(APIErrorEnvelope.self, #"{"error":{"code":"offset_mismatch","message":"m","received":100}}"#)
        XCTAssertEqual(e.error.received, 100)
        let n = try decode(APIErrorEnvelope.self, #"{"error":{"code":"name_exists","message":"Var","node_id":"x"}}"#)
        XCTAssertEqual(n.error.nodeId, "x")
        let v = try decode(APIErrorEnvelope.self, #"{"error":{"code":"validation_failed","message":"m","field":"name"}}"#)
        XCTAssertEqual(v.error.field, "name")
    }

    func testDecodeVersions() throws {
        let r = try decode(VersionsResponse.self, #"{"versions":[{"id":12,"size":123,"created_at":"2026-11-30T10:00:00Z","source":"web","is_current":true},{"id":11,"size":100,"created_at":"2026-11-29T10:00:00Z","source":"ios","is_current":false}]}"#)
        XCTAssertEqual(r.versions.count, 2)
        XCTAssertTrue(r.versions[0].isCurrent)
        XCTAssertEqual(r.versions[1].sourceTitle, "iPhone")
    }

    func testDecodeBulk() throws {
        let r = try decode(BulkResult.self, "{\"done\":[\(baseNodeJSON)],\"failed\":[{\"id\":\"x\",\"code\":\"not_found\"}]}")
        XCTAssertEqual(r.done.count, 1)
        XCTAssertEqual(r.failed.first?.code, "not_found")
        let ids = try decode(BulkResult.self, #"{"done":["a","b"],"failed":[]}"#)
        XCTAssertTrue(ids.done.isEmpty)
    }

    func testDecodeUploads() throws {
        let s = try decode(UploadStart.self, #"{"id":"u","chunk_size":52428800,"received":0}"#)
        XCTAssertEqual(s.id, "u")
        XCTAssertEqual(s.chunkSize, 52_428_800)
        let dedup = try decode(UploadStart.self, "{\"id\":null,\"complete\":{\"status\":\"unchanged\",\"node\":\(baseNodeJSON)}}")
        XCTAssertNil(dedup.id)
        XCTAssertEqual(dedup.complete?.status, "unchanged")
        let p = try decode(UploadProgressResponse.self, "{\"received\":10,\"complete\":{\"status\":\"created\",\"node\":\(baseNodeJSON)}}")
        XCTAssertEqual(p.received, 10)
        XCTAssertEqual(p.complete?.node.name, "Kira Sözleşmesi.pdf")
        XCTAssertNil(try decode(UploadProgressResponse.self, #"{"received":5}"#).complete)
    }

    func testDecodeUsageStorageHome() throws {
        let u = try decode(UsageResponse.self, #"{"used_bytes":10,"quota_bytes":100,"trash_bytes":1,"versions_bytes":2}"#)
        XCTAssertEqual(u.quotaBytes, 100)
        let s = try decode(StorageResponse.self, "{\"used_bytes\":10,\"quota_bytes\":null,\"trash_bytes\":1,\"versions_bytes\":2,\"files\":[\(baseNodeJSON)]}")
        XCTAssertNil(s.quotaBytes)
        XCTAssertEqual(s.files.count, 1)
        let h = try decode(HomeResponse.self, "{\"recent\":[\(baseNodeJSON)],\"folders\":[\(fullNodeJSON)]}")
        XCTAssertEqual(h.recent.count, 1)
        XCTAssertTrue(h.folders[0].isFolder)
    }

    func testDecodeChangesAndZip() throws {
        let c = try decode(ChangesResponse.self, "{\"changes\":[{\"seq\":5,\"node_id\":\"uuid\",\"op\":\"create\",\"at\":\"2026-11-30T10:00:00Z\",\"node\":\(baseNodeJSON)},{\"seq\":6,\"node_id\":\"x\",\"op\":\"delete\",\"at\":\"2026-11-30T10:00:00Z\",\"node\":null}],\"cursor\":6,\"more\":false}")
        XCTAssertEqual(c.changes.count, 2)
        XCTAssertNil(c.changes[1].node)
        let z = try decode(ZipResponse.self, #"{"download":"zip/abc","name":"Tatil.zip","size":10}"#)
        XCTAssertEqual(z.download, "zip/abc")
    }

    func testDecodeLinkShares() throws {
        let shareJSON = #"{"id":3,"node_id":"uuid","node_name":"Kira.pdf","node_kind":"file","has_password":true,"expires_at":"2026-12-07T10:00:00Z","allow_download":true,"revoked_at":null,"last_access_at":null,"access_count":0,"created_at":"2026-11-30T10:00:00Z"}"#
        let c = try decode(LinkShareCreated.self, "{\"share\":\(shareJSON),\"url\":\"https://x.ts.net:10000/f/tok\"}")
        XCTAssertEqual(c.url, "https://x.ts.net:10000/f/tok")
        XCTAssertTrue(c.share.hasPassword)
        let l = try decode(LinkSharesResponse.self, "{\"shares\":[\(shareJSON)]}")
        XCTAssertEqual(l.shares.first?.id, 3)
    }

    func testEncodeLinkShareBody() throws {
        let d = try JSONEncoder().encode(LinkShareBody(nodeId: "n", expiresInDays: nil, password: "", allowDownload: true))
        let o = try JSONSerialization.jsonObject(with: d) as! [String: Any]
        XCTAssertTrue(o["expires_in_days"] is NSNull)
        XCTAssertNil(o["password"])
        XCTAssertEqual(o["allow_download"] as? Bool, true)
        let d2 = try JSONEncoder().encode(LinkShareBody(nodeId: "n", expiresInDays: 7, password: "gizli12", allowDownload: false))
        let o2 = try JSONSerialization.jsonObject(with: d2) as! [String: Any]
        XCTAssertEqual(o2["expires_in_days"] as? Int, 7)
        XCTAssertEqual(o2["password"] as? String, "gizli12")
    }

    func testDecodeMembers() throws {
        let r = try decode(MembersResponse.self, #"{"owner":{"id":1,"name":"Mehmet","email":"m@x.y"},"members":[{"user_id":2,"name":"Ayşe","email":"a@x.y","role":"editor","inherited_from":null},{"user_id":3,"name":"Can","email":"c@x.y","role":"viewer","inherited_from":"f1"}]}"#)
        XCTAssertEqual(r.owner.email, "m@x.y")
        XCTAssertEqual(r.members[0].access, .editor)
        XCTAssertFalse(r.members[0].isInherited)
        XCTAssertTrue(r.members[1].isInherited)
        let m = try decode(MemberEnvelope.self, #"{"member":{"user_id":2,"name":"Ayşe","email":"a@x.y","role":"commenter","inherited_from":null}}"#)
        XCTAssertEqual(m.member.id, 2)
    }

    func testDecodeCommentsActivityText() throws {
        let c = try decode(CommentsResponse.self, #"{"comments":[{"id":1,"user":{"id":2,"name":"Ayşe"},"body":"Güzel","created_at":"2026-11-30T10:00:00Z"}]}"#)
        XCTAssertEqual(c.comments.first?.user.name, "Ayşe")
        let one = try decode(CommentEnvelope.self, #"{"comment":{"id":1,"user":{"id":2,"name":"A"},"body":"x","created_at":"2026-11-30T10:00:00Z"}}"#)
        XCTAssertEqual(one.comment.body, "x")
        let a = try decode(ActivityResponse.self, #"{"activity":[{"at":"2026-11-30T10:00:00Z","user":{"id":1,"name":"M"},"action":"upload","detail":"v2"},{"at":"2026-11-30T10:00:00Z","user":null,"action":"trash","detail":null}]}"#)
        XCTAssertEqual(a.activity.count, 2)
        let t = try decode(TextContentResponse.self, "{\"content\":\"merhaba\",\"node\":\(baseNodeJSON)}")
        XCTAssertEqual(t.content, "merhaba")
    }

    func testEncodeNodePatch() throws {
        func obj(_ p: NodePatch) throws -> [String: Any] {
            try JSONSerialization.jsonObject(with: JSONEncoder().encode(p)) as! [String: Any]
        }
        let rename = try obj(NodePatch(name: "Yeni"))
        XCTAssertEqual(rename["name"] as? String, "Yeni")
        XCTAssertNil(rename["parent_id"], "taşıma yoksa parent_id gönderilmez")
        let toRoot = try obj(NodePatch(moveTo: .some(nil)))
        XCTAssertTrue(toRoot["parent_id"] is NSNull, "köke taşıma açıkça null gönderir")
        let toFolder = try obj(NodePatch(isStarred: true, moveTo: .some("f1")))
        XCTAssertEqual(toFolder["parent_id"] as? String, "f1")
        XCTAssertEqual(toFolder["is_starred"] as? Bool, true)
    }

    func testEncodeIdsParentBodyAlwaysSendsParent() throws {
        let o = try JSONSerialization.jsonObject(with: JSONEncoder().encode(IdsParentBody(ids: ["a"], parentId: nil))) as! [String: Any]
        XCTAssertTrue(o["parent_id"] is NSNull)
        let s = try JSONSerialization.jsonObject(with: JSONEncoder().encode(ShortcutBody(targetId: "t", parentId: nil))) as! [String: Any]
        XCTAssertTrue(s["parent_id"] is NSNull)
        XCTAssertEqual(s["target_id"] as? String, "t")
    }

    func testEncodeUploadStartOmitsNil() throws {
        let o = try JSONSerialization.jsonObject(with: JSONEncoder().encode(UploadStartBody(filename: "a.jpg", size: 5, parentId: nil, sha256: nil, onConflict: "keep_both"))) as! [String: Any]
        XCTAssertEqual(o["on_conflict"] as? String, "keep_both")
        XCTAssertEqual(o["size"] as? Int, 5)
        XCTAssertNil(o["sha256"])
    }
}
