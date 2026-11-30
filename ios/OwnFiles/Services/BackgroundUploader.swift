import Foundation

/// Arka plan URLSession'ı (OwnMemories'teki gibi): parçalar dosyadan yüklenir; uygulama askıya alınsa da sistem
/// gönderimi tamamlar. Uygulama kapalıyken biten parçanın sonucu kaybolabilir; yükleme yöneticisi
/// `GET uploads/{id}` ile sunucudaki bayt sayısını okuyup kaldığı yerden devam eder.
final class BackgroundUploader: NSObject, URLSessionDataDelegate {
    static let shared = BackgroundUploader()
    static let identifier = "net.balkay.ownfiles.upload"

    private var backgroundCompletions: [() -> Void] = []
    private var continuations: [Int: CheckedContinuation<(Data, URLResponse), Error>] = [:]
    private var progressHandlers: [Int: (Int64) -> Void] = [:]
    private var buffers: [Int: Data] = [:]
    private let lock = NSLock()

    lazy var session: URLSession = {
        let c = URLSessionConfiguration.background(withIdentifier: Self.identifier)
        c.isDiscretionary = false
        c.sessionSendsLaunchEvents = true
        c.timeoutIntervalForRequest = 300
        return URLSession(configuration: c, delegate: self, delegateQueue: nil)
    }()

    func reconnect() { _ = session }

    func addBackgroundCompletion(_ handler: @escaping () -> Void) {
        lock.lock()
        backgroundCompletions.append(handler)
        lock.unlock()
    }

    /// Dosyayı yükler ve yanıtı bekler; `progress` gönderilen bayt sayısıyla (arka plan kuyruğunda) çağrılır.
    func upload(_ request: URLRequest, fromFile file: URL, progress: ((Int64) -> Void)? = nil) async throws -> (Data, URLResponse) {
        try Task.checkCancellation()
        let task = session.uploadTask(with: request, fromFile: file)
        let id = task.taskIdentifier
        return try await withTaskCancellationHandler {
            try await withCheckedThrowingContinuation { cont in
                lock.lock()
                continuations[id] = cont
                if let progress { progressHandlers[id] = progress }
                lock.unlock()
                task.resume()
                if Task.isCancelled { task.cancel() }
            }
        } onCancel: {
            task.cancel()
        }
    }

    func cancelAll() {
        session.getAllTasks { tasks in tasks.forEach { $0.cancel() } }
    }

    func urlSession(_ session: URLSession, task: URLSessionTask, didSendBodyData bytesSent: Int64, totalBytesSent: Int64, totalBytesExpectedToSend: Int64) {
        lock.lock()
        let h = progressHandlers[task.taskIdentifier]
        lock.unlock()
        h?(totalBytesSent)
    }

    func urlSession(_ session: URLSession, dataTask: URLSessionDataTask, didReceive data: Data) {
        lock.lock()
        buffers[dataTask.taskIdentifier, default: Data()].append(data)
        lock.unlock()
    }

    func urlSession(_ session: URLSession, task: URLSessionTask, didCompleteWithError error: Error?) {
        lock.lock()
        let cont = continuations.removeValue(forKey: task.taskIdentifier)
        let data = buffers.removeValue(forKey: task.taskIdentifier) ?? Data()
        progressHandlers.removeValue(forKey: task.taskIdentifier)
        lock.unlock()
        guard let cont else { return } // önceki çalıştırmadan kalan görev: sonuç sunucudan okunur
        if let error {
            cont.resume(throwing: error)
        } else if let resp = task.response {
            cont.resume(returning: (data, resp))
        } else {
            cont.resume(throwing: URLError(.badServerResponse))
        }
    }

    func urlSessionDidFinishEvents(forBackgroundURLSession session: URLSession) {
        DispatchQueue.main.async {
            self.lock.lock()
            let handlers = self.backgroundCompletions
            self.backgroundCompletions = []
            self.lock.unlock()
            handlers.forEach { $0() }
            Task { @MainActor in UploadManager.shared.resume() }
        }
    }
}
