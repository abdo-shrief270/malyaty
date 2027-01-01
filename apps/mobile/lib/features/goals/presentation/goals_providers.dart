import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../core/api/idempotency_key.dart';
import '../../../core/api/json.dart';
import '../../projects/projects_feature.dart'
    show
        HomeWidgetLoader,
        Loaded,
        WorkChange,
        WorkChanges,
        WorkFeed,
        WorkFeedLoader,
        WorkRecordLoader,
        onlyOf,
        workOwnerProvider;
import '../../transactions/transactions_feature.dart' show Transaction, transactionChangesProvider;
import '../../../core/session/session_providers.dart' show Owned;
import '../data/goals_api.dart';
import '../domain/goal.dart';

/// The writes on goals and on what was put in them. The state is the last one, and whatever shows a goal listens to it.
class GoalChanges extends WorkChanges<Goal> {
  GoalsApi get _api => ref.read(goalsApiProvider);

  Future<Goal> create(Json body, {required IdempotencyKey once}) =>
      write(() => _api.create(body, once: once), saved: (goal) => goal);

  Future<Goal> save(String id, Json changes) => write(() => _api.update(id, changes), saved: (goal) => goal);

  Future<void> delete(String id) => remove(id, () => _api.delete(id));

  Future<Goal> putAside(String id, Json body, {required IdempotencyKey once}) =>
      write(() => _api.contribute(id, body, once: once), saved: (goal) => goal);

  /// The goal stays: only its answer is old.
  Future<void> takeBack(String goalId, String id) => remove(null, () => _api.takeBack(goalId, id));
}

final goalChangesProvider = NotifierProvider<GoalChanges, WorkChange<Goal>?>(GoalChanges.new);

/// A cancelled transaction counts in no goal any more.
void _followMoney(Ref ref) => ref.listen(transactionChangesProvider, (_, _) => ref.invalidateSelf());

// ---------------------------------------------------------------------------------------------------------------
// Lists

class GoalFeedLoader extends WorkFeedLoader<Goal> {
  GoalFeedLoader(this.show);

  final GoalShow show;

  @override
  void listen() {
    ref.listen(goalChangesProvider, (_, change) => follow(change));
    _followMoney(ref);
  }

  @override
  Future<Json> page(String? cursor) => ref.read(goalsApiProvider).goalsRaw(show, cursor: cursor);

  @override
  Goal parse(Json json) => Goal.fromJson(json);

  @override
  Json forPhone(Json json) => Goal.forPhone(json);

  @override
  String? get cacheName => show == GoalShow.current ? 'goals' : null;

  @override
  bool get isOfOneWorkspace => false;

  @override
  String idOf(Goal item) => item.id;

  @override
  bool matches(Goal item) => show.statuses.contains(item.status);
}

final goalFeedLoaderProvider = AsyncNotifierProvider.autoDispose
    .family<GoalFeedLoader, Owned<WorkFeed<Goal>>, GoalShow>(GoalFeedLoader.new);

/// The goals of the current workspace. [goalFeedLoaderProvider] loads the next page.
final goalFeedProvider = Provider.autoDispose.family<AsyncValue<WorkFeed<Goal>>, GoalShow>(
  (ref, show) => onlyOf(ref.watch(goalFeedLoaderProvider(show)), ref.watch(workOwnerProvider)),
);

/// What was put in one goal.
class ContributionFeedLoader extends WorkFeedLoader<GoalContribution> {
  ContributionFeedLoader(this.goalId);

  final String goalId;

  @override
  void listen() {
    ref.listen(goalChangesProvider, (_, change) {
      // Nothing is asked about a goal that is gone.
      if (change?.goneId != goalId) ref.invalidateSelf();
    });
    _followMoney(ref);
  }

  @override
  Future<Json> page(String? cursor) => ref.read(goalsApiProvider).contributionsRaw(goalId, cursor: cursor);

  @override
  GoalContribution parse(Json json) => GoalContribution.fromJson(json);

  @override
  bool get isOfOneWorkspace => true;

  @override
  String idOf(GoalContribution item) => item.id;

  @override
  bool matches(GoalContribution item) => true;
}

final contributionFeedLoaderProvider = AsyncNotifierProvider.autoDispose
    .family<ContributionFeedLoader, Owned<WorkFeed<GoalContribution>>, String>(ContributionFeedLoader.new);

final contributionFeedProvider = Provider.autoDispose.family<AsyncValue<WorkFeed<GoalContribution>>, String>(
  (ref, goalId) => onlyOf(ref.watch(contributionFeedLoaderProvider(goalId)), ref.watch(workOwnerProvider)),
);

/// What a goal in [currency] can name as the transaction its money moved with.
typedef MovedQuery = ({String currency, String search});

class MovedFeedLoader extends WorkFeedLoader<Transaction> {
  MovedFeedLoader(this.query);

  final MovedQuery query;

  @override
  void listen() => _followMoney(ref);

  @override
  Future<Json> page(String? cursor) =>
      ref.read(goalsApiProvider).transactionsRaw(query.currency, search: query.search, cursor: cursor);

  @override
  Transaction parse(Json json) => Transaction.fromJson(json);

  @override
  bool get isOfOneWorkspace => true;

  @override
  String idOf(Transaction item) => item.id;

  @override
  bool matches(Transaction item) => true;
}

final movedFeedLoaderProvider = AsyncNotifierProvider.autoDispose
    .family<MovedFeedLoader, Owned<WorkFeed<Transaction>>, MovedQuery>(MovedFeedLoader.new);

final movedFeedProvider = Provider.autoDispose.family<AsyncValue<WorkFeed<Transaction>>, MovedQuery>(
  (ref, query) => onlyOf(ref.watch(movedFeedLoaderProvider(query)), ref.watch(workOwnerProvider)),
);

// ---------------------------------------------------------------------------------------------------------------
// One goal

/// One goal by its id. It stays in memory only.
class GoalLoader extends WorkRecordLoader<Goal> {
  GoalLoader(this.id);

  final String id;

  @override
  bool get isOfOneWorkspace => true;

  @override
  void listen() {
    ref.listen(goalChangesProvider, (_, change) {
      if (change?.goneId == id) return leave();
      if (change?.saved case final saved? when saved.id == id) put(change!.owner, saved);
      _reload();
    });
    ref.listen(transactionChangesProvider, (_, _) => _reload());
  }

  void _reload() {
    if (!isGone) ref.invalidateSelf();
  }

  @override
  Future<Goal> fetch(bool Function() goOn) => ref.read(goalsApiProvider).goal(id);
}

final goalLoaderProvider = AsyncNotifierProvider.autoDispose.family<GoalLoader, Owned<Loaded<Goal>>, String>(
  GoalLoader.new,
);

final goalProvider = Provider.autoDispose.family<AsyncValue<Loaded<Goal>>, String>(
  (ref, id) => onlyOf(ref.watch(goalLoaderProvider(id)), ref.watch(workOwnerProvider)),
);

// ---------------------------------------------------------------------------------------------------------------
// The home page

class GoalsWidgetLoader extends HomeWidgetLoader {
  @override
  String get cacheName => 'goals.home';

  @override
  void listen() {
    super.listen();
    ref.listen(goalChangesProvider, (_, _) => ref.invalidateSelf());
    _followMoney(ref);
  }

  @override
  Future<Json?> fetch() => ref.read(goalsApiProvider).widgetRaw();

  @override
  Json forPhone(Json json) => {'goals': asJsonList(json['goals']).map(Goal.forPhone).toList()};
}

final goalsWidgetLoaderProvider = AsyncNotifierProvider.autoDispose<GoalsWidgetLoader, Owned<Json?>>(
  GoalsWidgetLoader.new,
);

/// The goals of the home widget, the nearest day first, or null when the API has no data for it.
final goalsWidgetProvider = Provider.autoDispose<AsyncValue<List<Goal>?>>(
  (ref) => onlyOf(
    ref.watch(goalsWidgetLoaderProvider),
    ref.watch(workOwnerProvider),
  ).whenData((json) => json == null ? null : asJsonList(json['goals']).map(Goal.fromJson).toList()),
);
