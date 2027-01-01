import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../core/api/json.dart';
import '../../../core/device/device_channel.dart';
import '../../../core/session/session_providers.dart';
import '../../forecast/forecast_feature.dart' show KeptLoader, followMoney, monthOf;
import '../../projects/projects_feature.dart' show Loaded, WorkChange, WorkChanges, onlyOf, workOwnerProvider;
import '../data/calendar_api.dart';
import '../domain/calendar.dart';

/// The month on the phone. It is only what the first question is about: the answer says what day it is in the workspace.
final phoneMonthProvider = Provider.autoDispose<String>(
  (ref) => monthOf(ref.watch(clockProvider)().toLocal().toIso8601String()),
);

class CalendarLoader extends KeptLoader<CalendarMonth> {
  CalendarLoader(this.month);

  final String month;

  /// The phone keeps the month that the page opens with.
  @override
  String? get cacheName => month == ref.read(phoneMonthProvider) ? 'calendar' : null;

  @override
  void listen() => followMoney(ref, ref.invalidateSelf);

  @override
  Future<Json> raw() => ref.read(calendarApiProvider).monthRaw(month);

  @override
  CalendarMonth parse(Json json) {
    final answer = CalendarMonth.fromJson(asJson(json['data']));
    // What was kept can be of a month that has passed.
    return monthOf(answer.from) == month ? answer : throw const FormatException();
  }
}

final calendarLoaderProvider = AsyncNotifierProvider.autoDispose
    .family<CalendarLoader, Owned<Loaded<CalendarMonth>>, String>(CalendarLoader.new);

/// What is on the days of a month, `YYYY-MM`.
final calendarProvider = Provider.autoDispose.family<AsyncValue<Loaded<CalendarMonth>>, String>(
  (ref, month) => onlyOf(ref.watch(calendarLoaderProvider(month)), ref.watch(workOwnerProvider)),
);

// ---------------------------------------------------------------------------------------------------------------
// Addresses for calendars on a phone

/// The writes on them. The address of a new one goes back to who asked for it, and is not in the state.
class FeedChanges extends WorkChanges<CalendarFeed> {
  Future<MadeFeed> make({required String name, required List<FeedPart> include, required bool showsAmounts}) => write(
    () => ref.read(calendarApiProvider).makeFeed(name: name, include: include, showsAmounts: showsAmounts),
    saved: (made) => made.feed,
  );

  Future<void> delete(String id) => remove(id, () => ref.read(calendarApiProvider).deleteFeed(id));
}

final feedChangesProvider = NotifierProvider<FeedChanges, WorkChange<CalendarFeed>?>(FeedChanges.new);

class FeedsLoader extends KeptLoader<List<CalendarFeed>> {
  @override
  String get cacheName => 'calendar_feeds';

  @override
  void listen() => ref.listen(feedChangesProvider, (_, change) {
    final now = shown;
    if (change != null && now != null) {
      final gone = {?change.goneId, ?change.saved?.id};
      put(change.owner, [?change.saved, ...now.value.value.where((feed) => !gone.contains(feed.id))]);
    }
    ref.invalidateSelf();
  });

  @override
  Future<Json> raw() => ref.read(calendarApiProvider).feedsRaw();

  @override
  List<CalendarFeed> parse(Json json) => json['data'] is List
      ? [for (final feed in asJsonList(json['data'])) CalendarFeed.fromJson(feed)]
      : throw const FormatException();
}

final feedsLoaderProvider = AsyncNotifierProvider.autoDispose<FeedsLoader, Owned<Loaded<List<CalendarFeed>>>>(
  FeedsLoader.new,
);

/// The ones the member made here.
final feedsProvider = Provider.autoDispose<AsyncValue<Loaded<List<CalendarFeed>>>>(
  (ref) => onlyOf(ref.watch(feedsLoaderProvider), ref.watch(workOwnerProvider)),
);

/// The app on the phone that reads calendars.
final calendarAppProvider = Provider<CalendarApp>((ref) => const PlatformCalendarApp());
