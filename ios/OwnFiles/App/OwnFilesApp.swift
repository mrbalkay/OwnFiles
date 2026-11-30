import SwiftUI

@main
struct OwnFilesApp: App {
    @UIApplicationDelegateAdaptor(AppDelegate.self) private var appDelegate
    @StateObject private var session = Session.shared
    @StateObject private var uploads = UploadManager.shared
    @StateObject private var offline = OfflineStore.shared
    @StateObject private var links = LinkRouter.shared
    @Environment(\.scenePhase) private var scenePhase

    var body: some Scene {
        WindowGroup {
            RootView()
                .environmentObject(session)
                .environmentObject(uploads)
                .environmentObject(offline)
                .environmentObject(links)
                // ownfiles://pair (Kamera ile okutulan QR), ownfiles://folder|file|day|search (kardeş uygulamalardan).
                .onOpenURL { url in links.handle(url) }
        }
        .onChange(of: scenePhase) { _, phase in
            guard phase == .active, session.isLoggedIn else { return }
            uploads.importSharedInbox()
            uploads.resume()
            Task { await offline.refresh() }
        }
    }
}
