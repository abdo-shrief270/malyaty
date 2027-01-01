import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../core/api/api_client.dart';
import '../../../core/api/api_failure.dart';
import '../../../core/api/idempotency_key.dart';
import '../../../core/api/json.dart';
import '../../../core/session/session_providers.dart';
import '../domain/card.dart';

/// The routes of packages/contracts/openapi/credit_cards.yaml. The id of a card is the one of its account.
class CreditCardsApi {
  const CreditCardsApi(this._api);

  final ApiClient _api;

  static CreditCard _cardOf(Json json) {
    final card = CreditCard.fromJson(asJson(json['data']));
    if (card.id.isEmpty) throw const ServerFailure(code: 'unexpected_response');
    return card;
  }

  /// All of them, in the order of the accounts, without the archived ones.
  Future<Json> cardsRaw() => _api.get('/cards');

  /// One card, also an archived one.
  Future<CreditCard> card(String id) async => _cardOf(await _api.get('/accounts/$id/card'));

  /// Replaces everything the bank agreed on.
  Future<CreditCard> save(String id, Json settings) async =>
      _cardOf(await _api.put('/accounts/$id/card', body: settings));

  /// The newest first.
  Future<Json> statementsRaw(String id, {String? cursor}) =>
      _api.get('/accounts/$id/statements', query: {'limit': '6', 'cursor': cursor});

  /// What the bank has probably added.
  Future<List<CardSuggestion>> suggestions(String id) async {
    final json = await _api.get('/accounts/$id/card/suggestions');
    return asJsonList(json['data']).map(CardSuggestion.fromJson).nonNulls.toList();
  }

  /// Records one of them as an expense on the card. Returns whether it waits for somebody's approval.
  Future<bool> record(String id, Json body, {required IdempotencyKey once}) async {
    final json = await _api.post('/accounts/$id/card/suggestions', body: body, idempotency: once);
    return asJson(json['data'])['status'] == 'pending';
  }

  /// What the card gave back, the latest day first.
  Future<Json> rewardsRaw(String id, {String? cursor}) =>
      _api.get('/accounts/$id/rewards', query: {'limit': '5', 'cursor': cursor});

  Future<void> addReward(String id, Json body, {required IdempotencyKey once}) =>
      _api.post('/accounts/$id/rewards', body: body, idempotency: once);

  Future<void> removeReward(String id, String reward) => _api.delete('/accounts/$id/rewards/$reward');

  /// The newest of what went off the card since [from] (packages/contracts/openapi/transactions.yaml).
  Future<Json> spentRaw(String id, String from) => _api.get(
    '/transactions',
    query: {
      'limit': '5',
      'filter[account_id]': id,
      'filter[direction]': 'out',
      'filter[status]': 'posted',
      'filter[occurred_on][from]': from,
    },
  );

  /// The data of the home widget `card_due` (packages/contracts/openapi/dashboard.yaml), or null when the API has none.
  Future<Json?> widgetRaw() async {
    final json = await _api.get('/dashboard', query: {'keys': 'card_due'});
    final data = asJsonList(json['widgets']).where((widget) => widget['key'] == 'card_due').firstOrNull?['data'];
    return data is Json ? data : null;
  }
}

final creditCardsApiProvider = Provider<CreditCardsApi>((ref) => CreditCardsApi(ref.watch(apiClientProvider)));
