import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../core/api/api_client.dart';
import '../../../core/api/api_failure.dart';
import '../../../core/api/idempotency_key.dart';
import '../../../core/api/json.dart';
import '../../../core/session/session_providers.dart';
import '../../projects/projects_feature.dart' show recordOf;
import '../domain/zakat.dart';

/// The routes of packages/contracts/openapi/zakat.yaml.
class ZakatApi {
  const ZakatApi(this._api);

  final ApiClient _api;

  /// What it would be today, as the API sent it.
  Future<Json> estimateRaw() async => _dataOf(await _api.get('/zakat'), 'zakatable');

  Future<Json> profileRaw() async => _dataOf(await _api.get('/zakat/profile'), 'calendar');

  Future<void> saveProfile(Json changes) => _api.put('/zakat/profile', body: changes);

  /// Keeps the figures of today. The same again only takes their place.
  Future<ZakatCalculation> calculate({required IdempotencyKey once}) async =>
      ZakatCalculation.fromJson(recordOf(await _api.post('/zakat/calculate', idempotency: once)));

  /// One page, the latest year first.
  Future<Json> calculationsRaw({String? cursor}) =>
      _api.get('/zakat/calculations', query: {'limit': '25', 'cursor': cursor});

  Future<ZakatCalculation> pay(String id, Json body, {required IdempotencyKey once}) async => ZakatCalculation.fromJson(
    recordOf(await _api.post('/zakat/calculations/$id/pay', body: body, idempotency: once)),
  );

  static Json _dataOf(Json json, String needed) {
    final data = asJson(json['data']);
    return data[needed] == null ? throw const ServerFailure(code: 'unexpected_response') : data;
  }
}

final zakatApiProvider = Provider<ZakatApi>((ref) => ZakatApi(ref.watch(apiClientProvider)));
