import Foundation

// Sunucu JSON şekilleri — docs/ARCHITECTURE.md §4 ve
// docs/superpowers/specs/2026-11-30-drive-parity-and-ios-design.md §4 ile birebir.
// §4 eklemeleri (owner, access, shared, color, description, shortcut_target_id, comment_count) eski sunucularda
// bulunmadığından isteğe bağlıdır.

// MARK: - Kullanıcı ve oturum

struct ServerUser: Codable, Equatable {
    let id: Int
    let email: String
    let name: String
    let isAdmin: Bool
    let locale: String?
    let timezone: String?
    let quotaBytes: Int64?
    let usedBytes: Int64?

    enum CodingKeys: String, CodingKey {
        case id, email, name, locale, timezone
        case isAdmin = "is_admin"
        case quotaBytes = "quota_bytes"
        case usedBytes = "used_bytes"
    }
}

struct LoginBody: Codable, Equatable {
    let email: String
    let password: String
    let deviceName: String
    let platform: String

    init(email: String, password: String, deviceName: String, platform: String = "ios") {
        self.email = email
        self.password = password
        self.deviceName = deviceName
        self.platform = platform
    }

    enum CodingKeys: String, CodingKey {
        case email, password, platform
        case deviceName = "device_name"
    }
}

struct LoginResponse: Codable {
    let token: String
    let user: ServerUser
}

struct MeResponse: Codable {
    let user: ServerUser
}

struct PingResponse: Codable {
    let ok: Bool
    let version: String?
    let schema: Int?
}

struct OkResponse: Codable {
    let ok: Bool?
}

struct EmptyBody: Codable {}

// MARK: - Hatalar

struct APIErrorEnvelope: Codable {
    struct Body: Codable {
        let code: String
        let message: String
        let field: String?
        let received: Int64?
        let nodeId: String?
        let node: Node?

        enum CodingKeys: String, CodingKey {
            case code, message, field, received, node
            case nodeId = "node_id"
        }
    }
    let error: Body
}

// MARK: - Düğüm

/// Düğüme erişim düzeyi (spec §4). Eski sunucular alanı göndermez → sahip kabul edilir.
enum NodeAccess: String, Codable, Comparable {
    case viewer, commenter, editor, owner

    private var rank: Int {
        switch self {
        case .viewer: return 0
        case .commenter: return 1
        case .editor: return 2
        case .owner: return 3
        }
    }

    static func < (a: NodeAccess, b: NodeAccess) -> Bool { a.rank < b.rank }

    var title: String {
        switch self {
        case .viewer: return "Görüntüleyen"
        case .commenter: return "Yorumcu"
        case .editor: return "Düzenleyen"
        case .owner: return "Sahip"
        }
    }
}

struct NodeOwner: Codable, Hashable {
    let id: Int
    let name: String
    let email: String?
}

struct Node: Codable, Identifiable, Hashable {
    let id: String
    let parentId: String?
    /// "folder" | "file" | "shortcut"
    let kind: String
    let name: String
    let size: Int64
    let mime: String?
    var isStarred: Bool
    let trashedAt: String?
    let createdAt: String?
    let updatedAt: String?
    let version: Int
    let hasPreview: Bool?
    // §4 eklemeleri
    let owner: NodeOwner?
    let accessRaw: String?
    let shared: Bool?
    let color: String?
    let description: String?
    let shortcutTargetId: String?
    let commentCount: Int?
    /// Dosyanın kendi tarihi (şema 5, ARCHITECTURE §3.1): content_date, yoksa created_at. Eski sunucuda yok.
    let date: String?
    let dateSourceRaw: String?

    enum CodingKeys: String, CodingKey {
        case id, kind, name, size, mime, version, owner, shared, color, description, date
        case dateSourceRaw = "date_source"
        case parentId = "parent_id"
        case isStarred = "is_starred"
        case trashedAt = "trashed_at"
        case createdAt = "created_at"
        case updatedAt = "updated_at"
        case hasPreview = "has_preview"
        case accessRaw = "access"
        case shortcutTargetId = "shortcut_target_id"
        case commentCount = "comment_count"
    }

    init(id: String, parentId: String? = nil, kind: String, name: String, size: Int64 = 0, mime: String? = nil,
         isStarred: Bool = false, trashedAt: String? = nil, createdAt: String? = nil, updatedAt: String? = nil,
         version: Int = 1, hasPreview: Bool? = false, owner: NodeOwner? = nil, accessRaw: String? = nil,
         shared: Bool? = nil, color: String? = nil, description: String? = nil, shortcutTargetId: String? = nil,
         commentCount: Int? = nil, date: String? = nil, dateSourceRaw: String? = nil) {
        self.id = id
        self.parentId = parentId
        self.kind = kind
        self.name = name
        self.size = size
        self.mime = mime
        self.isStarred = isStarred
        self.trashedAt = trashedAt
        self.createdAt = createdAt
        self.updatedAt = updatedAt
        self.version = version
        self.hasPreview = hasPreview
        self.owner = owner
        self.accessRaw = accessRaw
        self.shared = shared
        self.color = color
        self.description = description
        self.shortcutTargetId = shortcutTargetId
        self.commentCount = commentCount
        self.date = date
        self.dateSourceRaw = dateSourceRaw
    }

    init(from decoder: Decoder) throws {
        let c = try decoder.container(keyedBy: CodingKeys.self)
        id = try c.decode(String.self, forKey: .id)
        parentId = try c.decodeIfPresent(String.self, forKey: .parentId)
        kind = try c.decode(String.self, forKey: .kind)
        name = try c.decode(String.self, forKey: .name)
        size = try c.decodeIfPresent(Int64.self, forKey: .size) ?? 0
        mime = try c.decodeIfPresent(String.self, forKey: .mime)
        isStarred = try c.decodeIfPresent(Bool.self, forKey: .isStarred) ?? false
        trashedAt = try c.decodeIfPresent(String.self, forKey: .trashedAt)
        createdAt = try c.decodeIfPresent(String.self, forKey: .createdAt)
        updatedAt = try c.decodeIfPresent(String.self, forKey: .updatedAt)
        version = try c.decodeIfPresent(Int.self, forKey: .version) ?? 1
        hasPreview = try c.decodeIfPresent(Bool.self, forKey: .hasPreview)
        owner = try c.decodeIfPresent(NodeOwner.self, forKey: .owner)
        accessRaw = try c.decodeIfPresent(String.self, forKey: .accessRaw)
        shared = try c.decodeIfPresent(Bool.self, forKey: .shared)
        color = try c.decodeIfPresent(String.self, forKey: .color)
        description = try c.decodeIfPresent(String.self, forKey: .description)
        shortcutTargetId = try c.decodeIfPresent(String.self, forKey: .shortcutTargetId)
        commentCount = try c.decodeIfPresent(Int.self, forKey: .commentCount)
        date = try c.decodeIfPresent(String.self, forKey: .date)
        dateSourceRaw = try c.decodeIfPresent(String.self, forKey: .dateSourceRaw)
    }

    var isFolder: Bool { kind == "folder" }
    var isFile: Bool { kind == "file" }
    var isShortcut: Bool { kind == "shortcut" }
    var isTrashed: Bool { trashedAt != nil }

    /// Bilinmeyen ya da eksik değer → sahip (eski sunucu yalnız kullanıcının kendi düğümlerini döner).
    var access: NodeAccess { accessRaw.flatMap(NodeAccess.init(rawValue:)) ?? .owner }
    var isOwner: Bool { access == .owner }
    var canEdit: Bool { access >= .editor }
    var canComment: Bool { access >= .commenter }
    /// Kişilerle paylaşım yönetimi: yalnız sahip ya da düzenleyen.
    var canManageMembers: Bool { access >= .editor }

    var fileKind: FileKind { FileKind.of(self) }
    var updatedDate: Date? { updatedAt.flatMap(ISODate.parse) }
    var createdDate: Date? { createdAt.flatMap(ISODate.parse) }

    /// Listelerde gösterilen ve sıralanan tarih: dosyanın kendi tarihi; eski sunucuda oluşturulma (yükleme) zamanı.
    var dateISO: String? { date ?? createdAt ?? updatedAt }
    var contentDate: Date? { dateISO.flatMap(ISODate.parse) }
    var dateSource: DateSource? { dateSourceRaw.flatMap(DateSource.init(rawValue:)) }
}

/// Dosya tarihinin kaynağı (sunucudaki content_date_source).
enum DateSource: String, CaseIterable, Codable {
    case exif, video, pdf, office, filename, client, upload

    var title: String {
        switch self {
        case .exif: return "Fotoğrafın çekildiği tarih"
        case .video: return "Videonun kaydedildiği tarih"
        case .pdf: return "PDF'in oluşturulduğu tarih"
        case .office: return "Belgenin oluşturulduğu tarih"
        case .filename: return "Dosya adındaki tarih"
        case .client: return "Cihazdaki dosya tarihi"
        case .upload: return "Yükleme tarihi"
        }
    }
}

struct PathItem: Codable, Hashable, Identifiable {
    let id: String
    let name: String
}

struct FolderInfo: Codable, Hashable {
    let id: String
    let name: String
    let path: [PathItem]
}

/// GET nodes?parent=…
struct NodeListResponse: Codable {
    let folder: FolderInfo?
    let nodes: [Node]
}

/// GET nodes/{id} → {node, path}; diğer uçlarda yalnız {node}.
struct NodeEnvelope: Codable {
    let node: Node
    let path: [PathItem]?
}

struct NodesResponse: Codable {
    let nodes: [Node]
}

struct BulkFailure: Codable, Hashable {
    let id: String
    let code: String
}

/// POST nodes/copy|move|trash|restore|purge
struct BulkResult: Codable {
    let done: [Node]
    let failed: [BulkFailure]

    init(from decoder: Decoder) throws {
        let c = try decoder.container(keyedBy: CodingKeys.self)
        // purge yanıtında done düğüm yerine kimlik de olabilir; ikisini de kabul et.
        if let nodes = try? c.decode([Node].self, forKey: .done) {
            done = nodes
        } else {
            done = []
        }
        failed = try c.decodeIfPresent([BulkFailure].self, forKey: .failed) ?? []
    }

    enum CodingKeys: String, CodingKey { case done, failed }
}

struct PurgedResponse: Codable {
    let purged: Int
}

struct NodeVersion: Codable, Identifiable, Hashable {
    let id: Int
    let size: Int64
    let createdAt: String
    let source: String?
    let isCurrent: Bool

    enum CodingKeys: String, CodingKey {
        case id, size, source
        case createdAt = "created_at"
        case isCurrent = "is_current"
    }

    var sourceTitle: String {
        switch source {
        case "web": return "Web"
        case "ios": return "iPhone"
        case "windows": return "Windows"
        case "restore": return "Geri yükleme"
        case "import": return "İçe aktarma"
        default: return "Uygulama"
        }
    }
}

struct VersionsResponse: Codable {
    let versions: [NodeVersion]
}

struct UsageResponse: Codable {
    let usedBytes: Int64
    let quotaBytes: Int64?
    let trashBytes: Int64?
    let versionsBytes: Int64?
    /// Sunucu diski; yalnız yönetici hesaplarına gelir.
    let disk: DiskInfo?

    enum CodingKeys: String, CodingKey {
        case disk
        case usedBytes = "used_bytes"
        case quotaBytes = "quota_bytes"
        case trashBytes = "trash_bytes"
        case versionsBytes = "versions_bytes"
    }
}

struct DiskInfo: Codable, Equatable {
    let totalBytes: Int64
    let freeBytes: Int64

    enum CodingKeys: String, CodingKey {
        case totalBytes = "total_bytes"
        case freeBytes = "free_bytes"
    }
}

/// GET storage (spec §4)
struct StorageResponse: Codable {
    let usedBytes: Int64
    let quotaBytes: Int64?
    let trashBytes: Int64
    let versionsBytes: Int64
    let files: [Node]

    enum CodingKeys: String, CodingKey {
        case files
        case usedBytes = "used_bytes"
        case quotaBytes = "quota_bytes"
        case trashBytes = "trash_bytes"
        case versionsBytes = "versions_bytes"
    }
}

/// GET home (spec §4)
struct HomeResponse: Codable {
    let recent: [Node]
    let folders: [Node]
}

struct ChangeItem: Codable, Hashable {
    let seq: Int64
    let nodeId: String
    let op: String
    let at: String
    let node: Node?

    enum CodingKeys: String, CodingKey {
        case seq, op, at, node
        case nodeId = "node_id"
    }
}

struct ChangesResponse: Codable {
    let changes: [ChangeItem]
    let cursor: Int64
    let more: Bool
}

struct ZipResponse: Codable {
    let download: String
    let name: String
    let size: Int64
}

// MARK: - Yükleme

struct UploadStartBody: Codable, Equatable {
    let filename: String
    let size: Int64
    let parentId: String?
    let sha256: String?
    let onConflict: String?
    /// Dosyanın özgün tarihi (ISO-8601 UTC). Sunucu yalnız dosyanın içinde tarih yoksa kullanır (§3.1 `client`).
    let modifiedAt: String?

    init(filename: String, size: Int64, parentId: String?, sha256: String?, onConflict: String?, modifiedAt: String? = nil) {
        self.filename = filename
        self.size = size
        self.parentId = parentId
        self.sha256 = sha256
        self.onConflict = onConflict
        self.modifiedAt = modifiedAt
    }

    enum CodingKeys: String, CodingKey {
        case filename, size, sha256
        case parentId = "parent_id"
        case onConflict = "on_conflict"
        case modifiedAt = "modified_at"
    }
}

struct UploadComplete: Codable {
    /// created | versioned | unchanged | renamed | conflict_copy
    let status: String
    let node: Node
}

/// POST uploads → 201 {id, chunk_size, received} ya da (aynı içerik zaten varsa) 200 {id:null, complete}.
struct UploadStart: Codable {
    let id: String?
    let chunkSize: Int64?
    let received: Int64?
    let complete: UploadComplete?

    enum CodingKeys: String, CodingKey {
        case id, received, complete
        case chunkSize = "chunk_size"
    }
}

/// PUT uploads/{id} → {received} (+complete), GET uploads/{id} → {received}
struct UploadProgressResponse: Codable {
    let received: Int64
    let complete: UploadComplete?
}

// MARK: - Bağlantıyla paylaşım

struct LinkShare: Codable, Identifiable, Hashable {
    let id: Int
    let nodeId: String
    let nodeName: String?
    let nodeKind: String?
    let hasPassword: Bool
    let expiresAt: String?
    let allowDownload: Bool
    let revokedAt: String?
    let lastAccessAt: String?
    let accessCount: Int
    let createdAt: String

    enum CodingKeys: String, CodingKey {
        case id
        case nodeId = "node_id"
        case nodeName = "node_name"
        case nodeKind = "node_kind"
        case hasPassword = "has_password"
        case expiresAt = "expires_at"
        case allowDownload = "allow_download"
        case revokedAt = "revoked_at"
        case lastAccessAt = "last_access_at"
        case accessCount = "access_count"
        case createdAt = "created_at"
    }
}

struct LinkSharesResponse: Codable {
    let shares: [LinkShare]
}

/// POST shares → {share, url} (bağlantı yalnız oluşturulurken bir kez döner)
struct LinkShareCreated: Codable {
    let share: LinkShare
    let url: String
}

struct LinkShareEnvelope: Codable {
    let share: LinkShare
}

struct LinkShareBody: Codable, Equatable {
    let nodeId: String
    /// nil = süresiz; 1, 7, 30, 90, 365
    let expiresInDays: Int?
    let password: String?
    let allowDownload: Bool

    enum CodingKeys: String, CodingKey {
        case password
        case nodeId = "node_id"
        case expiresInDays = "expires_in_days"
        case allowDownload = "allow_download"
    }

    func encode(to encoder: Encoder) throws {
        var c = encoder.container(keyedBy: CodingKeys.self)
        try c.encode(nodeId, forKey: .nodeId)
        try c.encode(expiresInDays, forKey: .expiresInDays) // null = süresiz (açıkça gönderilir)
        if let password, !password.isEmpty { try c.encode(password, forKey: .password) }
        try c.encode(allowDownload, forKey: .allowDownload)
    }

    static let expiryChoices: [Int?] = [nil, 1, 7, 30, 90, 365]
}

// MARK: - Kişilerle paylaşım (spec §4)

struct Member: Codable, Identifiable, Hashable {
    let userId: Int
    let name: String
    let email: String
    let role: String
    let inheritedFrom: String?

    var id: Int { userId }
    var access: NodeAccess { NodeAccess(rawValue: role) ?? .viewer }
    var isInherited: Bool { inheritedFrom != nil }

    enum CodingKeys: String, CodingKey {
        case name, email, role
        case userId = "user_id"
        case inheritedFrom = "inherited_from"
    }
}

struct MembersResponse: Codable {
    let owner: NodeOwner
    let members: [Member]
}

struct MemberEnvelope: Codable {
    let member: Member
}

struct MemberAddBody: Codable, Equatable {
    let email: String
    let role: String
}

struct RoleBody: Codable, Equatable {
    let role: String
}

// MARK: - Yorumlar, etkinlik (spec §4)

struct CommentUser: Codable, Hashable {
    let id: Int
    let name: String
}

struct Comment: Codable, Identifiable, Hashable {
    let id: Int
    let user: CommentUser
    let body: String
    let createdAt: String

    enum CodingKeys: String, CodingKey {
        case id, user, body
        case createdAt = "created_at"
    }
}

struct CommentsResponse: Codable {
    let comments: [Comment]
}

struct CommentEnvelope: Codable {
    let comment: Comment
}

struct CommentBody: Codable, Equatable {
    let body: String
    static let maxLength = 4000
}

struct ActivityItem: Codable, Hashable {
    let at: String
    let user: CommentUser?
    let action: String
    let detail: String?
}

struct ActivityResponse: Codable {
    let activity: [ActivityItem]
}

// MARK: - Metin belgesi, kısayol (spec §4)

struct TextContentResponse: Codable {
    let content: String
    let node: Node
}

struct ShortcutBody: Codable, Equatable {
    let targetId: String
    let parentId: String?

    enum CodingKeys: String, CodingKey {
        case targetId = "target_id"
        case parentId = "parent_id"
    }

    func encode(to encoder: Encoder) throws {
        var c = encoder.container(keyedBy: CodingKeys.self)
        try c.encode(targetId, forKey: .targetId)
        try c.encode(parentId, forKey: .parentId)
    }
}

// MARK: - İstek gövdeleri

struct CreateFolderBody: Codable, Equatable {
    let parentId: String?
    let name: String

    enum CodingKeys: String, CodingKey {
        case name
        case parentId = "parent_id"
    }
}

struct IdsBody: Codable, Equatable {
    let ids: [String]
}

struct IdsParentBody: Codable, Equatable {
    let ids: [String]
    let parentId: String?

    enum CodingKeys: String, CodingKey {
        case ids
        case parentId = "parent_id"
    }

    /// parent_id her zaman gönderilir (null = kök).
    func encode(to encoder: Encoder) throws {
        var c = encoder.container(keyedBy: CodingKeys.self)
        try c.encode(ids, forKey: .ids)
        try c.encode(parentId, forKey: .parentId)
    }
}

/// PATCH nodes/{id}. `parent_id` anahtarı yalnız taşımada gönderilir (null = kök).
struct NodePatch: Encodable, Equatable {
    var name: String?
    var isStarred: Bool?
    var color: String?
    var description: String?
    var ifVersion: Int?
    /// nil = taşıma yok; .some(nil) = köke taşı; .some(id) = klasöre taşı.
    var moveTo: String??

    init(name: String? = nil, isStarred: Bool? = nil, color: String? = nil, description: String? = nil,
         ifVersion: Int? = nil, moveTo: String?? = nil) {
        self.name = name
        self.isStarred = isStarred
        self.color = color
        self.description = description
        self.ifVersion = ifVersion
        self.moveTo = moveTo
    }

    enum CodingKeys: String, CodingKey {
        case name, color, description
        case isStarred = "is_starred"
        case ifVersion = "if_version"
        case parentId = "parent_id"
    }

    func encode(to encoder: Encoder) throws {
        var c = encoder.container(keyedBy: CodingKeys.self)
        try c.encodeIfPresent(name, forKey: .name)
        try c.encodeIfPresent(isStarred, forKey: .isStarred)
        try c.encodeIfPresent(color, forKey: .color)
        try c.encodeIfPresent(description, forKey: .description)
        try c.encodeIfPresent(ifVersion, forKey: .ifVersion)
        if let moveTo { try c.encode(moveTo, forKey: .parentId) }
    }
}
