import XCTest
@testable import OwnFilesCore

final class AccountGuardTests: XCTestCase {
    func testSameUserKeepsLocalData() {
        XCTAssertFalse(AccountGuard.mustWipe(previousOwner: 7, newUser: 7, hasLocalData: true))
    }

    func testDifferentUserWipesLocalData() {
        XCTAssertTrue(AccountGuard.mustWipe(previousOwner: 7, newUser: 8, hasLocalData: true))
        XCTAssertTrue(AccountGuard.mustWipe(previousOwner: 7, newUser: 8, hasLocalData: false))
    }

    func testUnknownOwnerWipesOnlyWhenDataExists() {
        // Eski sürümden kalan veri sahibi bilinmiyor: güvenli taraf, silinir.
        XCTAssertTrue(AccountGuard.mustWipe(previousOwner: nil, newUser: 8, hasLocalData: true))
        XCTAssertFalse(AccountGuard.mustWipe(previousOwner: nil, newUser: 8, hasLocalData: false))
    }
}

final class FolderPickerStartTests: XCTestCase {
    private func node(_ id: String, access: String?) -> Node {
        Node(id: id, parentId: "p", kind: "file", name: id, accessRaw: access)
    }

    func testOwnedNodeStartsAtOwnRoot() {
        let path = [PathItem(id: "a", name: "A"), PathItem(id: "n", name: "n")]
        XCTAssertEqual(FolderPickerStart.stack(for: node("n", access: nil), path: path), [])
        XCTAssertEqual(FolderPickerStart.stack(for: node("n", access: "owner"), path: path), [])
    }

    func testSharedNodeStartsAtItsParentInsideSharedTree() {
        let path = [PathItem(id: "root", name: "Ortak"), PathItem(id: "sub", name: "Alt"), PathItem(id: "n", name: "n")]
        XCTAssertEqual(FolderPickerStart.stack(for: node("n", access: "editor"), path: path),
                       [PathItem(id: "root", name: "Ortak"), PathItem(id: "sub", name: "Alt")])
    }

    func testDirectlySharedNodeHasNoTreeToStartIn() {
        XCTAssertEqual(FolderPickerStart.stack(for: node("n", access: "editor"), path: [PathItem(id: "n", name: "n")]), [])
        XCTAssertEqual(FolderPickerStart.stack(for: node("n", access: "editor"), path: []), [])
    }

    func testPathWithoutNodeItselfIsUsedWhole() {
        let path = [PathItem(id: "root", name: "Ortak")]
        XCTAssertEqual(FolderPickerStart.stack(for: node("n", access: "viewer"), path: path), [PathItem(id: "root", name: "Ortak")])
    }
}
