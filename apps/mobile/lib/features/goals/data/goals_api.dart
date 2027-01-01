import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../core/api/api_client.dart';
import '../../../core/api/api_failure.dart';
import '../../../core/api/idempotency_key.dart';
import '../../../core/api/json.dart';
import '../../../core/session/session_providers.dart';
import '../../projects/projects_feature.dart' show recordOf;
import '../../transactions/transactions_feature.dart' show TransactionStatus;
import '../domain/goal.dart';

/// The routes of packages/contracts/openapi/goals.yaml.
class GoalsApi {
  const GoalsApi(this._api);

  final ApiClient _api;

  /// One page, the nearest day first, as the API sent it.
  Future<Json> goalsRaw(GoalShow show, {String? cursor}) => _api.get(
    '/goals',
    query: {'limit': '50', 'cursor': cursor, 'filter[status]': show.statuses.map((status) => status.name).join(',')},
  );

  Future<Goal> goal(String id) async => Goal.fromJson(recordOf(await _api.get('/goals/$id')));

  Future<Goal> create(Json body, {required IdempotencyKey once}) async =>
      Goal.fromJson(recordOf(await _api.post('/goals', body: body, idempotency: once)));

  /// [changes] holds only what changes.
  Future<Goal> update(String id, Json changes) async =>
      Goal.fromJson(recordOf(await _api.patch('/goals/$id', body: changes)));

  Future<void> delete(String id) => _api.delete('/goals/$id');

  /// What was put in, the latest day first.
  Future<Json> contributionsRaw(String goalId, {String? cursor}) =>
      _api.get('/goals/$goalId/contributions', query: {'limit': '25', 'cursor': cursor});

  /// Notes that money was put aside. Returns the goal as it is now.
  Future<Goal> contribute(String goalId, Json body, {required IdempotencyKey once}) async {
    final json = await _api.post('/goals/$goalId/contributions', body: body, idempotency: once);
    final goal = asJson(asJson(json['meta'])['goal']);
    if (asString(goal['id']).isEmpty) throw const ServerFailure(code: 'unexpected_response');
    return Goal.fromJson(goal);
  }

  Future<void> takeBack(String goalId, String id) => _api.delete('/goals/$goalId/contributions/$id');

  /// What money for a goal can have moved with: recorded, in a shared account, in the currency of the goal
  /// (packages/contracts/openapi/transactions.yaml).
  Future<Json> transactionsRaw(String currency, {String search = '', String? cursor}) => _api.get(
    '/transactions',
    query: {
      'limit': '25',
      'cursor': cursor,
      'filter[status]': TransactionStatus.recorded.api,
      'filter[visibility]': 'workspace',
      'filter[amount][currency]': currency,
      'filter[search]': search.isEmpty ? null : search,
    },
  );

  /// The data of the home widget `goals` (packages/contracts/openapi/dashboard.yaml), or null when the API has none.
  Future<Json?> widgetRaw() async {
    final json = await _api.get('/dashboard', query: {'keys': 'goals'});
    final data = asJsonList(json['widgets']).where((widget) => widget['key'] == 'goals').firstOrNull?['data'];
    return data is Json ? data : null;
  }
}

final goalsApiProvider = Provider<GoalsApi>((ref) => GoalsApi(ref.watch(apiClientProvider)));
