import UIKit

final class AppDelegate: NSObject, UIApplicationDelegate {
    func application(_ application: UIApplication, didFinishLaunchingWithOptions launchOptions: [UIApplication.LaunchOptionsKey: Any]? = nil) -> Bool {
        BackgroundUploader.shared.reconnect()
        return true
    }

    /// Arka planda biten parça yüklemeleri uygulamayı uyandırır; olaylar bitince sisteme haber verilir
    /// ve kuyruk kaldığı yerden sürer.
    func application(_ application: UIApplication, handleEventsForBackgroundURLSession identifier: String, completionHandler: @escaping () -> Void) {
        guard identifier == BackgroundUploader.identifier else { completionHandler(); return }
        BackgroundUploader.shared.addBackgroundCompletion(completionHandler)
        BackgroundUploader.shared.reconnect()
    }

    func applicationDidReceiveMemoryWarning(_ application: UIApplication) {
        Task { await ThumbnailLoader.shared.purge() }
    }
}
