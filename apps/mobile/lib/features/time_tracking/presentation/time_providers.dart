import 'dart:async';

import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../core/api/json.dart';
import '../../../core/session/session_providers.dart';
import '../../../core/storage/display_cache.dart';
import '../../currency/currency_feature.dart' show isoDay;
import '../../projects/projects_feature.dart';
import '../data/time_api.dart';
import '../domain/time_entry.dart';

/// The writes on time. The state is the last one, and whatever shows time listens to it. Projects say how many hours are
/// on them, so they load again too.
class TimeChanges extends WorkChanges<TimeEntry> {
  TimeApi get _api => ref.read(timeApiProvider);

  void _projects() => ref.read(projectChangesProvider.notifier).reload();

  Future<TimeEntry> create(Json body) => write(() => _api.create(body), saved: (entry) => entry, also: _projects);

  Future<TimeEntry> save(String id, Json changes) =>
      write(() => _api.update(id, changes), saved: (entry) => entry, also: _projects);

  Future<void> delete(String id) => remove(id, () => _api.delete(id), also: _projects);
}

final timeChangesProvider = NotifierProvider<TimeChanges, WorkChange<TimeEntry>?>(TimeChanges.new);

String _today(Ref ref) => isoDay(ref.read(clockProvider)().toLocal());

// ---------------------------------------------------------------------------------------------------------------
// The list

class TimeFeedLoader extends WorkFeedLoader<TimeEntry> {
  TimeFeedLoader(this.query);

  final TimeQuery query;

  @override
  void listen() {
    ref.listen(timeChangesProvider, (_, change) => follow(change));
    // Its name, or what of it is on an invoice.
    ref.listen(projectChangesProvider, (_, _) => ref.invalidateSelf());
  }

  @override
  Future<Json> page(String? cursor) => ref.read(timeApiProvider).entriesRaw(query, cursor: cursor);

  @override
  TimeEntry parse(Json json) => TimeEntry.fromJson(json);

  @override
  Json forPhone(Json json) => TimeEntry.forPhone(json);

  /// The list the screen opens with: the week it is.
  @override
  String? get cacheName => query.projectId == null && query.from == weekStart(_today(ref)) ? 'time' : null;

  @override
  WorkFeed<TimeEntry> cached(Json json) {
    final last = super.cached(json);
    // It may be from a week that is over.
    return WorkFeed(items: [...last.items.where(matches)], fromCache: true);
  }

  @override
  bool get isOfOneWorkspace => query.projectId != null;

  @override
  String idOf(TimeEntry item) => item.id;

  @override
  bool matches(TimeEntry item) {
    final TimeQuery(:projectId, :from, :to) = query;
    return (projectId == null || item.project.id == projectId) &&
        (from == null || item.workedOn.compareTo(from) >= 0) &&
        (to == null || item.workedOn.compareTo(to) <= 0);
  }

  /// The latest day first.
  @override
  List<TimeEntry> placed(List<TimeEntry> items, TimeEntry item, int at) {
    final day = item.workedOn;
    final stays =
        at >= 0 &&
        (at == 0 || items[at - 1].workedOn.compareTo(day) >= 0) &&
        (at == items.length || items[at].workedOn.compareTo(day) <= 0);
    final first = items.indexWhere((other) => other.workedOn.compareTo(day) <= 0);
    return [...items]..insert(stays ? at : (first < 0 ? items.length : first), item);
  }
}

final timeFeedLoaderProvider = AsyncNotifierProvider.autoDispose
    .family<TimeFeedLoader, Owned<WorkFeed<TimeEntry>>, TimeQuery>(TimeFeedLoader.new);

final timeFeedProvider = Provider.autoDispose.family<AsyncValue<WorkFeed<TimeEntry>>, TimeQuery>(
  (ref, query) => onlyOf(ref.watch(timeFeedLoaderProvider(query)), ref.watch(workOwnerProvider)),
);

/// All the time of one project.
TimeQuery timeOf(String projectId) => (projectId: projectId, from: null, to: null, toInvoice: false);

// ---------------------------------------------------------------------------------------------------------------
// What it adds up to

/// The time of this week and of this month, and what of all of it can go on an invoice.
typedef TimeSums = ({TimeTotals week, TimeTotals month, TimeTotals open});

/// The sums of everybody's time, or of the time on one project.
class TimeSumsLoader extends WorkRecordLoader<TimeSums> {
  TimeSumsLoader(this.projectId);

  final String? projectId;

  @override
  bool get isOfOneWorkspace => projectId != null;

  @override
  void listen() {
    ref.listen(timeChangesProvider, (_, _) => ref.invalidateSelf());
    // The price of its hours.
    ref.listen(projectChangesProvider, (_, _) => ref.invalidateSelf());
  }

  @override
  Future<TimeSums> fetch(bool Function() goOn) async {
    final api = ref.read(timeApiProvider);
    final today = _today(ref);
    Future<TimeTotals> of({String? from, bool toInvoice = false}) =>
        api.totals((projectId: projectId, from: from, to: from == null ? null : today, toInvoice: toInvoice));
    final [week, month, open] = await Future.wait([
      of(from: weekStart(today)),
      of(from: monthStart(today)),
      of(toInvoice: true),
    ]);
    return (week: week, month: month, open: open);
  }
}

final timeSumsLoaderProvider = AsyncNotifierProvider.autoDispose
    .family<TimeSumsLoader, Owned<Loaded<TimeSums>>, String?>(TimeSumsLoader.new);

final timeSumsProvider = Provider.autoDispose.family<AsyncValue<Loaded<TimeSums>>, String?>(
  (ref, projectId) => onlyOf(ref.watch(timeSumsLoaderProvider(projectId)), ref.watch(workOwnerProvider)),
);

// ---------------------------------------------------------------------------------------------------------------
// The home page

class TimeWeekLoader extends HomeWidgetLoader {
  static const key = 'time_week';

  @override
  String get cacheName => 'time.home';

  @override
  void listen() {
    super.listen();
    ref.listen(timeChangesProvider, (_, _) => ref.invalidateSelf());
    ref.listen(projectChangesProvider, (_, _) => ref.invalidateSelf());
  }

  @override
  Future<Json?> fetch() => ref.read(projectsApiProvider).widgetRaw(key);

  /// Hours of a week that is over are not the ones of this week.
  @override
  Json? cached(Json json) =>
      json['from'] == weekStart(_today(ref)) ? json : throw const FormatException('The week is over.');
}

final timeWeekLoaderProvider = AsyncNotifierProvider.autoDispose<TimeWeekLoader, Owned<Json?>>(TimeWeekLoader.new);

typedef TimeWeek = ({int minutes, int notInvoiced});

/// The hours of the home widget, or null when the API has no data for it.
final timeWeekProvider = Provider.autoDispose<AsyncValue<TimeWeek?>>(
  (ref) => onlyOf(ref.watch(timeWeekLoaderProvider), ref.watch(workOwnerProvider)).whenData(
    (json) => json == null ? null : (minutes: asInt(json['minutes']), notInvoiced: asInt(json['not_invoiced_minutes'])),
  ),
);

// ---------------------------------------------------------------------------------------------------------------
// What a form starts with

/// A project as the form for time needs it. [isPaid] is whether its client pays by the hour, or for extra hours.
typedef TimedProject = ({String id, String name, bool isPaid});

TimedProject timedProject(Project project) =>
    (id: project.id, name: project.name, isPaid: !project.isFixed || project.hourlyRate != null);

/// The project this user added time to last on this phone, in this workspace. It is kept with what the phone shows, so
/// signing out forgets it.
class LastProject {
  const LastProject(this._ref);

  final Ref _ref;

  String get _name =>
      'time.last_project.${_ref.read(currentUserProvider)?.id ?? ''}.${_ref.read(currentWorkspaceIdProvider) ?? ''}';

  TimedProject? get value {
    final json = _ref.read(displayCacheProvider).read(_name);
    final id = asString(json?['id']);
    return id.isEmpty ? null : (id: id, name: asString(json!['name']), isPaid: asBool(json['is_paid']));
  }

  void remember(TimedProject? project) => unawaited(
    _ref.read(displayCacheProvider).write(_name, {
      if (project != null) ...{'id': project.id, 'name': project.name, 'is_paid': project.isPaid},
    }),
  );
}

final lastProjectProvider = Provider<LastProject>((ref) {
  ref.watch(workOwnerProvider);
  return LastProject(ref);
});
