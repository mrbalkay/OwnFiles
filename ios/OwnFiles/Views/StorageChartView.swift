import Charts
import SwiftUI
import UIKit

/// Depolama kartı: ince halkalı donut (Swift Charts), ortada doluluk, yanında kırılım listesi.
/// Web'deki depolama grafiğiyle aynı renkler ve kurallar; dokununca ya da sürükleyince bölüm vurgulanır.
struct StorageChartView: View {
    let usage: UsageResponse
    private var model: StorageChartModel { StorageChartModel(usage) }
    @State private var angle: Double?
    @State private var selected: String?

    private struct Slice: Identifiable {
        let id: String
        let label: String
        let bytes: Int64
        let color: Color
    }

    private var slices: [Slice] {
        var s = model.visibleSegments.map { Slice(id: $0.id, label: $0.label, bytes: $0.bytes, color: Self.color($0.kind)) }
        if let free = model.free, free > 0 { s.append(Slice(id: "free", label: "Kalan", bytes: free, color: Self.track)) }
        return s
    }

    var body: some View {
        let m = model
        HStack(alignment: .center, spacing: 20) {
            ring(m)
                .frame(width: 128, height: 128)
            VStack(alignment: .leading, spacing: 8) {
                header(m)
                VStack(spacing: 2) {
                    ForEach(m.segments) { seg in
                        row(id: seg.id, color: Self.color(seg.kind), label: seg.label, bytes: seg.bytes)
                    }
                    if let free = m.free {
                        row(id: "free", color: Self.track, label: "Kalan", bytes: free, outlined: true)
                    }
                }
                if m.basis == .quota, let d = m.disk { diskLine(d) }
            }
        }
        .padding(.vertical, 6)
        .onChange(of: angle) { _, v in selected = v.flatMap(slice(at:))?.id }
        .accessibilityElement(children: .combine)
    }

    // MARK: - Parçalar

    private func ring(_ m: StorageChartModel) -> some View {
        let sel = slices.first { $0.id == selected }
        return Chart(slices) { s in
            SectorMark(
                angle: .value("Bayt", Double(s.bytes)),
                innerRadius: .ratio(0.8),
                outerRadius: .ratio(s.id == selected ? 1.0 : 0.94),
                angularInset: slices.count > 1 ? 1.2 : 0
            )
            .cornerRadius(2)
            .foregroundStyle(s.color)
            .opacity(selected == nil || selected == s.id || s.id == "free" ? 1 : 0.3)
        }
        .chartLegend(.hidden)
        .chartAngleSelection(value: $angle)
        .chartBackground { _ in
            VStack(spacing: 0) {
                if let sel {
                    Text(ByteFormat.string(sel.bytes)).font(.system(.headline, design: .rounded)).monospacedDigit()
                    Text(sel.label).font(.caption2).foregroundStyle(.secondary)
                } else if let f = m.fraction {
                    Text("%\(Int((f * 100).rounded()))")
                        .font(.system(size: 26, weight: .semibold, design: .rounded)).monospacedDigit()
                        .foregroundStyle(m.isWarning ? Color.red : Color.primary)
                    Text("dolu").font(.caption).foregroundStyle(.secondary)
                } else {
                    Text(ByteFormat.string(m.used)).font(.system(.headline, design: .rounded)).monospacedDigit()
                    Text("kullanılıyor").font(.caption2).foregroundStyle(.secondary)
                }
            }
            .lineLimit(1)
            .minimumScaleFactor(0.7)
            .padding(.horizontal, 22)
        }
        .animation(.easeOut(duration: 0.15), value: selected)
    }

    private func header(_ m: StorageChartModel) -> some View {
        VStack(alignment: .leading, spacing: 1) {
            HStack(alignment: .firstTextBaseline, spacing: 4) {
                Text(ByteFormat.string(m.used)).font(.system(.title3, design: .rounded).weight(.semibold)).monospacedDigit()
                if m.basis == .quota, let c = m.capacity {
                    Text("/ \(ByteFormat.string(c))").font(.subheadline).foregroundStyle(.secondary)
                }
            }
            switch m.basis {
            case .disk: Text("Kota yok · sunucu diski \(ByteFormat.string(m.capacity ?? 0))").font(.caption2).foregroundStyle(.secondary)
            case .none: Text("Kota tanımlı değil").font(.caption2).foregroundStyle(.secondary)
            case .quota: EmptyView()
            }
        }
    }

    private func row(id: String, color: Color, label: String, bytes: Int64, outlined: Bool = false) -> some View {
        HStack(spacing: 8) {
            RoundedRectangle(cornerRadius: 2.5)
                .fill(color)
                .overlay { if outlined { RoundedRectangle(cornerRadius: 2.5).strokeBorder(.secondary, lineWidth: 1) } }
                .frame(width: 9, height: 9)
            Text(label).font(.footnote).foregroundStyle(outlined ? Color.secondary : Color.primary)
            Spacer(minLength: 6)
            Text(ByteFormat.string(bytes)).font(.footnote.weight(.semibold)).monospacedDigit()
                .foregroundStyle(outlined ? Color.secondary : Color.primary)
        }
        .padding(.vertical, 2)
        .padding(.horizontal, 6)
        .background(RoundedRectangle(cornerRadius: 6).fill(selected == id ? Color.secondary.opacity(0.12) : .clear))
        .padding(.horizontal, -6)
        .contentShape(Rectangle())
        .onTapGesture { selected = selected == id ? nil : id }
    }

    private func diskLine(_ d: DiskInfo) -> some View {
        let f = d.totalBytes > 0 ? Double(d.totalBytes - d.freeBytes) / Double(d.totalBytes) : 0
        return VStack(alignment: .leading, spacing: 4) {
            Text("Sunucu diski: \(ByteFormat.string(d.freeBytes)) boş / \(ByteFormat.string(d.totalBytes))")
                .font(.caption2).foregroundStyle(.secondary)
            ProgressView(value: min(1, max(0, f))).tint(f >= 0.9 ? .red : Self.color(.other))
        }
        .padding(.top, 4)
    }

    private func slice(at value: Double) -> Slice? {
        var acc: Double = 0
        for s in slices {
            acc += Double(s.bytes)
            if value <= acc { return s.id == "free" ? nil : s }
        }
        return nil
    }

    // MARK: - Renkler (doğrulanmış sabit sıra: mavi, turkuaz, turuncu; açık/koyu ayrı tonlar)

    static func color(_ kind: StorageChartModel.Segment.Kind) -> Color {
        switch kind {
        case .files: return dynamic(light: 0x257de0, dark: 0x338ced)
        case .versions: return dynamic(light: 0x00b894, dark: 0x00a888)
        case .trash: return dynamic(light: 0xf47230, dark: 0xe76624)
        case .other: return dynamic(light: 0xb4bac3, dark: 0x555b64)
        }
    }

    static let track = Color(uiColor: .tertiarySystemFill)

    private static func dynamic(light: UInt32, dark: UInt32) -> Color {
        func ui(_ v: UInt32) -> UIColor {
            UIColor(red: CGFloat((v >> 16) & 0xff) / 255, green: CGFloat((v >> 8) & 0xff) / 255, blue: CGFloat(v & 0xff) / 255, alpha: 1)
        }
        return Color(uiColor: UIColor { $0.userInterfaceStyle == .dark ? ui(dark) : ui(light) })
    }
}
