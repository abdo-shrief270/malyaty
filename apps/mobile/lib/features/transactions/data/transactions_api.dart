import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../core/api/api_client.dart';
import '../../../core/api/api_failure.dart';
import '../../../core/api/idempotency_key.dart';
import '../../../core/api/json.dart';
import '../../../core/session/session_providers.dart';
import '../domain/template.dart';
import '../domain/transaction.dart';

/// The routes of packages/contracts/openapi/transactions.yaml.
class TransactionsApi {
  const TransactionsApi(this._api);

  final ApiClient _api;

  static const _pageSize = '50';

  /// One page, newest day first, as the API sent it.
  Future<Json> entriesRaw(TransactionQuery query, {String? cursor}) =>
      _api.get('/transactions', query: {'limit': _pageSize, 'cursor': cursor, ...query.parameters});

  Future<Transaction> entry(String id) async => Transaction.fromJson(_record(await _api.get('/transactions/$id')));

  /// Records an income or an expense, or a transfer.
  Future<Transaction> create(Json body, {required bool isTransfer, required IdempotencyKey once}) async =>
      Transaction.fromJson(
        _record(
          await _api.post(isTransfer ? '/transactions/transfer' : '/transactions', body: body, idempotency: once),
        ),
      );

  /// [changes] holds only what changes.
  Future<Transaction> update(String id, Json changes) async =>
      Transaction.fromJson(_record(await _api.patch('/transactions/$id', body: changes)));

  /// [step] is `post`, `submit` or `void`.
  Future<Transaction> move(String id, String step, {Json? body, required IdempotencyKey once}) async =>
      Transaction.fromJson(_record(await _api.post('/transactions/$id/$step', body: body, idempotency: once)));

  Future<void> delete(String id) => _api.delete('/transactions/$id');

  Future<void> changeMany(Json body, {required IdempotencyKey once}) =>
      _api.post('/transactions/bulk', body: body, idempotency: once);

  // Templates ----------------------------------------------------------------------------------------------------

  /// All of them, for a list that puts the favourites first. [goOn] is asked before every further page.
  Future<Json> templatesRaw({required bool Function() goOn}) async {
    final all = <Json>[];
    String? cursor;
    for (var page = 0; page < 20; page++) {
      final json = await _api.get('/templates', query: {'limit': '100', 'cursor': cursor});
      all.addAll(asJsonList(json['data']));
      cursor = asStringOrNull(asJson(json['meta'])['next_cursor']);
      if (cursor == null || !goOn()) break;
    }
    return {'data': all, 'meta': <String, dynamic>{}};
  }

  Future<Template> createTemplate(Json body) async =>
      Template.fromJson(_record(await _api.post('/templates', body: body)));

  Future<Template> updateTemplate(String id, Json changes) async =>
      Template.fromJson(_record(await _api.patch('/templates/$id', body: changes)));

  Future<void> deleteTemplate(String id) => _api.delete('/templates/$id');

  /// Records what the template says, with what [body] says instead of it.
  Future<Transaction> useTemplate(String id, Json body, {required IdempotencyKey once}) async =>
      Transaction.fromJson(_record(await _api.post('/templates/$id/use', body: body, idempotency: once)));

  // Names --------------------------------------------------------------------------------------------------------

  /// A template names its contact and its tags by their ids only.
  Future<String> contactName(String id) async => asString(asJson((await _api.get('/contacts/$id'))['data'])['name']);

  Future<Map<String, String>> tagNames(Set<String> ids, {required bool Function() goOn}) async {
    final names = <String, String>{};
    String? cursor;
    for (var page = 0; page < 20 && names.length < ids.length; page++) {
      final json = await _api.get('/tags', query: {'limit': '100', 'cursor': cursor});
      for (final tag in asJsonList(json['data'])) {
        final id = asString(tag['id']);
        if (ids.contains(id)) names[id] = asString(tag['name']);
      }
      cursor = asStringOrNull(asJson(json['meta'])['next_cursor']);
      if (cursor == null || !goOn()) break;
    }
    return names;
  }

  /// Without an id nobody knows what the answer is about: the same as no answer.
  static Json _record(Json json) {
    final data = asJson(json['data']);
    return asString(data['id']).isEmpty ? throw const ServerFailure(code: 'unexpected_response') : data;
  }
}

final transactionsApiProvider = Provider<TransactionsApi>((ref) => TransactionsApi(ref.watch(apiClientProvider)));
