import Flutter
import UIKit
import UserNotifications

@main
@objc class AppDelegate: FlutterAppDelegate, FlutterImplicitEngineDelegate {
  override func application(
    _ application: UIApplication,
    didFinishLaunchingWithOptions launchOptions: [UIApplication.LaunchOptionsKey: Any]?
  ) -> Bool {
    return super.application(application, didFinishLaunchingWithOptions: launchOptions)
  }

  func didInitializeImplicitFlutterEngine(_ engineBridge: FlutterImplicitEngineBridge) {
    GeneratedPluginRegistrant.register(with: engineBridge.pluginRegistry)

    // The other end is lib/core/device/device_channel.dart.
    let device = FlutterMethodChannel(
      name: "app/device",
      binaryMessenger: engineBridge.applicationRegistrar.messenger()
    )
    device.setMethodCallHandler { call, result in
      switch call.method {
      case "bootMillis":
        // Time since the phone started, sleep included. Nobody can set it, unlike the clock on the wall.
        result(Int64(clock_gettime_nsec_np(CLOCK_MONOTONIC_RAW) / 1_000_000))
      case "timezone":
        result(TimeZone.current.identifier)
      case "openCalendar":
        openCalendar(call.arguments as? String, result)
      case "openNotificationSettings":
        openNotificationSettings(result)
      case "clearNotifications":
        // Nothing of one user stays for the next.
        UNUserNotificationCenter.current().removeAllDeliveredNotifications()
        result(nil)
      // `nameNotificationChannel` too: iOS has no channels.
      default:
        result(FlutterMethodNotImplemented)
      }
    }
  }
}

/// Hands the address of a calendar to the app that reads calendars. False when there is none, or it is no such address.
private func openCalendar(_ address: String?, _ result: @escaping FlutterResult) {
  guard let address = address, let url = URL(string: address), url.scheme == "webcal" else {
    result(false)
    return
  }
  UIApplication.shared.open(url) { opened in result(opened) }
}

/// The page about this app's notifications; before iOS 16 there is only the one about the app.
private func openNotificationSettings(_ result: @escaping FlutterResult) {
  var address = UIApplication.openSettingsURLString
  if #available(iOS 16.0, *) {
    address = UIApplication.openNotificationSettingsURLString
  }
  guard let url = URL(string: address) else {
    result(false)
    return
  }
  UIApplication.shared.open(url) { opened in result(opened) }
}
