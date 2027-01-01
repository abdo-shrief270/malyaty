import '../../../core/api/json.dart';
import '../../../core/push/push_service.dart';

/// A device the user gets push on: a phone, or a browser.
class PushDevice {
  const PushDevice({required this.id, required this.name, required this.isPhone, required this.isCurrent});

  factory PushDevice.fromJson(Json json) => PushDevice(
    id: asString(json['id']),
    name: asString(json['name']),
    isPhone: json['kind'] == 'fcm',
    isCurrent: asBool(json['is_current']),
  );

  final String id;
  final String name;

  /// The phone app; otherwise a browser.
  final bool isPhone;

  /// This session registered it.
  final bool isCurrent;
}

/// What `GET /push-config` offers.
class PushConfig {
  const PushConfig({required this.phone, required this.isOffered});

  /// [platform] is `android` or `ios`.
  factory PushConfig.fromJson(Json json, {required String platform}) {
    final fcm = asJson(json['fcm']);
    return PushConfig(
      phone: PushOptions.fromJson({...fcm, 'app_id': platform == 'ios' ? fcm['ios_app_id'] : fcm['android_app_id']}),
      isOffered: json['fcm'] is Json || json['web'] is Json,
    );
  }

  /// Null when push is not set up for this kind of phone: then the app offers nothing.
  final PushOptions? phone;

  /// Whether any device can get push, such as a browser.
  final bool isOffered;
}
