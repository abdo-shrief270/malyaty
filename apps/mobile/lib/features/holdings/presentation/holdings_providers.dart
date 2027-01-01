import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../core/api/idempotency_key.dart';
import '../../../core/api/json.dart';
import '../../../core/session/session_providers.dart' show Owned;
import '../../accounts/accounts_feature.dart' show accountsLoaderProvider;
import '../../contacts/contacts_feature.dart' show contactsChangesProvider;
import '../../currency/currency_feature.dart' show rateChangesProvider;
import '../../projects/projects_feature.dart'
    show
        HomeWidgetLoader,
        Loaded,
        WorkChange,
        WorkChanges,
        WorkFeed,
        WorkFeedLoader,
        WorkLoader,
        WorkRecordLoader,
        onlyOf,
        workOwnerProvider;
import '../../scheduled/scheduled_feature.dart' show scheduledChangesProvider;
import '../../transactions/transactions_feature.dart' show transactionChangesProvider;
import '../data/holdings_api.dart';
import '../domain/holding.dart';

/// The writes on what is owned and on the prices of gold and silver. The state is the last one, and whatever shows a
/// holding, a total or a price listens to it.
class HoldingChanges extends WorkChanges<Holding> {
  HoldingsApi get _api => ref.read(holdingsApiProvider);

  /// The payouts of a certificate stand among what is to come.
  void _plans() => ref.read(scheduledChangesProvider.notifier).reload();

  Future<Holding> create(Json body, {required IdempotencyKey once}) => write(
    () => _api.create(body, once: once),
    saved: (holding) => holding,
    also: _plans,
  );

  Future<Holding> save(String id, Json changes) =>
      write(() => _api.update(id, changes), saved: (holding) => holding, also: _plans);

  Future<void> delete(String id) => remove(id, () => _api.delete(id), also: _plans);

  /// Notes a new estimate.
  Future<Holding> value(String id, Json body, {required IdempotencyKey once}) =>
      write(() => _api.value(id, body, once: once), saved: (holding) => holding);

  /// Types the price of a gram, or takes it away. All gold is worth something else then.
  Future<void> price(Json body) => write(() => _api.overridePrice(body));
}

final holdingChangesProvider = NotifierProvider<HoldingChanges, WorkChange<Holding>?>(HoldingChanges.new);

/// Loads [again] after everything that changes what somebody owns or owes: what they recorded, what is owed, what is paid in
/// parts, a rate, and the accounts themselves.
void followWorth(Ref ref) {
  void again() => ref.invalidateSelf();
  ref
    ..listen(holdingChangesProvider, (_, _) => again())
    ..listen(transactionChangesProvider, (_, _) => again())
    ..listen(contactsChangesProvider, (_, _) => again())
    ..listen(scheduledChangesProvider, (_, _) => again())
    ..listen(rateChangesProvider, (_, _) => again())
    // A write on the accounts. They are not loaded for it.
    ..listen(accountsLoaderProvider, (before, now) {
      final list = now.value?.value;
      if ((list?.changed ?? false) && !identical(list, before?.value?.value)) again();
    }, weak: true);
}

/// One answer about everything together, as the API sent it. Without a connection the last one is shown, and says so.
abstract class AnswerLoader extends WorkLoader<Loaded<Json>> {
  Future<Json> fetch();

  @override
  bool get isOfOneWorkspace => false;

  @override
  Future<Loaded<Json>> ask(bool Function() goOn, void Function(Json json) keep) async {
    final json = await fetch();
    keep(json);
    return (value: json, stale: false);
  }

  @override
  Loaded<Json> cached(Json json) => json.isEmpty ? throw const FormatException() : (value: json, stale: true);

  @override
  Loaded<Json> asLast(Loaded<Json> value) => (value: value.value, stale: true);

  @override
  Future<bool> refresh() async => await super.refresh() && !(state.value?.value.stale ?? true);
}

/// What an [AnswerLoader] holds for the current owner, read with [parse].
AsyncValue<Loaded<T>> answerOf<T>(Ref ref, AsyncValue<Owned<Loaded<Json>>> loaded, T Function(Json json) parse) =>
    onlyOf(loaded, ref.watch(workOwnerProvider)).whenData((last) => (value: parse(last.value), stale: last.stale));

// ---------------------------------------------------------------------------------------------------------------
// All of it together

class NetWorthLoader extends AnswerLoader {
  @override
  String get cacheName => 'holdings.worth';

  @override
  void listen() => followWorth(ref);

  @override
  Future<Json> fetch() => ref.read(holdingsApiProvider).netWorthRaw();
}

final netWorthLoaderProvider = AsyncNotifierProvider.autoDispose<NetWorthLoader, Owned<Loaded<Json>>>(
  NetWorthLoader.new,
);

final netWorthProvider = Provider.autoDispose<AsyncValue<Loaded<NetWorth>>>(
  (ref) => answerOf(ref, ref.watch(netWorthLoaderProvider), NetWorth.fromJson),
);

class NetWorthHistoryLoader extends AnswerLoader {
  @override
  String get cacheName => 'holdings.history';

  @override
  void listen() => followWorth(ref);

  @override
  Future<Json> fetch() => ref.read(holdingsApiProvider).historyRaw();
}

final netWorthHistoryLoaderProvider = AsyncNotifierProvider.autoDispose<NetWorthHistoryLoader, Owned<Loaded<Json>>>(
  NetWorthHistoryLoader.new,
);

final netWorthHistoryProvider = Provider.autoDispose<AsyncValue<Loaded<NetWorthHistory>>>(
  (ref) => answerOf(ref, ref.watch(netWorthHistoryLoaderProvider), NetWorthHistory.fromJson),
);

/// What a gram costs today. An old price is no price, so it is not kept on the phone.
class MetalPricesLoader extends AnswerLoader {
  @override
  void listen() => ref.listen(holdingChangesProvider, (_, _) => ref.invalidateSelf());

  @override
  Future<Json> fetch() => ref.read(holdingsApiProvider).pricesRaw();
}

final metalPricesLoaderProvider = AsyncNotifierProvider.autoDispose<MetalPricesLoader, Owned<Loaded<Json>>>(
  MetalPricesLoader.new,
);

final metalPricesProvider = Provider.autoDispose<AsyncValue<List<MetalPrice>>>(
  (ref) => answerOf(
    ref,
    ref.watch(metalPricesLoaderProvider),
    (json) => asJsonList(json['data']).map(MetalPrice.fromJson).toList(),
  ).whenData((loaded) => loaded.value),
);

/// The price of one [metal] of [karat], or null while it is not known.
MetalPrice? priceOf(List<MetalPrice>? prices, Metal metal, int karat) =>
    prices?.where((price) => price.metal == metal && price.karat == karat).firstOrNull;

// ---------------------------------------------------------------------------------------------------------------
// One by one

/// All of one type, or of every one. Or what was sold or ended.
typedef HoldingQuery = ({HoldingType? type, bool isArchived});

class HoldingFeedLoader extends WorkFeedLoader<Holding> {
  HoldingFeedLoader(this.query);

  final HoldingQuery query;

  @override
  void listen() {
    ref
      ..listen(holdingChangesProvider, (_, change) => follow(change))
      ..listen(rateChangesProvider, (_, _) => ref.invalidateSelf());
  }

  @override
  Future<Json> page(String? cursor) =>
      ref.read(holdingsApiProvider).holdingsRaw(type: query.type, isArchived: query.isArchived, cursor: cursor);

  @override
  Holding parse(Json json) => Holding.fromJson(json);

  @override
  bool get isOfOneWorkspace => true;

  @override
  String idOf(Holding item) => item.id;

  @override
  bool matches(Holding item) => item.isArchived == query.isArchived && (query.type ?? item.type) == item.type;
}

final holdingFeedLoaderProvider = AsyncNotifierProvider.autoDispose
    .family<HoldingFeedLoader, Owned<WorkFeed<Holding>>, HoldingQuery>(HoldingFeedLoader.new);

final holdingFeedProvider = Provider.autoDispose.family<AsyncValue<WorkFeed<Holding>>, HoldingQuery>(
  (ref, query) => onlyOf(ref.watch(holdingFeedLoaderProvider(query)), ref.watch(workOwnerProvider)),
);

/// One holding by its id. It stays in memory only.
class HoldingLoader extends WorkRecordLoader<Holding> {
  HoldingLoader(this.id);

  final String id;

  @override
  bool get isOfOneWorkspace => true;

  @override
  void listen() {
    void again() {
      if (!isGone) ref.invalidateSelf();
    }

    ref
      ..listen(holdingChangesProvider, (_, change) {
        if (change?.goneId == id) return leave();
        if (change?.saved case final saved? when saved.id == id) put(change!.owner, saved);
        again();
      })
      // The plan of its payouts was changed or deleted.
      ..listen(scheduledChangesProvider, (_, _) => again())
      ..listen(rateChangesProvider, (_, _) => again());
  }

  @override
  Future<Holding> fetch(bool Function() goOn) => ref.read(holdingsApiProvider).holding(id);
}

final holdingLoaderProvider = AsyncNotifierProvider.autoDispose.family<HoldingLoader, Owned<Loaded<Holding>>, String>(
  HoldingLoader.new,
);

final holdingProvider = Provider.autoDispose.family<AsyncValue<Loaded<Holding>>, String>(
  (ref, id) => onlyOf(ref.watch(holdingLoaderProvider(id)), ref.watch(workOwnerProvider)),
);

/// The estimates of one holding, the latest day first.
class ValuationFeedLoader extends WorkFeedLoader<HoldingValuation> {
  ValuationFeedLoader(this.holdingId);

  final String holdingId;

  @override
  void listen() => ref.listen(holdingChangesProvider, (_, change) {
    // Nothing is asked about one that is gone.
    if (change?.goneId != holdingId) ref.invalidateSelf();
  });

  @override
  Future<Json> page(String? cursor) => ref.read(holdingsApiProvider).valuationsRaw(holdingId, cursor: cursor);

  @override
  HoldingValuation parse(Json json) => HoldingValuation.fromJson(json);

  @override
  bool get isOfOneWorkspace => true;

  @override
  String idOf(HoldingValuation item) => item.id;

  @override
  bool matches(HoldingValuation item) => true;
}

final valuationFeedLoaderProvider = AsyncNotifierProvider.autoDispose
    .family<ValuationFeedLoader, Owned<WorkFeed<HoldingValuation>>, String>(ValuationFeedLoader.new);

final valuationFeedProvider = Provider.autoDispose.family<AsyncValue<WorkFeed<HoldingValuation>>, String>(
  (ref, id) => onlyOf(ref.watch(valuationFeedLoaderProvider(id)), ref.watch(workOwnerProvider)),
);

// ---------------------------------------------------------------------------------------------------------------
// The home page

class NetWorthWidgetLoader extends HomeWidgetLoader {
  @override
  String get cacheName => 'holdings.home';

  @override
  void listen() {
    super.listen();
    followWorth(ref);
  }

  @override
  Future<Json?> fetch() => ref.read(holdingsApiProvider).widgetRaw();
}

final netWorthWidgetLoaderProvider = AsyncNotifierProvider.autoDispose<NetWorthWidgetLoader, Owned<Json?>>(
  NetWorthWidgetLoader.new,
);

/// The data of the home widget `net_worth`, or null when the API has none for it.
final netWorthWidgetProvider = Provider.autoDispose<AsyncValue<NetWorth?>>(
  (ref) => onlyOf(
    ref.watch(netWorthWidgetLoaderProvider),
    ref.watch(workOwnerProvider),
  ).whenData((json) => json == null ? null : NetWorth.fromJson(json)),
);
