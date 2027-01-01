import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../core/api/api_client.dart';
import '../../../core/api/api_failure.dart';
import '../../../core/api/idempotency_key.dart';
import '../../../core/api/json.dart';
import '../../../core/money/money.dart';
import '../../../core/session/session_providers.dart';
import '../domain/forecast.dart';
import '../domain/scenario.dart';

/// Reads an answer. One that is not of the contract is a failure of the server, and no crash.
T readAnswer<T>(Json json, T Function(Json data) parse) {
  try {
    return parse(asJson(json['data']));
  } on FormatException {
    throw const ServerFailure(code: 'unexpected_response');
  }
}

/// The routes of packages/contracts/openapi/forecast.yaml and planning.yaml.
class ForecastApi {
  const ForecastApi(this._api);

  final ApiClient _api;

  Future<Json> safeRaw() => _api.get('/safe-to-spend');

  Future<Json> forecastRaw(int months) => _api.get('/forecast', query: {'months': '$months'});

  Future<Json> settingsRaw() => _api.get('/forecast/settings');

  Future<ForecastSettings> saveSettings(Json body) async =>
      readAnswer(await _api.put('/forecast/settings', body: body), ForecastSettings.fromJson);

  /// Each with what it comes to in these months.
  Future<Json> scenariosRaw(int months) => _api.get('/scenarios', query: {'months': '$months'});

  Future<Json> scenarioViewRaw(String id, int months) =>
      _api.get('/scenarios/$id/forecast', query: {'months': '$months'});

  /// What [adjustments] would do. Nothing is kept.
  Future<ScenarioView> preview(List<Json> adjustments, int months) async => readAnswer(
    await _api.post('/scenarios/preview', body: {'adjustments': adjustments, 'months': months}),
    ScenarioView.fromJson,
  );

  Future<Scenario> createScenario(Json body, {required IdempotencyKey once}) async =>
      _scenario(await _api.post('/scenarios', body: body, idempotency: once));

  /// [changes] holds only what changes.
  Future<Scenario> updateScenario(String id, Json changes) async =>
      _scenario(await _api.patch('/scenarios/$id', body: changes));

  Future<void> deleteScenario(String id) => _api.delete('/scenarios/$id');

  Scenario _scenario(Json json) => readAnswer(
    json,
    (data) => asString(data['id']).isEmpty ? throw const FormatException() : Scenario.fromJson(data),
  );

  /// What repeats now (packages/contracts/openapi/scheduled.yaml), all of it as far as anybody would look through it.
  Future<List<Repeating>> repeating() async {
    final found = <Repeating>[];
    String? cursor;
    do {
      final json = await _api.get(
        '/scheduled-items',
        query: {'limit': '100', 'cursor': cursor, 'filter[status]': 'active'},
      );
      for (final item in asJsonList(json['data'])) {
        found.add((
          id: asString(item['id']),
          title: asString(item['title']),
          amount: Money.fromJson(asJson(item['amount'])),
        ));
      }
      cursor = asStringOrNull(asJson(json['meta'])['next_cursor']);
    } while (cursor != null && found.length < 500);
    return found;
  }
}

final forecastApiProvider = Provider<ForecastApi>((ref) => ForecastApi(ref.watch(apiClientProvider)));
