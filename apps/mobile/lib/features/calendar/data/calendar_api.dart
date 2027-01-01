import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../core/api/api_client.dart';
import '../../../core/api/api_failure.dart';
import '../../../core/api/json.dart';
import '../../../core/session/session_providers.dart';
import '../domain/calendar.dart';

/// The routes of packages/contracts/openapi/calendar.yaml.
class CalendarApi {
  const CalendarApi(this._api);

  final ApiClient _api;

  Future<Json> monthRaw(String month) {
    final (:from, :to) = daysOf(month);
    return _api.get('/calendar', query: {'from': from, 'to': to});
  }

  Future<Json> feedsRaw() => _api.get('/calendar-feeds');

  /// Makes a new one each time: two of the same content are two.
  Future<MadeFeed> makeFeed({required String name, required List<FeedPart> include, required bool showsAmounts}) async {
    final json = await _api.post(
      '/calendar-feeds',
      body: {
        'name': name,
        'include': [for (final part in include) part.word],
        'shows_amounts': showsAmounts,
      },
    );
    final address = Uri.tryParse(asString(asJson(json['meta'])['url']));
    // Made, and no address to show: as if the answer had been lost.
    if (address == null || !address.hasAuthority) throw const ServerFailure(code: 'unexpected_response');
    return MadeFeed(CalendarFeed.fromJson(asJson(json['data'])), address);
  }

  Future<void> deleteFeed(String id) => _api.delete('/calendar-feeds/$id');
}

final calendarApiProvider = Provider<CalendarApi>((ref) => CalendarApi(ref.watch(apiClientProvider)));
