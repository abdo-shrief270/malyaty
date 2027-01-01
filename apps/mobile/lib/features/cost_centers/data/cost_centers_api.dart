import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../core/api/api_client.dart';
import '../../../core/api/api_failure.dart';
import '../../../core/api/idempotency_key.dart';
import '../../../core/api/json.dart';
import '../../../core/session/session_providers.dart';
import '../../projects/projects_feature.dart' show recordOf;
import '../domain/cost_center.dart';

/// The routes of packages/contracts/openapi/cost_centers.yaml.
class CostCentersApi {
  const CostCentersApi(this._api);

  final ApiClient _api;

  static String _path(String id, [String part = '']) => '/cost-centers/$id$part';

  /// One page, by name, as the API sent it.
  Future<Json> costCentersRaw({CostCenterType? type, bool isArchived = false, String? cursor}) => _api.get(
    '/cost-centers',
    query: {'limit': '50', 'cursor': cursor, 'filter[type]': type?.name, 'filter[is_archived]': '$isArchived'},
  );

  Future<CostCenter> costCenter(String id) async => CostCenter.fromJson(recordOf(await _api.get(_path(id))));

  Future<CostCenter> create(Json body) async =>
      CostCenter.fromJson(recordOf(await _api.post('/cost-centers', body: body)));

  /// [changes] holds only what changes.
  Future<CostCenter> update(String id, Json changes) async =>
      CostCenter.fromJson(recordOf(await _api.patch(_path(id), body: changes)));

  Future<void> delete(String id) => _api.delete(_path(id));

  /// This year, with what is to be remembered and the last fuel. Without [withCosts], for whoever may not see transactions,
  /// it is put together from what they may see, in the same shape.
  Future<Json> pageRaw(String id, {required bool withCosts}) async {
    if (withCosts) {
      final data = asJson((await _api.get(_path(id, '/summary')))['data']);
      if (asString(asJson(data['cost_center'])['id']).isEmpty) throw const ServerFailure(code: 'unexpected_response');
      return data;
    }
    final [one, reminders, logs] = await Future.wait([
      _api.get(_path(id)),
      remindersRaw(id),
      _api.get(_path(id, '/logs'), query: {'limit': '25'}),
    ]);
    return {'cost_center': recordOf(one), 'reminders': reminders['data'], 'fuel_logs': logs['data']};
  }

  /// Fuel and odometer, the latest day first.
  Future<Json> logsRaw(String id, {String? cursor}) =>
      _api.get(_path(id, '/logs'), query: {'limit': '50', 'cursor': cursor});

  Future<AssetLog> addLog(String id, Json body, {required IdempotencyKey once}) async =>
      AssetLog.fromJson(recordOf(await _api.post(_path(id, '/logs'), body: body, idempotency: once)));

  Future<AssetLog> updateLog(String id, String logId, Json changes) async =>
      AssetLog.fromJson(recordOf(await _api.patch(_path(id, '/logs/$logId'), body: changes)));

  Future<void> deleteLog(String id, String logId, {required bool cancelsExpense}) =>
      _api.delete(_path(id, '/logs/$logId${cancelsExpense ? '?cancel_transaction=true' : ''}'));

  /// All of them, what is done at the end.
  Future<Json> remindersRaw(String id) => _api.get(_path(id, '/reminders'));

  Future<AssetReminder> addReminder(String id, Json body) => _reminder(_api.post(_path(id, '/reminders'), body: body));

  Future<AssetReminder> updateReminder(String id, String reminderId, Json changes) =>
      _reminder(_api.patch(_path(id, '/reminders/$reminderId'), body: changes));

  Future<void> deleteReminder(String id, String reminderId) => _api.delete(_path(id, '/reminders/$reminderId'));

  /// It was done. What repeats comes back with its next day or distance.
  Future<AssetReminder> completeReminder(String id, String reminderId, Json body) =>
      _reminder(_api.post(_path(id, '/reminders/$reminderId/done'), body: body));

  Future<AssetReminder> snoozeReminder(String id, String reminderId, String until) =>
      _reminder(_api.post(_path(id, '/reminders/$reminderId/snooze'), body: {'until': until}));

  static Future<AssetReminder> _reminder(Future<Json> answer) async => AssetReminder.fromJson(recordOf(await answer));

  /// The data of the home widget `asset_reminders` (packages/contracts/openapi/dashboard.yaml), or null when there is none.
  Future<Json?> widgetRaw() async {
    const key = 'asset_reminders';
    final json = await _api.get('/dashboard', query: {'keys': key});
    final data = asJsonList(json['widgets']).where((widget) => widget['key'] == key).firstOrNull?['data'];
    return data is Json ? data : null;
  }
}

final costCentersApiProvider = Provider<CostCentersApi>((ref) => CostCentersApi(ref.watch(apiClientProvider)));
