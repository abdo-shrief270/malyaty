import 'dart:async';

import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../core/api/api_failure.dart';
import '../../../core/api/json.dart';
import '../../../core/session/session_providers.dart';
import '../../../core/storage/display_cache.dart';
import '../../accounts/accounts_feature.dart' show accountsLoaderProvider;
import '../../categories/categories_feature.dart' show categoriesProvider;
import '../../contacts/contacts_feature.dart' show contactsChangesProvider;
import '../../currency/currency_feature.dart' show isoDay, rateChangesProvider;
import '../../transactions/transactions_feature.dart' show transactionChangesProvider;
import '../data/reports_api.dart';
import '../domain/report.dart';
import '../domain/report_query.dart';

/// Whether the last answer may stand in for [failure]: only when the API gave none. A refusal is shown as one.
bool _mayShowLast(ApiFailure failure) =>
    failure is NetworkFailure || failure is ServerFailure || failure is RateLimitedFailure;

final _userIdProvider = Provider<String>((ref) => ref.watch(currentUserProvider)?.id ?? '');

/// Who the numbers here belong to: a user in one workspace. Two members can get different ones.
final reportsOwnerProvider = Provider<String>(
  (ref) => CapabilitiesLoader.owner(ref.watch(_userIdProvider), ref.watch(currentWorkspaceIdProvider)),
);

/// Today on the phone, `YYYY-MM-DD`.
String todayOnPhone(DateTime Function() clock) => isoDay(clock().toLocal());

/// An answer with whether it is an earlier one, shown because the API could not be reached.
typedef Loaded<T> = ({T value, bool stale});

/// What [loaded] holds for [owner], as a screen shows it: the last answer while it loads again, never the one of another
/// workspace, and nothing once the API refused it.
AsyncValue<T> _onlyOf<T>(AsyncValue<Owned<T>> loaded, String owner) {
  final last = loaded.value;
  final failed = loaded.hasError && !loaded.isLoading;
  // An error here is a refusal: without an answer the last one stands in, see `build`. Also while it loads again after it.
  if (last != null && last.owner == owner && !loaded.hasError) return AsyncData(last.value);
  return failed ? AsyncError(loaded.error!, loaded.stackTrace!) : AsyncLoading<T>();
}

/// Loads one answer and keeps it up to date: it is asked for again after every write that can change a number or a name
/// in it. What the page opens with is kept on the phone for display, for one user in one workspace.
abstract class _Loader<T> extends AsyncNotifier<Owned<Loaded<T>>> {
  /// Which load is the latest: an older answer that comes in after it says nothing.
  int _load = 0;

  /// Whose it was at first.
  String? _firstOwner;

  /// The API's last word to an owner. It stands until the API answers again: what was on the screen before it is not
  /// shown any more, also when the next try gets no answer.
  ({String owner, ApiFailure failure})? _refused;

  static const _widgets = 'reports.widgets';

  static String _nameOf(ReportView view) => 'reports.${view.name}';

  /// Everything of this feature that can be on the phone.
  static final _allNames = [_widgets, for (final view in ReportView.values) _nameOf(view)];

  /// The name of what is kept, or null for an answer that is not.
  String? get cacheName;

  /// Whether the question names something of one workspace. It is never asked in another.
  bool get isOfOneWorkspace;

  Future<Json> fetch(ReportsApi api);

  T parse(Json json);

  /// Whether what the phone kept answers the question of today: "this month" of last month does not.
  bool fits(Json json);

  void _listen() {
    void again() => ref.invalidateSelf();
    // Not `watch`: the numbers stay on the screen while they load again.
    ref.listen(transactionChangesProvider, (_, _) => again());
    ref.listen(contactsChangesProvider, (_, _) => again());
    ref.listen(rateChangesProvider, (_, _) => again());
    // A write on the accounts, and one of another feature that moved balances. Reports do not load the accounts for it.
    ref.listen(accountsLoaderProvider, (before, now) {
      final list = now.value?.value;
      if ((list?.changed ?? false) && !identical(list, before?.value?.value)) again();
    }, weak: true);
    ref.listen<String?>(
      categoriesProvider.select(
        (loaded) => loaded.value?.all
            .map((c) => '${c.id} ${c.parentId} ${c.name} ${c.icon} ${c.color} ${c.isArchived}')
            .join('\n'),
      ),
      (before, now) => before != null && now != null && before != now ? again() : null,
      weak: true,
    );
  }

  @override
  Future<Owned<Loaded<T>>> build() async {
    final owner = ref.watch(reportsOwnerProvider);
    final userId = ref.watch(_userIdProvider);
    final workspaceId = ref.watch(currentWorkspaceIdProvider);
    _listen();
    final load = ++_load;
    final isElsewhere = isOfOneWorkspace && owner != (_firstOwner ??= owner);
    if (userId.isEmpty || workspaceId == null || isElsewhere) return Completer<Owned<Loaded<T>>>().future;
    final cache = ref.read(displayCacheProvider);
    final session = ref.read(sessionProvider.notifier);
    String onPhone(String name) => '$name.$userId.$workspaceId';
    final name = cacheName;
    try {
      final json = await fetch(ref.read(reportsApiProvider));
      if (load == _load) {
        _refused = null;
        if (name != null && session.isUser(userId)) unawaited(cache.write(onPhone(name), json));
      }
      return (owner: owner, value: (value: parse(json), stale: false));
    } on ApiFailure catch (failure) {
      if (failure is ForbiddenFailure && load == _load) {
        _refused = (owner: owner, failure: failure);
        // No longer allowed to see them: nothing of any report stays on the phone.
        if (session.isUser(userId)) {
          for (final name in _allNames) {
            unawaited(cache.write(onPhone(name), const {}));
          }
        }
      }
      if (!_mayShowLast(failure)) rethrow;
      if (_refused case (owner: final refused, failure: final refusal) when refused == owner) throw refusal;
      // What is on the screen is newer than what the phone kept.
      final last = state.value;
      if (last != null && last.owner == owner) return (owner: owner, value: (value: last.value.value, stale: true));
      final cached = name == null ? null : cache.read(onPhone(name));
      if (cached == null || cached.isEmpty || !fits(cached)) rethrow;
      return (owner: owner, value: (value: parse(cached), stale: true));
    }
  }

  /// Loads it again behind what is on the screen, for somebody who pulls it down.
  Future<void> refresh() async {
    ref.invalidateSelf();
    try {
      await future;
    } on ApiFailure {
      // The screen shows it.
    }
  }

  /// Whether [json] is about the month that it is now.
  bool _isOfThisMonth(Object? json) =>
      asString(asJson(json)['from']).startsWith(todayOnPhone(ref.read(clockProvider)).substring(0, 7));
}

// ---------------------------------------------------------------------------------------------------------------
// Reports

class ReportLoader extends _Loader<Report> {
  ReportLoader(this.query);

  final ReportQuery query;

  @override
  String? get cacheName => query.isOpening ? _Loader._nameOf(query.view) : null;

  @override
  bool get isOfOneWorkspace => query.isOfOneWorkspace;

  @override
  Future<Json> fetch(ReportsApi api) => api.reportRaw(query);

  @override
  Report parse(Json json) => Report.fromJson(query.view, json);

  @override
  bool fits(Json json) {
    final period = asJson(json['period']);
    return period['from'] == query.period.from && period['to'] == query.period.to;
  }
}

final reportLoaderProvider = AsyncNotifierProvider.autoDispose.family<ReportLoader, Owned<Loaded<Report>>, ReportQuery>(
  ReportLoader.new,
);

/// The report a query asks for, of the current workspace. Another one's is never shown.
final reportProvider = Provider.autoDispose.family<AsyncValue<Loaded<Report>>, ReportQuery>(
  (ref, query) => _onlyOf(ref.watch(reportLoaderProvider(query)), ref.watch(reportsOwnerProvider)),
);

// ---------------------------------------------------------------------------------------------------------------
// The widgets of the home screen

/// The keys of the widgets this feature draws.
const monthSummaryKey = 'month_summary';
const topCategoriesKey = 'top_categories';

/// The data of this feature's widgets, all from one request. A key that was asked for and has null has no data here, or
/// its part failed.
typedef WidgetData = ({Set<String> asked, Json data});

class HomeWidgetsLoader extends _Loader<WidgetData> {
  @override
  String get cacheName => _Loader._widgets;

  @override
  bool get isOfOneWorkspace => false;

  @override
  void _listen() {
    super._listen();
    // The member arranged the home screen, or pulled it down. In another workspace they come after this was asked for
    // the first time, and until then there was nothing to ask.
    ref.listen(capabilitiesProvider, (before, now) {
      if (now.value != null && !identical(before?.value, now.value)) ref.invalidateSelf();
    });
  }

  @override
  Future<Json> fetch(ReportsApi api) async {
    final offered = ref.read(capabilitiesProvider).value?.widgets ?? const <WidgetEntry>[];
    final keys = [
      for (final entry in offered)
        if (entry.key == monthSummaryKey || entry.key == topCategoriesKey) entry.key,
    ];
    if (keys.isEmpty) return const {};
    final data = await api.widgetsRaw(keys);
    return {for (final key in keys) key: data[key]};
  }

  @override
  WidgetData parse(Json json) => (asked: json.keys.toSet(), data: json);

  @override
  bool fits(Json json) => json.values.whereType<Json>().every((data) => _isOfThisMonth(data['period']));
}

final homeWidgetsLoaderProvider = AsyncNotifierProvider.autoDispose<HomeWidgetsLoader, Owned<Loaded<WidgetData>>>(
  HomeWidgetsLoader.new,
);

/// The data of the widget [key]: loading, failed, null when the API has none, or the data.
final homeWidgetProvider = Provider.autoDispose.family<AsyncValue<Loaded<Json?>>, String>((ref, key) {
  final loaded = _onlyOf(ref.watch(homeWidgetsLoaderProvider), ref.watch(reportsOwnerProvider));
  final value = loaded.value;
  // Shown again a moment ago: it is on its way.
  if (value != null && !value.value.asked.contains(key)) {
    return ref.watch(homeWidgetsLoaderProvider).isLoading
        ? const AsyncLoading()
        : AsyncData((value: null, stale: value.stale));
  }
  return loaded.whenData((loaded) {
    final data = loaded.value.data[key];
    return (value: data is Json ? data : null, stale: loaded.stale);
  });
});
