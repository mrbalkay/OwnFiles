import Foundation

/// Depolama grafiğinin modeli (web'deki storage-chart.js ile aynı kurallar).
/// Kapasite: kota varsa kota; kota yoksa ve yönetici disk bilgisi geldiyse sunucu diski; yoksa kapasite yok.
struct StorageChartModel: Equatable {
    enum Basis: Equatable { case quota, disk, none }

    struct Segment: Identifiable, Equatable {
        enum Kind: String { case files, versions, trash, other }
        let kind: Kind
        let bytes: Int64
        var id: String { kind.rawValue }
        var label: String {
            switch kind {
            case .files: return "Dosyalar"
            case .versions: return "Eski sürümler"
            case .trash: return "Çöp kutusu"
            case .other: return "Diğer veriler"
            }
        }
    }

    let basis: Basis
    let used: Int64
    let capacity: Int64?
    let free: Int64?
    let segments: [Segment]
    let disk: DiskInfo?

    init(_ u: UsageResponse) {
        used = max(0, u.usedBytes)
        let trash = max(0, u.trashBytes ?? 0)
        let ver = max(0, u.versionsBytes ?? 0)
        var segs: [Segment] = [
            Segment(kind: .files, bytes: max(0, used - trash - ver)),
            Segment(kind: .versions, bytes: ver),
            Segment(kind: .trash, bytes: trash),
        ]
        let d = (u.disk?.totalBytes ?? 0) > 0 ? u.disk : nil
        disk = d
        if let q = u.quotaBytes, q > 0 {
            basis = .quota; capacity = q; free = max(0, q - used)
        } else if let d {
            basis = .disk; capacity = d.totalBytes; free = max(0, d.freeBytes)
            let other = max(0, d.totalBytes - d.freeBytes - used)
            if other > 0 { segs.append(Segment(kind: .other, bytes: other)) }
        } else {
            basis = .none; capacity = nil; free = nil
        }
        segments = segs
    }

    /// Doluluk oranı 0...1 (kapasite yoksa nil).
    var fraction: Double? {
        guard let capacity, capacity > 0, let free else { return nil }
        return min(1, max(0, Double(capacity - free) / Double(capacity)))
    }

    var isWarning: Bool { (fraction ?? 0) >= 0.9 }

    /// Grafikte gösterilecek (sıfır olmayan) bölümler.
    var visibleSegments: [Segment] { segments.filter { $0.bytes > 0 } }
}
