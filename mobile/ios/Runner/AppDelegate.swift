import Flutter
import UIKit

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
      default:
        result(FlutterMethodNotImplemented)
      }
    }
  }
}
