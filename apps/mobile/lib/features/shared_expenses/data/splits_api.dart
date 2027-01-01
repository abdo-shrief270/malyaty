import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../core/api/api_client.dart';
import '../../../core/api/api_failure.dart';
import '../../../core/api/idempotency_key.dart';
import '../../../core/api/json.dart';
import '../../../core/session/session_providers.dart';
import '../domain/shared_expense.dart';

/// The routes of packages/contracts/openapi/shared_expenses.yaml.
class SplitsApi {
  const SplitsApi(this._api);

  final ApiClient _api;

  /// One page, the newest first, as the API sent it.
  Future<Json> splitsRaw(SplitShow show, {String? cursor}) => _api.get(
    '/shared-expenses',
    query: {'limit': '25', 'cursor': cursor, if (show != SplitShow.all) 'filter[status]': show.name},
  );

  Future<SharedExpense> split(String id) async => _split(await _api.get('/shared-expenses/$id'));

  /// The id of the split of the expense [transactionId], or null when it is not split.
  Future<String?> splitOfTransaction(String transactionId) async {
    final json = await _api.get('/shared-expenses', query: {'limit': '1', 'filter[transaction_id]': transactionId});
    return asStringOrNull(asJsonList(json['data']).firstOrNull?['id']);
  }

  Future<SharedExpense> create(Json body, {required IdempotencyKey once}) async =>
      _split(await _api.post('/shared-expenses', body: body, idempotency: once));

  /// [changes] holds only what changes; the method and the shares go together.
  Future<SharedExpense> update(String id, Json changes) async =>
      _split(await _api.patch('/shared-expenses/$id', body: changes));

  /// Nobody owes a part of it any more. The expense stays, unless [withExpense].
  Future<void> delete(String id, {required bool withExpense}) =>
      _api.delete('/shared-expenses/$id${withExpense ? '?cancel_transaction=true' : ''}');

  /// Without an id nobody knows what the answer is about: the same as no answer.
  static SharedExpense _split(Json json) {
    final data = asJson(json['data']);
    if (asString(data['id']).isEmpty) throw const ServerFailure(code: 'unexpected_response');
    return SharedExpense.fromJson(data);
  }
}

final splitsApiProvider = Provider<SplitsApi>((ref) => SplitsApi(ref.watch(apiClientProvider)));
