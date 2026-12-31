import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../core/api/api_client.dart';
import '../../../core/api/json.dart';
import '../../../core/session/session_providers.dart';
import '../domain/report_query.dart';

/// The routes of packages/contracts/openapi/reports.yaml, and `GET /dashboard` for the widgets of this feature.
class ReportsApi {
  const ReportsApi(this._api);

  final ApiClient _api;

  /// The `data` of a report, as the API sent it.
  Future<Json> reportRaw(ReportQuery query) async =>
      asJson((await _api.get(query.path, query: query.parameters))['data']);

  /// The data of the widgets [keys] by key, as the API sent it. What the API has no data for is null.
  Future<Json> widgetsRaw(List<String> keys) async {
    final json = await _api.get('/dashboard', query: {'keys': keys.join(',')});
    return {for (final widget in asJsonList(json['widgets'])) asString(widget['key']): widget['data']};
  }
}

final reportsApiProvider = Provider<ReportsApi>((ref) => ReportsApi(ref.watch(apiClientProvider)));
