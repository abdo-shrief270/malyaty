import 'package:device_info_plus/device_info_plus.dart';
import 'package:flutter/foundation.dart';

/// What the app tells the API about this phone when it signs in (`device_name` and `platform` of
/// `POST /auth/token`). The name is what the user later sees on the devices screen.
abstract interface class DeviceIdentity {
  /// `android` or `ios`.
  String get platform;

  /// The phone model, such as "Samsung SM-A546E" or "iPhone 15".
  Future<String> deviceName();
}

class PlatformDeviceIdentity implements DeviceIdentity {
  const PlatformDeviceIdentity();

  @override
  String get platform => defaultTargetPlatform == TargetPlatform.iOS ? 'ios' : 'android';

  @override
  Future<String> deviceName() async {
    try {
      final plugin = DeviceInfoPlugin();
      if (defaultTargetPlatform == TargetPlatform.iOS) {
        final info = await plugin.iosInfo;
        return _clip(info.modelName.isNotEmpty ? info.modelName : info.model);
      }
      final info = await plugin.androidInfo;
      final maker = info.manufacturer.isEmpty
          ? ''
          : '${info.manufacturer[0].toUpperCase()}${info.manufacturer.substring(1)} ';
      return _clip('$maker${info.model}'.trim());
    } on Exception {
      // The name is for the user's own devices list; signing in must not fail because it could not be read.
      return platform == 'ios' ? 'iPhone' : 'Android';
    }
  }

  // The contract allows 100 characters.
  static String _clip(String name) => name.length > 100 ? name.substring(0, 100) : name;
}
