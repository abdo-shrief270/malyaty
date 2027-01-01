import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../core/api/api_client.dart';
import '../../../core/api/api_failure.dart';
import '../../../core/api/idempotency_key.dart';
import '../../../core/api/json.dart';
import '../../../core/session/session_providers.dart';
import '../domain/people.dart';

/// The routes of packages/contracts/openapi/people_ledger.yaml.
class PeopleApi {
  const PeopleApi(this._api);

  final ApiClient _api;

  /// One page of who owes whom, the most first, as the API sent it.
  Future<Json> balancesRaw({String? cursor}) => _api.get('/people-balances', query: {'limit': '25', 'cursor': cursor});

  /// The widget `people_balances` of the home page (packages/contracts/openapi/dashboard.yaml), as the API sent it. Null
  /// when it has no data for it.
  Future<Json?> widgetRaw() async {
    final json = await _api.get('/dashboard', query: {'keys': 'people_balances'});
    final widget = asJsonList(json['widgets']).where((widget) => widget['key'] == 'people_balances').firstOrNull;
    return widget?['data'] is Json ? asJson(widget!['data']) : null;
  }

  Future<Loan> loan(String id) async => _loan(await _api.get('/loans/$id'));

  Future<Loan> create(Json body, {required IdempotencyKey once}) async =>
      _loan(await _api.post('/loans', body: body, idempotency: once));

  /// For one that was recorded by mistake: nobody owes it any more, and its money goes back.
  Future<Loan> cancel(String id, {required IdempotencyKey once}) async =>
      _loan(await _api.post('/loans/$id/cancel', body: const {}, idempotency: once));

  /// The id of the loan that the transaction [transactionId] belongs to, or null when none with the contact does. The API
  /// finds loans by their contact, so they are asked for page by page.
  Future<String?> loanOfTransaction(
    String transactionId, {
    required String contactId,
    required bool Function() goOn,
  }) async {
    String? cursor;
    do {
      final json = await _api.get('/loans', query: {'limit': '100', 'cursor': cursor, 'filter[contact_id]': contactId});
      for (final loan in asJsonList(json['data']).map(Loan.fromJson)) {
        if (loan.transaction?.id == transactionId) return loan.id;
      }
      cursor = asStringOrNull(asJson(json['meta'])['next_cursor']);
    } while (cursor != null && goOn());
    return null;
  }

  /// Without an id nobody knows what the answer is about: the same as no answer.
  static Loan _loan(Json json) {
    final data = asJson(json['data']);
    if (asString(data['id']).isEmpty) throw const ServerFailure(code: 'unexpected_response');
    return Loan.fromJson(data);
  }
}

final peopleApiProvider = Provider<PeopleApi>((ref) => PeopleApi(ref.watch(apiClientProvider)));
