import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../core/api/api_client.dart';
import '../../../core/api/json.dart';
import '../../../core/session/session_providers.dart';
import '../domain/app_notification.dart';
import '../domain/push_device.dart';

/// packages/contracts/openapi/notifications.yaml. The devices belong to the user, not to a workspace.
class NotificationsApi {
  const NotificationsApi(this._api);

  final ApiClient _api;

  static const _pageSize = '30';

  Future<Json> pageRaw({String? cursor}) => _api.get('/notifications', query: {'limit': _pageSize, 'cursor': ?cursor});

  Future<int> unread() async => asInt(asJson((await _api.get('/notifications/summary'))['data'])['unread']);

  Future<AppNotification> read(String id) async =>
      AppNotification.fromJson(asJson((await _api.post('/notifications/$id/read'))['data']));

  /// Marks everything up to [upTo], the newest one that was seen. Gives back how many are left.
  Future<int> readAll({required String upTo}) async =>
      asInt(asJson((await _api.post('/notifications/read-all', body: {'up_to': upTo}))['data'])['unread']);

  Future<Json> preferencesRaw() async => asJson((await _api.get('/notification-preferences'))['data']);

  Future<Json> savePreferences(Json changes) async =>
      asJson((await _api.put('/notification-preferences', body: changes))['data']);

  Future<Json> pushConfig() async => asJson((await _api.get('/push-config', workspace: false))['data']);

  Future<List<PushDevice>> devices() async =>
      asJsonList((await _api.get('/push-devices', workspace: false))['data']).map(PushDevice.fromJson).toList();

  /// Says where this phone is reached. The same address again changes nothing.
  Future<PushDevice> register({required String address, required String language}) async => PushDevice.fromJson(
    asJson(
      (await _api.post(
        '/push-devices',
        workspace: false,
        body: {'kind': 'fcm', 'token': address, 'language': language},
      ))['data'],
    ),
  );

  Future<void> removeDevice(String id) => _api.delete('/push-devices/$id', workspace: false);

  Future<void> tryDevice(String id) => _api.post('/push-devices/$id/test', workspace: false);
}

final notificationsApiProvider = Provider<NotificationsApi>((ref) => NotificationsApi(ref.watch(apiClientProvider)));
