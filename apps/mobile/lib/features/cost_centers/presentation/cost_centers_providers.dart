import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../core/api/idempotency_key.dart';
import '../../../core/api/json.dart';
import '../../../core/session/session_providers.dart';
import '../../accounts/accounts_feature.dart' show accountsLoaderProvider;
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
import '../../scheduled/scheduled_feature.dart' show scheduledChangesProvider;
import '../../transactions/transactions_feature.dart' show transactionChangesProvider;
import '../data/cost_centers_api.dart';
import '../domain/cost_center.dart';

/// The writes on cars and other things, their fuel and what is to be remembered. Whatever shows some of it listens to them.
class CostCenterChanges extends WorkChanges<CostCenter> {
  CostCentersApi get _api => ref.read(costCentersApiProvider);

  /// Money left an account, or is back in it.
  void _moved() {
    ref.read(transactionChangesProvider.notifier).reload();
    ref.read(accountsLoaderProvider.notifier).balancesChanged();
  }

  Future<CostCenter> create(Json body) => write(() => _api.create(body), saved: (one) => one);

  Future<CostCenter> save(String id, Json changes) => write(() => _api.update(id, changes), saved: (one) => one);

  Future<void> delete(String id) => remove(id, () => _api.delete(id));

  Future<AssetLog> addLog(String id, Json body, {required IdempotencyKey once}) =>
      write(() => _api.addLog(id, body, once: once), also: body.containsKey('amount') ? _moved : null);

  Future<AssetLog> saveLog(String id, String logId, Json changes) => write(() => _api.updateLog(id, logId, changes));

  Future<void> deleteLog(String id, String logId, {required bool cancelsExpense}) => remove(
    null,
    () => _api.deleteLog(id, logId, cancelsExpense: cancelsExpense),
    also: cancelsExpense ? _moved : null,
  );

  Future<AssetReminder> addReminder(String id, Json body) => write(() => _api.addReminder(id, body));

  Future<AssetReminder> saveReminder(AssetReminder reminder, Json changes) =>
      write(() => _api.updateReminder(reminder.assetId, reminder.id, changes));

  Future<void> deleteReminder(AssetReminder reminder) =>
      remove(null, () => _api.deleteReminder(reminder.assetId, reminder.id));

  Future<AssetReminder> complete(AssetReminder reminder, Json body) =>
      write(() => _api.completeReminder(reminder.assetId, reminder.id, body));

  Future<AssetReminder> snooze(AssetReminder reminder, String until) =>
      write(() => _api.snoozeReminder(reminder.assetId, reminder.id, until));
}

final costCenterChangesProvider = NotifierProvider<CostCenterChanges, WorkChange<CostCenter>?>(CostCenterChanges.new);

// ---------------------------------------------------------------------------------------------------------------
// Lists

/// All of one type, or of every one. Or the archive.
typedef CostCenterQuery = ({CostCenterType? type, bool isArchived});

const CostCenterQuery costCentersInUse = (type: null, isArchived: false);

class CostCenterFeedLoader extends WorkFeedLoader<CostCenter> {
  CostCenterFeedLoader(this.query);

  final CostCenterQuery query;

  @override
  void listen() => ref.listen(costCenterChangesProvider, (_, change) => follow(change));

  /// The navigation leads to it, so the last answer is there without a connection too.
  @override
  String? get cacheName => query == costCentersInUse ? 'cost_centers' : null;

  @override
  Json forPhone(Json json) => json;

  @override
  Future<Json> page(String? cursor) =>
      ref.read(costCentersApiProvider).costCentersRaw(type: query.type, isArchived: query.isArchived, cursor: cursor);

  @override
  CostCenter parse(Json json) => CostCenter.fromJson(json);

  @override
  bool get isOfOneWorkspace => false;

  @override
  String idOf(CostCenter item) => item.id;

  @override
  bool matches(CostCenter item) => item.isArchived == query.isArchived && (query.type ?? item.type) == item.type;
}

final costCenterFeedLoaderProvider = AsyncNotifierProvider.autoDispose
    .family<CostCenterFeedLoader, Owned<WorkFeed<CostCenter>>, CostCenterQuery>(CostCenterFeedLoader.new);

final costCenterFeedProvider = Provider.autoDispose.family<AsyncValue<WorkFeed<CostCenter>>, CostCenterQuery>(
  (ref, query) => onlyOf(ref.watch(costCenterFeedLoaderProvider(query)), ref.watch(workOwnerProvider)),
);

// ---------------------------------------------------------------------------------------------------------------
// One of them

/// The page of one of them. An expense that was changed, or a payment that comes by itself, may be a part of it.
class AssetPageLoader extends WorkRecordLoader<AssetPage> {
  AssetPageLoader(this.id);

  final String id;

  @override
  bool get isOfOneWorkspace => true;

  /// The only car there is stands behind the navigation, so its last answer is there without a connection too.
  @override
  String get cacheName => 'cost_centers.$id';

  @override
  void listen() {
    void again() {
      if (!isGone) ref.invalidateSelf();
    }

    ref
      ..watch(_seesCostsProvider)
      ..listen(costCenterChangesProvider, (_, change) {
        if (change?.goneId == id) return leave();
        if (change?.saved case final saved? when saved.id == id) {
          if (shown?.value.value case final page?) put(change!.owner, page.withOne(saved));
        }
        again();
      })
      ..listen(transactionChangesProvider, (_, _) => again())
      ..listen(scheduledChangesProvider, (_, _) => again());
  }

  @override
  Future<Loaded<AssetPage>> ask(bool Function() goOn, void Function(Json json) keep) async {
    final json = await ref.read(costCentersApiProvider).pageRaw(id, withCosts: ref.read(_seesCostsProvider));
    keep(json);
    return (value: AssetPage.fromJson(json), stale: false);
  }

  @override
  Future<AssetPage> fetch(bool Function() goOn) => throw UnsupportedError('asked as it is kept');

  @override
  Loaded<AssetPage> cached(Json json) =>
      json.isEmpty ? throw const FormatException() : (value: AssetPage.fromJson(json), stale: true);
}

/// What was spent is for whoever may see transactions.
final _seesCostsProvider = Provider<bool>((ref) => ref.watch(canProvider('transactions.view')));

final assetPageLoaderProvider = AsyncNotifierProvider.autoDispose
    .family<AssetPageLoader, Owned<Loaded<AssetPage>>, String>(AssetPageLoader.new);

final assetPageProvider = Provider.autoDispose.family<AsyncValue<Loaded<AssetPage>>, String>(
  (ref, id) => onlyOf(ref.watch(assetPageLoaderProvider(id)), ref.watch(workOwnerProvider)),
);

/// One of them alone: a name for a transaction or a limit.
class CostCenterLoader extends WorkRecordLoader<CostCenter> {
  CostCenterLoader(this.id);

  final String id;

  @override
  bool get isOfOneWorkspace => true;

  @override
  void listen() => ref.listen(costCenterChangesProvider, (_, change) {
    if (change?.goneId == id) return leave();
    if (change?.saved case final saved? when saved.id == id) return put(change!.owner, saved);
  });

  @override
  Future<CostCenter> fetch(bool Function() goOn) => ref.read(costCentersApiProvider).costCenter(id);
}

final costCenterLoaderProvider = AsyncNotifierProvider.autoDispose
    .family<CostCenterLoader, Owned<Loaded<CostCenter>>, String>(CostCenterLoader.new);

final costCenterProvider = Provider.autoDispose.family<AsyncValue<Loaded<CostCenter>>, String>(
  (ref, id) => onlyOf(ref.watch(costCenterLoaderProvider(id)), ref.watch(workOwnerProvider)),
);

/// What belongs to one of them, as a list.
abstract class _PartsLoader<T> extends WorkFeedLoader<T> {
  _PartsLoader(this.assetId);

  final String assetId;

  @override
  void listen() => ref
    ..listen(costCenterChangesProvider, (_, change) {
      // Nothing is asked about one that is gone.
      if (change?.goneId != assetId) ref.invalidateSelf();
    })
    ..listen(transactionChangesProvider, (_, _) => ref.invalidateSelf());

  @override
  bool get isOfOneWorkspace => true;

  @override
  bool matches(T item) => true;
}

/// Fuel and odometer, the latest day first.
class AssetLogsLoader extends _PartsLoader<AssetLog> {
  AssetLogsLoader(super.assetId);

  @override
  Future<Json> page(String? cursor) => ref.read(costCentersApiProvider).logsRaw(assetId, cursor: cursor);

  @override
  AssetLog parse(Json json) => AssetLog.fromJson(json);

  @override
  String idOf(AssetLog item) => item.id;
}

final assetLogsLoaderProvider = AsyncNotifierProvider.autoDispose
    .family<AssetLogsLoader, Owned<WorkFeed<AssetLog>>, String>(AssetLogsLoader.new);

final assetLogsProvider = Provider.autoDispose.family<AsyncValue<WorkFeed<AssetLog>>, String>(
  (ref, id) => onlyOf(ref.watch(assetLogsLoaderProvider(id)), ref.watch(workOwnerProvider)),
);

/// What is to be remembered about it, and what is done.
class AssetRemindersLoader extends _PartsLoader<AssetReminder> {
  AssetRemindersLoader(super.assetId);

  @override
  Future<Json> page(String? cursor) => ref.read(costCentersApiProvider).remindersRaw(assetId);

  @override
  AssetReminder parse(Json json) => AssetReminder.fromJson(json);

  @override
  String idOf(AssetReminder item) => item.id;
}

final assetRemindersLoaderProvider = AsyncNotifierProvider.autoDispose
    .family<AssetRemindersLoader, Owned<WorkFeed<AssetReminder>>, String>(AssetRemindersLoader.new);

final assetRemindersProvider = Provider.autoDispose.family<AsyncValue<WorkFeed<AssetReminder>>, String>(
  (ref, id) => onlyOf(ref.watch(assetRemindersLoaderProvider(id)), ref.watch(workOwnerProvider)),
);

// ---------------------------------------------------------------------------------------------------------------
// The home page

class AssetRemindersWidgetLoader extends HomeWidgetLoader {
  @override
  String get cacheName => 'cost_centers.home';

  @override
  void listen() {
    super.listen();
    ref
      ..listen(costCenterChangesProvider, (_, _) => ref.invalidateSelf())
      ..listen(scheduledChangesProvider, (_, _) => ref.invalidateSelf());
  }

  @override
  Future<Json?> fetch() => ref.read(costCentersApiProvider).widgetRaw();
}

final assetRemindersWidgetLoaderProvider = AsyncNotifierProvider.autoDispose<AssetRemindersWidgetLoader, Owned<Json?>>(
  AssetRemindersWidgetLoader.new,
);

/// The data of the home widget `asset_reminders`, or null when the API has none for it.
final assetRemindersWidgetProvider = Provider.autoDispose<AsyncValue<AssetReminders?>>(
  (ref) => onlyOf(
    ref.watch(assetRemindersWidgetLoaderProvider),
    ref.watch(workOwnerProvider),
  ).whenData((json) => json == null ? null : readReminders(json)),
);
