import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../core/api/api_client.dart';
import '../../../core/api/api_failure.dart';
import '../../../core/api/idempotency_key.dart';
import '../../../core/api/json.dart';
import '../../../core/session/session_providers.dart';
import '../domain/scheduled_item.dart';

/// Which days a list shows: what waits for an answer in the whole workspace, or the days of one item that come or that
/// somebody decided about.
enum OccurrencePart { waiting, coming, past }

/// [itemId] is null for [OccurrencePart.waiting].
typedef OccurrenceQuery = ({OccurrencePart part, String? itemId});

/// `packages/contracts/openapi/scheduled.yaml`.
class ScheduledApi {
  const ScheduledApi(this._api);

  final ApiClient _api;

  // What repeats --------------------------------------------------------------------------------------------------

  Future<Json> itemsRaw(FlowDirection direction, {required int limit, String? cursor}) =>
      _api.get('/scheduled-items', query: {'filter[direction]': direction.name, 'limit': '$limit', 'cursor': cursor});

  /// The instalments on the credit card [accountId].
  Future<Json> cardInstalmentsRaw(String accountId, {String? cursor}) => _api.get(
    '/scheduled-items',
    query: {
      'filter[kind]': ScheduledKind.cardInstallment.api,
      'filter[account_id]': accountId,
      'limit': '20',
      'cursor': cursor,
    },
  );

  /// What was bought with the account [accountId] and is recorded, the latest first.
  Future<Json> purchasesRaw(String accountId, {String? cursor}) => _api.get(
    '/transactions',
    query: {
      'filter[account_id]': accountId,
      'filter[type]': 'expense',
      'filter[status]': 'posted',
      'limit': '25',
      'cursor': cursor,
    },
  );

  Future<ScheduledItem> item(String id) async =>
      ScheduledItem.fromJson(_record(await _api.get('/scheduled-items/$id')));

  Future<ScheduledItem> create(Json body, {required IdempotencyKey once}) async =>
      ScheduledItem.fromJson(_record(await _api.post('/scheduled-items', body: body, idempotency: once)));

  Future<ScheduledItem> update(String id, Json changes) async =>
      ScheduledItem.fromJson(_record(await _api.patch('/scheduled-items/$id', body: changes)));

  Future<void> delete(String id) => _api.delete('/scheduled-items/$id');

  Future<ScheduledItem> pause(String id) async =>
      ScheduledItem.fromJson(_record(await _api.post('/scheduled-items/$id/pause')));

  Future<ScheduledItem> resume(String id) async =>
      ScheduledItem.fromJson(_record(await _api.post('/scheduled-items/$id/resume')));

  /// All that is left is paid at once.
  Future<ScheduledItem> settle(String id, Json body, {required IdempotencyKey once}) async => ScheduledItem.fromJson(
    _record(await _api.post('/scheduled-items/$id/early-settle', body: body, idempotency: once)),
  );

  /// The next days of a schedule, or every payment of a plan. Nothing is saved.
  Future<SchedulePreview> preview(Json body) async =>
      SchedulePreview.fromJson(asJson((await _api.post('/scheduled-items/preview', body: body))['data']));

  // The days ------------------------------------------------------------------------------------------------------

  /// [until] is the last day to ask for.
  Future<Json> occurrencesRaw(OccurrenceQuery query, {required int limit, String? until, String? cursor}) => _api.get(
    '/scheduled-occurrences',
    query: {
      'filter[scheduled_item_id]': query.itemId,
      'filter[status]': query.part == OccurrencePart.past ? 'posted,skipped' : 'open',
      'filter[due_on][to]': until,
      'sort': query.part == OccurrencePart.past ? '-due_on' : 'due_on',
      'limit': '$limit',
      'cursor': cursor,
    },
  );

  Future<Occurrence> confirm(String id, Json body, {required IdempotencyKey once}) async => Occurrence.fromJson(
    _record(await _api.post('/scheduled-occurrences/$id/confirm', body: body, idempotency: once)),
  );

  Future<Occurrence> skip(String id) async =>
      Occurrence.fromJson(_record(await _api.post('/scheduled-occurrences/$id/skip')));

  Future<Occurrence> reopen(String id) async =>
      Occurrence.fromJson(_record(await _api.post('/scheduled-occurrences/$id/reopen')));

  /// What the home widget shows.
  Future<Json> upcomingRaw() async {
    final json = await _api.get('/dashboard', query: {'keys': 'upcoming'});
    for (final widget in asJsonList(json['widgets'])) {
      if (widget case {'key': 'upcoming', 'data': final Json data}) return data;
    }
    throw const ServerFailure(code: 'unexpected_response');
  }

  /// Without an id nobody knows what the answer is about: the same as no answer.
  static Json _record(Json json) {
    final data = asJson(json['data']);
    return asString(data['id']).isEmpty ? throw const ServerFailure(code: 'unexpected_response') : data;
  }
}

final scheduledApiProvider = Provider<ScheduledApi>((ref) => ScheduledApi(ref.watch(apiClientProvider)));
