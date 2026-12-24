import UIKit
import Capacitor

/*
 | Vanaf Xcode 27 start een app alleen nog via het scene-model (UIScene).
 | Zonder dit bestand crasht de app meteen bij het openen.
 |
 | Het venster komt gewoon uit Main.storyboard (UISceneStoryboardFile in
 | Info.plist), dus de webview van Capacitor blijft precies zoals hij was.
 | Dit bestand stuurt alleen links door die de app openen: die kwamen eerst
 | binnen bij de AppDelegate, nu bij de scene.
 */
class SceneDelegate: UIResponder, UIWindowSceneDelegate {

    var window: UIWindow?

    func scene(_ scene: UIScene, willConnectTo session: UISceneSession, options connectionOptions: UIScene.ConnectionOptions) {
        // De app werd geopend via een link terwijl hij nog niet draaide.
        if let url = connectionOptions.urlContexts.first?.url {
            _ = ApplicationDelegateProxy.shared.application(UIApplication.shared, open: url, options: [:])
        }

        if let activity = connectionOptions.userActivities.first(where: { $0.activityType == NSUserActivityTypeBrowsingWeb }) {
            _ = ApplicationDelegateProxy.shared.application(UIApplication.shared, continue: activity, restorationHandler: { _ in })
        }
    }

    func scene(_ scene: UIScene, openURLContexts URLContexts: Set<UIOpenURLContext>) {
        guard let url = URLContexts.first?.url else {
            return
        }

        _ = ApplicationDelegateProxy.shared.application(UIApplication.shared, open: url, options: [:])
    }

    func scene(_ scene: UIScene, continue userActivity: NSUserActivity) {
        _ = ApplicationDelegateProxy.shared.application(UIApplication.shared, continue: userActivity, restorationHandler: { _ in })
    }
}
