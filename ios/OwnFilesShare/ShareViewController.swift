import UIKit
import SwiftUI

/// Paylaşım uzantısının giriş noktası (Info.plist → NSExtensionPrincipalClass). SwiftUI arayüzünü barındırır.
@objc(ShareViewController)
final class ShareViewController: UIViewController {
    private lazy var model = ShareModel()

    override func viewDidLoad() {
        super.viewDidLoad()
        let root = ShareRootView(
            model: model,
            close: { [weak self] in self?.finish() },
            cancel: { [weak self] in self?.cancelShare() }
        )
        let host = UIHostingController(rootView: root)
        addChild(host)
        host.view.translatesAutoresizingMaskIntoConstraints = false
        view.addSubview(host.view)
        NSLayoutConstraint.activate([
            host.view.topAnchor.constraint(equalTo: view.topAnchor),
            host.view.bottomAnchor.constraint(equalTo: view.bottomAnchor),
            host.view.leadingAnchor.constraint(equalTo: view.leadingAnchor),
            host.view.trailingAnchor.constraint(equalTo: view.trailingAnchor),
        ])
        host.didMove(toParent: self)

        let providers = (extensionContext?.inputItems as? [NSExtensionItem] ?? []).flatMap { $0.attachments ?? [] }
        Task { await model.load(from: providers) }
    }

    private func finish() {
        model.cleanup()
        extensionContext?.completeRequest(returningItems: [], completionHandler: nil)
    }

    private func cancelShare() {
        model.cancel()
        extensionContext?.cancelRequest(withError: NSError(domain: NSCocoaErrorDomain, code: NSUserCancelledError))
    }
}
