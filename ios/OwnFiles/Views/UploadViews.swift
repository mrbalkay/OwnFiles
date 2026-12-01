import SwiftUI
import PhotosUI
import Photos
import UniformTypeIdentifiers
import UIKit
import VisionKit

/// "+" menüsündeki kaynaklar (M6, M7).
enum AddSource: String, Identifiable {
    case newFolder, photos, files, camera, scan
    var id: String { rawValue }
}

struct AddMenu: View {
    @Binding var selection: AddSource?

    var body: some View {
        Menu {
            Button { selection = .newFolder } label: { Label("Yeni klasör", systemImage: "folder.badge.plus") }
            Section("Yükle") {
                Button { selection = .photos } label: { Label("Fotoğraflar ve videolar", systemImage: "photo.on.rectangle") }
                Button { selection = .files } label: { Label("Dosyalar'dan", systemImage: "doc") }
                if UIImagePickerController.isSourceTypeAvailable(.camera) {
                    Button { selection = .camera } label: { Label("Kamera", systemImage: "camera") }
                }
                if VNDocumentCameraViewController.isSupported {
                    Button { selection = .scan } label: { Label("Belge tara", systemImage: "doc.viewfinder") }
                }
            }
        } label: {
            Image(systemName: "plus.circle.fill").font(.title3)
        }
        .accessibilityLabel("Yeni")
    }
}

/// Fotoğraflar'dan seçilen dosya (özgün kodlama korunur; geçici kopya taşınarak kuyruğa girer).
struct PickedMedia: Transferable {
    let url: URL

    static var transferRepresentation: some TransferRepresentation {
        FileRepresentation(importedContentType: .movie) { received in
            PickedMedia(url: try PickedMedia.copyToTemp(received.file))
        }
        FileRepresentation(importedContentType: .image) { received in
            PickedMedia(url: try PickedMedia.copyToTemp(received.file))
        }
    }

    static func copyToTemp(_ file: URL) throws -> URL {
        let dir = FileManager.default.temporaryDirectory.appendingPathComponent(UUID().uuidString, isDirectory: true)
        try FileManager.default.createDirectory(at: dir, withIntermediateDirectories: true)
        let dest = dir.appendingPathComponent(file.lastPathComponent)
        try FileManager.default.copyItem(at: file, to: dest)
        return dest
    }
}

/// Fotoğraflar kitaplığındaki öğenin çekim tarihi. Kitaplık izni (tam ya da sınırlı) yoksa izin istenmez, nil döner.
enum PhotoDates {
    static func creationDate(of item: PhotosPickerItem) -> Date? {
        guard let id = item.itemIdentifier else { return nil }
        let status = PHPhotoLibrary.authorizationStatus(for: .readWrite)
        guard status == .authorized || status == .limited else { return nil }
        let assets = PHAsset.fetchAssets(withLocalIdentifiers: [id], options: nil)
        return assets.firstObject?.creationDate
    }
}

enum UploadNames {
    static func stamp(_ date: Date = Date()) -> String {
        let f = DateFormatter()
        f.locale = Locale(identifier: "en_US_POSIX")
        f.dateFormat = "yyyy-MM-dd HH.mm.ss"
        return f.string(from: date)
    }
}

struct UploadSourcesModifier: ViewModifier {
    @Binding var source: AddSource?
    let parentId: String?
    @EnvironmentObject private var session: Session
    @State private var photoItems: [PhotosPickerItem] = []
    @State private var folderName = ""
    @State private var error: String?
    @State private var busy: String?

    private func binding(_ kind: AddSource) -> Binding<Bool> {
        Binding(get: { source == kind }, set: { if !$0 && source == kind { source = nil } })
    }

    func body(content: Content) -> some View {
        content
            // photoLibrary: .shared() → seçilen öğenin kimliği gelir; kitaplık izni varsa çekim tarihi PHAsset'ten okunur.
            .photosPicker(isPresented: binding(.photos), selection: $photoItems, maxSelectionCount: nil,
                          matching: .any(of: [.images, .videos]), preferredItemEncoding: .current, photoLibrary: .shared())
            .fileImporter(isPresented: binding(.files), allowedContentTypes: [.item], allowsMultipleSelection: true) { result in
                importFiles(result)
            }
            .fullScreenCover(isPresented: binding(.camera)) {
                CameraPicker { result in cameraResult(result) }.ignoresSafeArea()
            }
            .fullScreenCover(isPresented: binding(.scan)) {
                DocumentScanner { pages in scanResult(pages) }.ignoresSafeArea()
            }
            .alert("Yeni klasör", isPresented: binding(.newFolder)) {
                TextField("Klasör adı", text: $folderName)
                Button("İptal", role: .cancel) { folderName = "" }
                Button("Oluştur") { createFolder() }
            }
            .onChange(of: photoItems) { _, items in
                guard !items.isEmpty else { return }
                photoItems = []
                Task { await importPhotos(items) }
            }
            .overlay { if let busy { BusyOverlay(text: busy) } }
            .errorAlert($error)
    }

    private func createFolder() {
        let name = folderName.trimmingCharacters(in: .whitespacesAndNewlines)
        folderName = ""
        guard !name.isEmpty else { return }
        if let p = NameRules.problem(name) { error = p; return }
        guard let client = session.client else { return }
        Task {
            do {
                try await client.createFolder(parent: parentId, name: name)
                notifyChanged()
            } catch {
                self.error = error.localizedDescription
            }
        }
    }

    private func importPhotos(_ items: [PhotosPickerItem]) async {
        busy = "Fotoğraflar hazırlanıyor…"
        defer { busy = nil }
        var failed = 0
        for item in items {
            // Çekim tarihi (izin yoksa nil; sunucu tarihi dosyanın EXIF/QuickTime bilgisinden yine çıkarır).
            let taken = PhotoDates.creationDate(of: item)
            do {
                if let media = try await item.loadTransferable(type: PickedMedia.self) {
                    try UploadManager.shared.enqueue(file: media.url, parentId: parentId, move: true, modifiedAt: taken)
                } else if let data = try await item.loadTransferable(type: Data.self) {
                    let ext = item.supportedContentTypes.first?.preferredFilenameExtension ?? "jpg"
                    let name = "Fotoğraf \(UploadNames.stamp(taken ?? Date())).\(ext)"
                    try UploadManager.shared.enqueue(data: data, filename: name, parentId: parentId, modifiedAt: taken)
                } else {
                    failed += 1
                }
            } catch {
                failed += 1
            }
        }
        if failed > 0 { error = "\(failed) öğe Fotoğraflar'dan alınamadı (iCloud'dan indirilemiyor olabilir)." }
    }

    private func importFiles(_ result: Result<[URL], Error>) {
        switch result {
        case let .success(urls):
            for url in urls {
                let scoped = url.startAccessingSecurityScopedResource()
                defer { if scoped { url.stopAccessingSecurityScopedResource() } }
                do {
                    // Dosyanın Dosyalar'daki tarihi (kopyalamadan önce okunur).
                    try UploadManager.shared.enqueue(file: url, parentId: parentId, modifiedAt: UploadManager.fileDate(of: url))
                } catch {
                    self.error = "\(url.lastPathComponent) okunamadı: \(error.localizedDescription)"
                }
            }
        case let .failure(e):
            error = e.localizedDescription
        }
    }

    private func cameraResult(_ result: CameraPicker.Result) {
        source = nil
        do {
            switch result {
            case let .photo(image):
                guard let data = image.jpegData(compressionQuality: 0.9) else { return }
                try UploadManager.shared.enqueue(data: data, filename: "Fotoğraf \(UploadNames.stamp()).jpg", parentId: parentId, modifiedAt: Date())
            case let .video(url):
                let ext = url.pathExtension.isEmpty ? "mov" : url.pathExtension
                try UploadManager.shared.enqueue(file: url, filename: "Video \(UploadNames.stamp()).\(ext)", parentId: parentId, modifiedAt: Date())
            case .cancelled:
                break
            }
        } catch {
            self.error = error.localizedDescription
        }
    }

    private func scanResult(_ pages: [UIImage]) {
        source = nil
        guard !pages.isEmpty else { return }
        let data = DocumentScanner.pdf(from: pages)
        do {
            try UploadManager.shared.enqueue(data: data, filename: "Taranan belge \(UploadNames.stamp()).pdf", parentId: parentId, modifiedAt: Date())
        } catch {
            self.error = error.localizedDescription
        }
    }
}

extension View {
    func uploadSources(_ source: Binding<AddSource?>, parentId: String?) -> some View {
        modifier(UploadSourcesModifier(source: source, parentId: parentId))
    }
}

// MARK: - Kamera

struct CameraPicker: UIViewControllerRepresentable {
    enum Result {
        case photo(UIImage)
        case video(URL)
        case cancelled
    }

    let onFinish: (Result) -> Void

    func makeCoordinator() -> Coordinator { Coordinator(onFinish: onFinish) }

    func makeUIViewController(context: Context) -> UIImagePickerController {
        let p = UIImagePickerController()
        p.sourceType = .camera
        p.mediaTypes = [UTType.image.identifier, UTType.movie.identifier]
        p.videoQuality = .typeHigh
        p.delegate = context.coordinator
        return p
    }

    func updateUIViewController(_ controller: UIImagePickerController, context: Context) {}

    final class Coordinator: NSObject, UIImagePickerControllerDelegate, UINavigationControllerDelegate {
        let onFinish: (Result) -> Void
        init(onFinish: @escaping (Result) -> Void) { self.onFinish = onFinish }

        func imagePickerController(_ picker: UIImagePickerController, didFinishPickingMediaWithInfo info: [UIImagePickerController.InfoKey: Any]) {
            if let url = info[.mediaURL] as? URL {
                onFinish(.video(url))
            } else if let image = info[.originalImage] as? UIImage {
                onFinish(.photo(image))
            } else {
                onFinish(.cancelled)
            }
        }

        func imagePickerControllerDidCancel(_ picker: UIImagePickerController) {
            onFinish(.cancelled)
        }
    }
}

// MARK: - Belge tarama (VisionKit → PDF)

struct DocumentScanner: UIViewControllerRepresentable {
    let onFinish: ([UIImage]) -> Void

    func makeCoordinator() -> Coordinator { Coordinator(onFinish: onFinish) }

    func makeUIViewController(context: Context) -> VNDocumentCameraViewController {
        let c = VNDocumentCameraViewController()
        c.delegate = context.coordinator
        return c
    }

    func updateUIViewController(_ controller: VNDocumentCameraViewController, context: Context) {}

    /// Sayfaları A4 genişliğine (595 pt) ölçekleyip tek PDF yapar.
    static func pdf(from pages: [UIImage]) -> Data {
        let width: CGFloat = 595
        let first = pages[0]
        let firstRect = CGRect(x: 0, y: 0, width: width, height: width * first.size.height / max(first.size.width, 1))
        let renderer = UIGraphicsPDFRenderer(bounds: firstRect)
        return renderer.pdfData { ctx in
            for page in pages {
                let rect = CGRect(x: 0, y: 0, width: width, height: width * page.size.height / max(page.size.width, 1))
                ctx.beginPage(withBounds: rect, pageInfo: [:])
                page.draw(in: rect)
            }
        }
    }

    final class Coordinator: NSObject, VNDocumentCameraViewControllerDelegate {
        let onFinish: ([UIImage]) -> Void
        init(onFinish: @escaping ([UIImage]) -> Void) { self.onFinish = onFinish }

        func documentCameraViewController(_ controller: VNDocumentCameraViewController, didFinishWith scan: VNDocumentCameraScan) {
            var pages: [UIImage] = []
            for i in 0..<scan.pageCount { pages.append(scan.imageOfPage(at: i)) }
            onFinish(pages)
        }

        func documentCameraViewControllerDidCancel(_ controller: VNDocumentCameraViewController) {
            onFinish([])
        }

        func documentCameraViewController(_ controller: VNDocumentCameraViewController, didFailWithError error: Error) {
            onFinish([])
        }
    }
}

// MARK: - Yükleme durumu

struct UploadBanner: View {
    let onTap: () -> Void
    @EnvironmentObject private var uploads: UploadManager

    var body: some View {
        Button(action: onTap) {
            HStack(spacing: 10) {
                if let err = uploads.lastError, !uploads.isRunning {
                    Image(systemName: "wifi.exclamationmark").foregroundStyle(.orange)
                    Text(err).font(.footnote).lineLimit(2)
                    Spacer()
                    Text("Yeniden dene").font(.footnote.bold())
                } else {
                    ProgressView(value: uploads.totalProgress).frame(width: 60)
                    Text("\(uploads.activeJobs.count) dosya yükleniyor").font(.footnote)
                    Spacer()
                    Text("%\(Int(uploads.totalProgress * 100))").font(.footnote.monospacedDigit()).foregroundStyle(.secondary)
                }
            }
            .padding(.horizontal, 14)
            .padding(.vertical, 10)
            .background(.regularMaterial, in: RoundedRectangle(cornerRadius: 14))
            .shadow(color: .black.opacity(0.12), radius: 6, y: 2)
        }
        .buttonStyle(.plain)
    }
}

struct UploadsView: View {
    @EnvironmentObject private var uploads: UploadManager
    @Environment(\.dismiss) private var dismiss

    var body: some View {
        NavigationStack {
            List {
                if let err = uploads.lastError {
                    Section {
                        Label(err, systemImage: "wifi.exclamationmark").foregroundStyle(.orange)
                        Button("Yeniden dene") { uploads.resume() }
                    }
                }
                if uploads.jobs.isEmpty {
                    ContentUnavailableView("Yükleme yok", systemImage: "arrow.up.circle", description: Text("Yüklediğiniz dosyalar burada görünür."))
                }
                ForEach(Array(uploads.jobs.reversed())) { job in
                    VStack(alignment: .leading, spacing: 6) {
                        HStack {
                            Image(systemName: FileKind.of(name: job.filename, mime: nil).symbol).foregroundStyle(.secondary)
                            Text(job.filename).lineLimit(1).truncationMode(.middle)
                            Spacer()
                            status(job)
                        }
                        if job.isActive {
                            ProgressView(value: uploads.progress(of: job))
                            Text("\(ByteFormat.string(min(job.size, job.received))) / \(ByteFormat.string(job.size))")
                                .font(.caption).foregroundStyle(.secondary)
                        }
                        if let e = job.error { Text(e).font(.caption).foregroundStyle(.red) }
                    }
                    .swipeActions {
                        Button(role: .destructive) { uploads.remove(job.id) } label: {
                            Label(job.isActive ? "İptal" : "Kaldır", systemImage: "xmark")
                        }
                        if job.state == .failed {
                            Button { uploads.retry(job.id) } label: { Label("Yeniden dene", systemImage: "arrow.clockwise") }.tint(.blue)
                        }
                    }
                }
            }
            .navigationTitle("Yüklemeler")
            .navigationBarTitleDisplayMode(.inline)
            .toolbar {
                ToolbarItem(placement: .topBarLeading) {
                    Button("Temizle") { uploads.clearFinished() }
                        .disabled(!uploads.jobs.contains { $0.state == .done || $0.state == .failed })
                }
                ToolbarItem(placement: .confirmationAction) { Button("Bitti") { dismiss() } }
            }
        }
    }

    @ViewBuilder
    private func status(_ job: UploadJob) -> some View {
        switch job.state {
        case .done: Image(systemName: "checkmark.circle.fill").foregroundStyle(.green)
        case .failed: Image(systemName: "exclamationmark.circle.fill").foregroundStyle(.red)
        case .uploading: Text("%\(Int(uploads.progress(of: job) * 100))").font(.caption.monospacedDigit()).foregroundStyle(.secondary)
        case .queued: Text("Sırada").font(.caption).foregroundStyle(.secondary)
        }
    }
}
