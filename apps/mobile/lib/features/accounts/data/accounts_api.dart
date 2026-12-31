import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../core/api/api_client.dart';
import '../../../core/api/api_failure.dart';
import '../../../core/api/idempotency_key.dart';
import '../../../core/api/json.dart';
import '../../../core/session/session_providers.dart';
import '../domain/account.dart';
import '../domain/reconciliation.dart';

/// The routes of packages/contracts/openapi/accounts.yaml.
class AccountsApi {
  const AccountsApi(this._api);

  final ApiClient _api;

  /// Every account the user may see, and the totals of the ones in use: `{data: [...], totals: {...}}`. The API answers
  /// in pages, and its totals follow the filter. The display cache keeps what this returns.
  Future<Json> listRaw() async {
    final answers = await Future.wait([_all(archived: false), _all(archived: true)]);
    final [inUse, archived] = answers;
    // One that was archived between the two answers is in both.
    final ids = {for (final account in inUse.rows) account['id']};
    return {
      'data': [
        ...inUse.rows,
        for (final account in archived.rows)
          if (!ids.contains(account['id'])) account,
      ],
      'totals': inUse.totals,
    };
  }

  Future<({List<Json> rows, Json totals})> _all({required bool archived}) async {
    final rows = <Json>[];
    var totals = const <String, dynamic>{};
    String? cursor;
    // With a ceiling, in case a cursor never ends.
    for (var page = 0; page < 50; page++) {
      final json = await _api.get(
        '/accounts',
        query: {'limit': '100', 'filter[is_archived]': '$archived', 'cursor': cursor},
      );
      // Not the documented answer. It must not look like "no accounts".
      if (json['data'] is! List) throw const ServerFailure(code: 'unexpected_response');
      rows.addAll(asJsonList(json['data']));
      final meta = asJson(json['meta']);
      if (page == 0) totals = asJson(meta['totals']);
      cursor = asStringOrNull(meta['next_cursor']);
      if (cursor == null) break;
    }
    return (rows: rows, totals: totals);
  }

  static AccountList parseList(Json json, {bool fromCache = false}) {
    final totals = asJson(json['totals']);
    return AccountList(
      asJsonList(json['data']).map(Account.fromJson).toList(),
      totals: totals.isEmpty ? null : AccountTotals.fromJson(totals),
      fromCache: fromCache,
    );
  }

  /// [modulesEnabled] are the keys of the modules it switched on for the workspace.
  Future<({Account account, List<String> modulesEnabled})> create(Json body) async {
    final json = await _api.post('/accounts', body: body);
    return (account: _account(json), modulesEnabled: asStringList(asJson(json['meta'])['modules_enabled']));
  }

  /// [changes] holds only what changes.
  Future<Account> update(String id, Json changes) async => _account(await _api.patch('/accounts/$id', body: changes));

  Future<Account> archive(String id) async => _account(await _api.post('/accounts/$id/archive'));

  Future<void> delete(String id) => _api.delete('/accounts/$id');

  /// What the app has at the end of the day [on] (`YYYY-MM-DD`). Without one it is today of the workspace.
  Future<BalanceOnDay> balanceOn(String id, String? on) async {
    final data = asJson((await _api.get('/accounts/$id/balance', query: {'on': on}))['data']);
    // Not the documented answer. It must not look like "nothing in it".
    if (data['balance'] is! Json) throw const ServerFailure(code: 'unexpected_response');
    return BalanceOnDay.fromJson(data);
  }

  Future<Reconciliation> reconcile(String id, Json body, {required IdempotencyKey once}) async {
    final data = asJson((await _api.post('/accounts/$id/reconcile', body: body, idempotency: once))['data']);
    if (asString(data['id']).isEmpty) throw const ServerFailure(code: 'unexpected_response');
    return Reconciliation.fromJson(data);
  }

  /// One page, the last one recorded first.
  Future<({List<Reconciliation> items, String? nextCursor})> reconciliations(String id, {String? cursor}) async {
    final json = await _api.get('/accounts/$id/reconciliations', query: {'limit': '10', 'cursor': cursor});
    if (json['data'] is! List) throw const ServerFailure(code: 'unexpected_response');
    return (
      items: asJsonList(json['data']).map(Reconciliation.fromJson).toList(),
      nextCursor: asStringOrNull(asJson(json['meta'])['next_cursor']),
    );
  }

  /// What a write answers with. Without an id nobody knows what became of it: the same as no answer.
  static Account _account(Json json) {
    final data = asJson(json['data']);
    if (asString(data['id']).isEmpty) throw const ServerFailure(code: 'unexpected_response');
    return Account.fromJson(data);
  }

  /// The active members by the id of the user, for who holds a custody (`GET /members`).
  Future<List<AccountHolder>> members() async {
    final members = <AccountHolder>[];
    String? cursor;
    for (var page = 0; page < 20; page++) {
      final json = await _api.get('/members', query: {'limit': '100', 'cursor': cursor});
      for (final member in asJsonList(json['data'])) {
        final user = asJson(member['user']);
        if (member['status'] == 'active' && user.isNotEmpty) {
          members.add((id: asString(user['id']), name: asString(user['name'])));
        }
      }
      cursor = asStringOrNull(asJson(json['meta'])['next_cursor']);
      if (cursor == null) break;
    }
    return members;
  }
}

final accountsApiProvider = Provider<AccountsApi>((ref) => AccountsApi(ref.watch(apiClientProvider)));
