import Foundation

/// Paylaşım uzantısının ("OwnFiles'a kaydet") yükleyemediği dosyaları uygulamaya devrettiği gelen kutusu.
/// App Group kapsayıcısındaki bir klasördür: her öğe bir dosya + `<id>.json` künyesidir. Künye dosyadan sonra
/// (atomik) yazılır; yarım kalan öğe görünmez. Uygulama etkinleşince öğeleri yükleme kuyruğuna taşır.
struct ShareInboxEntry: Codable, Equatable, Identifiable {
    let id: String
    let localName: String
    let filename: String
    /// Hedef klasör; nil = Dosyalarım (kök).
    let parentId: String?
    let createdAt: Date
}

struct ShareInbox {
    let directory: URL

    /// Dosyayı gelen kutusuna taşır ve künyesini yazar.
    @discardableResult
    func add(file: URL, filename: String, parentId: String?, now: Date = Date()) throws -> ShareInboxEntry {
        let fm = FileManager.default
        try fm.createDirectory(at: directory, withIntermediateDirectories: true)
        let id = UUID().uuidString
        let ext = (filename as NSString).pathExtension
        let localName = ext.isEmpty ? id + ".data" : id + "." + ext
        let dest = directory.appendingPathComponent(localName)
        do {
            try fm.moveItem(at: file, to: dest)
        } catch {
            try fm.copyItem(at: file, to: dest)
            try? fm.removeItem(at: file)
        }
        let entry = ShareInboxEntry(id: id, localName: localName, filename: filename, parentId: parentId, createdAt: now)
        let enc = JSONEncoder()
        enc.dateEncodingStrategy = .secondsSince1970
        try enc.encode(entry).write(to: manifestURL(id), options: .atomic)
        return entry
    }

    /// Bekleyen öğeler, en eski önce. Dosyası kaybolmuş künyeler silinir.
    func pending() -> [ShareInboxEntry] {
        let fm = FileManager.default
        guard let names = try? fm.contentsOfDirectory(atPath: directory.path) else { return [] }
        let dec = JSONDecoder()
        dec.dateDecodingStrategy = .secondsSince1970
        var out: [ShareInboxEntry] = []
        for name in names where name.hasSuffix(".json") {
            let url = directory.appendingPathComponent(name)
            guard let data = try? Data(contentsOf: url), let e = try? dec.decode(ShareInboxEntry.self, from: data) else {
                try? fm.removeItem(at: url)
                continue
            }
            if fm.fileExists(atPath: fileURL(e).path) {
                out.append(e)
            } else {
                try? fm.removeItem(at: url)
            }
        }
        return out.sorted { ($0.createdAt, $0.id) < ($1.createdAt, $1.id) }
    }

    func fileURL(_ entry: ShareInboxEntry) -> URL {
        directory.appendingPathComponent(entry.localName)
    }

    func remove(_ entry: ShareInboxEntry) {
        try? FileManager.default.removeItem(at: manifestURL(entry.id))
        try? FileManager.default.removeItem(at: fileURL(entry))
    }

    private func manifestURL(_ id: String) -> URL {
        directory.appendingPathComponent(id + ".json")
    }

    /// Başka uygulamadan gelen ad: yol ayırıcıları "-" olur, boş/"."/".." → "Dosya", uzantısı yoksa türün uzantısı
    /// eklenir, 255 karakteri aşarsa uzantı korunarak kısaltılır.
    static func cleanName(_ raw: String?, typeExtension: String?) -> String {
        var name = (raw ?? "").trimmingCharacters(in: .whitespacesAndNewlines)
        for ch in ["/", "\\", ":"] { name = name.replacingOccurrences(of: ch, with: "-") }
        name = String(name.unicodeScalars.filter { !CharacterSet.controlCharacters.contains($0) }.map(Character.init))
        if name.isEmpty || name == "." || name == ".." { name = "Dosya" }
        if (name as NSString).pathExtension.isEmpty, let ext = typeExtension, !ext.isEmpty {
            name += "." + ext
        }
        if name.count > 255 {
            let ext = (name as NSString).pathExtension
            let suffix = ext.isEmpty ? "" : "." + ext
            name = String(name.prefix(255 - suffix.count)) + suffix
        }
        return name
    }
}
