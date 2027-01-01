import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../api/json.dart';
import 'firebase_push_service.dart';

/// What Firebase calls its options. The API hands them out (`GET /push-config`), and none of it is secret.
class PushOptions {
  const PushOptions({required this.projectId, required this.senderId, required this.apiKey, required this.appId});

  /// Null when a part is missing: then nothing can be started with it.
  static PushOptions? fromJson(Json json) {
    final options = PushOptions(
      projectId: asString(json['project_id']),
      senderId: asString(json['sender_id']),
      apiKey: asString(json['api_key']),
      appId: asString(json['app_id']),
    );
    return options._parts.any((part) => part.isEmpty) ? null : options;
  }

  final String projectId;
  final String senderId;
  final String apiKey;

  /// Of this kind of phone.
  final String appId;

  List<String> get _parts => [projectId, senderId, apiKey, appId];

  Json toJson() => {'project_id': projectId, 'sender_id': senderId, 'api_key': apiKey, 'app_id': appId};
}

/// Whether the phone shows what is sent to the app.
enum PushPermission { notAsked, refused, given }

/// What a push says beside its text: which notification it is, in which workspace, and what it opens.
class PushMessage {
  const PushMessage({this.id, this.workspaceId, this.kind, this.targetId});

  /// Everything comes from outside: an id goes into an address, so it is taken only when it looks like one.
  factory PushMessage.fromData(Map<String, dynamic> data) {
    String? id(String key) => switch (data[key]) {
      final String value when _id.hasMatch(value) => value,
      _ => null,
    };
    return PushMessage(
      id: id('id'),
      workspaceId: id('workspace_id'),
      kind: asStringOrNull(data['kind']),
      targetId: id('target_id'),
    );
  }

  static final _id = RegExp(r'^[0-9A-Za-z]{1,40}$');

  final String? id;
  final String? workspaceId;
  final String? kind;
  final String? targetId;
}

/// Something about push did not work: no connection to the service, or the phone cannot do it. It never carries the
/// address.
class PushFailure implements Exception {
  const PushFailure(this.code);

  final String code;

  @override
  String toString() => 'PushFailure($code)';
}

/// Push on this phone. Nothing here runs before [start]: until then nobody hears of the phone. Behind an interface, so
/// tests run without a device. What can fail throws a [PushFailure].
abstract interface class PushService {
  /// Starts the service, once in a run of the app: other [options] count from the next start on.
  Future<void> start(PushOptions options);

  Future<PushPermission> permission();

  /// Shows the question of the system, when it still lets the app ask.
  Future<PushPermission> askPermission();

  /// The address of this phone. Whoever has it can send to the phone, so it goes to the API only and is never logged.
  Future<String> address();

  /// The phone got another address.
  Stream<String> get addresses;

  /// Nothing that is sent to the address so far reaches the phone any more.
  Future<void> deleteAddress();

  /// The push whose tap started the app. Null when it was started in another way, or when that was asked before.
  Future<PushMessage?> openedAppWith();

  /// Taps on a push while the app was running.
  Stream<PushMessage> get opened;

  /// A push that came while the app is in front. The phone shows nothing of it.
  Stream<PushMessage> get arrived;

  /// The page of the phone's settings about the notifications of this app. False when it could not be opened.
  Future<bool> openPhoneSettings();

  /// What Android calls the notifications of this app in its settings, in the language of the app.
  Future<void> nameChannel(String name);

  /// Takes away what the phone still shows and keeps of them.
  Future<void> clearShown();
}

final pushServiceProvider = Provider<PushService>((ref) => FirebasePushService());
