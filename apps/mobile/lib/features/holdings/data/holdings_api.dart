import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../core/api/api_client.dart';
import '../../../core/api/api_failure.dart';
import '../../../core/api/idempotency_key.dart';
import '../../../core/api/json.dart';
import '../../../core/session/session_providers.dart';
import '../../projects/projects_feature.dart' show recordOf;
import '../domain/holding.dart';

/// The routes of packages/contracts/openapi/holdings.yaml.
class HoldingsApi {
  const HoldingsApi(this._api);

  final ApiClient _api;

  /// One page, by name, as the API sent it.
  Future<Json> holdingsRaw({HoldingType? type, bool isArchived = false, String? cursor}) => _api.get(
    '/holdings',
    query: {'limit': '50', 'cursor': cursor, 'filter[type]': type?.name, 'filter[is_archived]': '$isArchived'},
  );

  Future<Holding> holding(String id) async => Holding.fromJson(recordOf(await _api.get('/holdings/$id')));

  Future<Holding> create(Json body, {required IdempotencyKey once}) async =>
      Holding.fromJson(recordOf(await _api.post('/holdings', body: body, idempotency: once)));

  /// [changes] holds only what changes.
  Future<Holding> update(String id, Json changes) async =>
      Holding.fromJson(recordOf(await _api.patch('/holdings/$id', body: changes)));

  Future<void> delete(String id) => _api.delete('/holdings/$id');

  /// What it was worth, the latest day first.
  Future<Json> valuationsRaw(String id, {String? cursor}) =>
      _api.get('/holdings/$id/valuations', query: {'limit': '50', 'cursor': cursor});

  /// Notes a new estimate. Returns the holding as it is now.
  Future<Holding> value(String id, Json body, {required IdempotencyKey once}) async {
    final json = await _api.post('/holdings/$id/valuations', body: body, idempotency: once);
    final holding = asJson(asJson(json['meta'])['holding']);
    if (asString(holding['id']).isEmpty) throw const ServerFailure(code: 'unexpected_response');
    return Holding.fromJson(holding);
  }

  /// What a gram of each karat costs today.
  Future<Json> pricesRaw() => _api.get('/metal-prices');

  Future<void> overridePrice(Json body) => _api.put('/metal-prices/override', body: body);

  Future<Json> netWorthRaw() async {
    final data = asJson((await _api.get('/net-worth'))['data']);
    return data['net'] is Json ? data : throw const ServerFailure(code: 'unexpected_response');
  }

  /// A year of it, month by month.
  Future<Json> historyRaw() => _api.get('/net-worth/history', query: {'months': '12'});

  /// The data of the home widget `net_worth` (packages/contracts/openapi/dashboard.yaml), or null when the API has none.
  Future<Json?> widgetRaw() async {
    final json = await _api.get('/dashboard', query: {'keys': 'net_worth'});
    final data = asJsonList(json['widgets']).where((widget) => widget['key'] == 'net_worth').firstOrNull?['data'];
    return data is Json ? data : null;
  }
}

final holdingsApiProvider = Provider<HoldingsApi>((ref) => HoldingsApi(ref.watch(apiClientProvider)));
