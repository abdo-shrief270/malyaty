import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../core/api/api_client.dart';
import '../../../core/api/api_failure.dart';
import '../../../core/api/json.dart';
import '../../../core/session/session_providers.dart';
import '../../projects/projects_feature.dart' show recordOf;
import '../domain/time_entry.dart';

/// The routes of packages/contracts/openapi/time_tracking.yaml.
class TimeApi {
  const TimeApi(this._api);

  final ApiClient _api;

  /// One page, the latest day first, as the API sent it.
  Future<Json> entriesRaw(TimeQuery query, {String? cursor, int limit = 50}) => _api.get(
    '/time-entries',
    query: {
      'limit': '$limit',
      'cursor': cursor,
      'filter[project_id]': query.projectId,
      'filter[worked_on][from]': query.from,
      'filter[worked_on][to]': query.to,
      if (query.toInvoice) ...{'filter[billable]': 'true', 'filter[invoiced]': 'false'},
    },
  );

  /// What it adds up to.
  Future<TimeTotals> totals(TimeQuery query) async {
    final totals = asJson(asJson((await entriesRaw(query, limit: 1))['meta'])['totals']);
    if (totals.isEmpty) throw const ServerFailure(code: 'unexpected_response');
    return TimeTotals.fromJson(totals);
  }

  /// All time that can go on the next invoice, of one project with [projectId], the latest day first.
  Future<List<TimeEntry>> toInvoice({String? projectId}) async {
    final found = <TimeEntry>[];
    String? cursor;
    do {
      final json = await entriesRaw(
        (projectId: projectId, from: null, to: null, toInvoice: true),
        cursor: cursor,
        limit: 100,
      );
      found.addAll(asJsonList(json['data']).map(TimeEntry.fromJson));
      cursor = asStringOrNull(asJson(json['meta'])['next_cursor']);
    } while (cursor != null);
    return found;
  }

  Future<TimeEntry> create(Json body) async =>
      TimeEntry.fromJson(recordOf(await _api.post('/time-entries', body: body)));

  /// [changes] holds only what changes.
  Future<TimeEntry> update(String id, Json changes) async =>
      TimeEntry.fromJson(recordOf(await _api.patch('/time-entries/$id', body: changes)));

  Future<void> delete(String id) => _api.delete('/time-entries/$id');
}

final timeApiProvider = Provider<TimeApi>((ref) => TimeApi(ref.watch(apiClientProvider)));
