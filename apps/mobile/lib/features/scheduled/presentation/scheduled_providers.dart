import 'dart:async';

import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../core/api/api_failure.dart';
import '../../../core/api/idempotency_key.dart';
import '../../../core/api/json.dart';
import '../../../core/session/session_providers.dart';
import '../../../core/storage/display_cache.dart';
import '../../accounts/accounts_feature.dart' show AccountList, accountsLoaderProvider, accountsProvider;
import '../../categories/categories_feature.dart' show CategoryList, categoriesProvider;
import '../../contacts/contacts_feature.dart' show contactsChangesProvider;
import '../../currency/currency_feature.dart' show isoDay;
import '../../transactions/transactions_feature.dart' show Feed, Transaction, transactionChangesProvider;
import '../data/scheduled_api.dart';
import '../domain/scheduled_item.dart';

/// Whether the last answer may stand in for [failure]: only when the API gave none. A refusal is shown as one.
bool _mayShowLast(ApiFailure failure) =>
    failure is NetworkFailure || failure is ServerFailure || failure is RateLimitedFailure;

/// No longer allowed to see it, or the record is gone.
bool _isRefusal(Object? error) => error is ForbiddenFailure || error is NotFoundFailure;

final _userIdProvider = Provider<String>((ref) => ref.watch(currentUserProvider)?.id ?? '');

/// Who everything here belongs to: a user in one workspace.
final scheduledOwnerProvider = Provider<String>(
  (ref) => CapabilitiesLoader.owner(ref.watch(_userIdProvider), ref.watch(currentWorkspaceIdProvider)),
);

/// What [loaded] holds for [owner], as a screen shows it: the last answer while it loads again, never the one of another
/// workspace, and nothing once the API refused it or the record is gone.
AsyncValue<T> _onlyOf<T>(AsyncValue<Owned<T>> loaded, String owner) {
  final last = loaded.value;
  final failed = loaded.hasError && !loaded.isLoading;
  // Also while it loads again after a refusal.
  if (last != null && last.owner == owner && !_isRefusal(loaded.error)) return AsyncData(last.value);
  return failed ? AsyncError(loaded.error!, loaded.stackTrace!) : AsyncLoading<T>();
}

/// For a question about one workspace after a switch to another: it is not asked there. Its screen closes.
Future<T> _never<T>() => Completer<T>().future;

/// Tomorrow on the phone. The workspace can be a day ahead of it, and says itself which days have come.
String _tomorrow(Ref ref) {
  final now = ref.read(clockProvider)().toLocal();
  return isoDay(DateTime(now.year, now.month, now.day + 1));
}

// ---------------------------------------------------------------------------------------------------------------
// Writes

/// What a write did in the workspace of [owner]: [item] or [occurrence] is new or changed, the item [goneId] is deleted.
/// None of them when everything has to be asked for again.
class ScheduledChange {
  const ScheduledChange({required this.owner, this.item, this.occurrence, this.goneId});

  final String owner;
  final ScheduledItem? item;
  final Occurrence? occurrence;
  final String? goneId;
}

/// The writes on what repeats and on its days. The state is the last one, and every list here listens to it. A day that
/// is recorded is a transaction, so the transactions, the balances and the reports load again too.
class ScheduledChanges extends Notifier<ScheduledChange?> {
  Timer? _later;

  @override
  ScheduledChange? build() {
    ref.onDispose(() => _later?.cancel());
    return null;
  }

  Future<ScheduledItem> create(Json body, {required IdempotencyKey once}) =>
      _saveItem((api) => api.create(body, once: once));

  Future<ScheduledItem> update(String id, Json changes) => _saveItem((api) => api.update(id, changes));

  Future<ScheduledItem> pause(String id) => _saveItem((api) => api.pause(id));

  Future<ScheduledItem> resume(String id) => _saveItem((api) => api.resume(id));

  Future<void> delete(String id) => _write((api) async {
    try {
      await api.delete(id);
    } on NotFoundFailure {
      // Somebody else was faster, or the answer to the first try was lost. It is gone, as wanted.
    }
  }, (owner, _) => ScheduledChange(owner: owner, goneId: id));

  /// All that is left of it is paid at once.
  Future<ScheduledItem> settle(String id, Json body, {required IdempotencyKey once}) =>
      _saveItem((api) => api.settle(id, body, once: once));

  /// It was paid, or it arrived. The answer is still open when its transaction waits for approval.
  Future<Occurrence> confirm(String id, Json body, {required IdempotencyKey once}) =>
      _saveDay((api) => api.confirm(id, body, once: once));

  Future<Occurrence> skip(String id) => _saveDay((api) => api.skip(id));

  Future<Occurrence> reopen(String id) => _saveDay((api) => api.reopen(id));

  /// Something else changed what is planned: everything is asked for again.
  void reload() => state = ScheduledChange(owner: ref.read(scheduledOwnerProvider));

  /// Somebody else deleted it: the lists that still name it are old.
  void gone(String id) => state = ScheduledChange(owner: ref.read(scheduledOwnerProvider), goneId: id);

  Future<Occurrence> _saveDay(Future<Occurrence> Function(ScheduledApi api) send) =>
      _write(send, (owner, day) => ScheduledChange(owner: owner, occurrence: day));

  Future<ScheduledItem> _saveItem(Future<ScheduledItem> Function(ScheduledApi api) send) async {
    final owner = ref.read(scheduledOwnerProvider);
    final item = await _write(send, (owner, item) => ScheduledChange(owner: owner, item: item));
    if (ref.mounted) _lookAgain(item, owner);
    return item;
  }

  /// The API records what is due today a moment after it answered.
  void _lookAgain(ScheduledItem item, String owner) {
    _later?.cancel();
    if (!item.isActive || item.nextOn == null || item.nextOn!.compareTo(_tomorrow(ref)) > 0) return;
    _later = Timer(const Duration(seconds: 3), () {
      if (ref.read(scheduledOwnerProvider) == owner) _tell(ScheduledChange(owner: owner));
    });
  }

  void _tell(ScheduledChange change) {
    state = change;
    ref.read(transactionChangesProvider.notifier).reload();
    ref.read(accountsLoaderProvider.notifier).balancesChanged();
  }

  Future<T> _write<T>(
    Future<T> Function(ScheduledApi api) send,
    ScheduledChange Function(String owner, T answer) change,
  ) async {
    final owner = ref.read(scheduledOwnerProvider);
    try {
      final answer = await send(ref.read(scheduledApiProvider));
      if (ref.mounted) _tell(change(owner, answer));
      return answer;
    } on ApiFailure catch (failure) {
      // Refused for what was typed: nothing is different. Otherwise what is on the screen is out of date, or it was done
      // and the answer was lost.
      final nothingNew =
          failure is ValidationFailure || failure is RateLimitedFailure || failure is UnauthenticatedFailure;
      if (ref.mounted && !nothingNew) _tell(ScheduledChange(owner: owner));
      rethrow;
    }
  }
}

final scheduledChangesProvider = NotifierProvider<ScheduledChanges, ScheduledChange?>(ScheduledChanges.new);

// ---------------------------------------------------------------------------------------------------------------
// What the loaders have in common

/// What stands on the rows here of an account and of a category. Another name, or another owner of an account, has to be
/// asked for again; a balance does not.
String _accountsAsShown(AccountList list) =>
    [for (final account in list.all) '${account.id} ${account.name} ${account.isPrivate}'].join('\n');
String _categoriesAsShown(CategoryList list) =>
    [for (final category in list.all) '${category.id} ${category.name} ${category.icon} ${category.color}'].join('\n');

/// For a loader that shows its last answer while the API is out of reach: a refusal is the API's last word until it
/// answers again. What was on the screen before it is not shown any more, also when the next try gets no answer.
mixin _KeepsRefusal<T> on AsyncNotifier<Owned<T>> {
  /// Which load is the latest: an older answer that comes in after it says nothing.
  int _load = 0;
  ({String owner, ApiFailure failure})? _refused;

  /// What is on the screen. After a failure `state` still holds the answer from before it.
  Owned<T>? get _shown => _refused == null ? state.value : null;

  /// Loads again after what other features write: a transaction of a day was changed or cancelled, or an account or a
  /// category has another name. None of them is loaded for this.
  void _followOthers() {
    ref.listen(transactionChangesProvider, (_, _) => _again());
    void whenOther<V>(AsyncValue<V>? before, AsyncValue<V> now, String Function(V value) asShown) {
      final (last, next) = (before?.value, now.value);
      if (last != null && next != null && asShown(last) != asShown(next)) _again();
    }

    ref.listen(accountsProvider, (before, now) => whenOther(before, now, _accountsAsShown), weak: true);
    ref.listen(categoriesProvider, (before, now) => whenOther(before, now, _categoriesAsShown), weak: true);
  }

  /// Loads it again behind what is on the screen.
  void _again() => ref.invalidateSelf();

  void _answered(int load) {
    if (load == _load) _refused = null;
  }

  /// Throws what [failure] comes to for [owner], unless the last answer may stand in for it.
  void _failed(int load, String owner, ApiFailure failure) {
    if (_isRefusal(failure) && load == _load) _refused = (owner: owner, failure: failure);
    if (!_mayShowLast(failure)) throw failure;
    if (_refused case (owner: final refused, failure: final refusal) when refused == owner) throw refusal;
  }
}

// ---------------------------------------------------------------------------------------------------------------
// Lists

/// A list of the API, a page at a time. It follows every write at once and loads again behind it. Its first page can be
/// kept on the phone for display, for one user in one workspace.
abstract class _FeedLoader<T> extends AsyncNotifier<Owned<Feed<T>>> with _KeepsRefusal<Feed<T>> {
  /// How many pages are on the screen: loading again after a change brings as many.
  int _pages = 1;
  String? _shownFor;

  Future<Json> fetch(ScheduledApi api, String? cursor);

  T parse(Json json);

  /// The part of a record that may be kept on the phone.
  Json forPhone(Json json);

  /// The name of what is kept, or null for a list that is not.
  String? get cacheName;

  /// Whether the query is about a record of one workspace. It is never sent in another.
  bool get isOfOneWorkspace;

  String idOf(T item);

  /// The record of this list that a write gave back.
  T? savedBy(ScheduledChange change);

  bool matches(T item);

  /// Whether [item] went with the deleted item [goneId].
  bool isGone(T item, String goneId);

  Feed<T> _page(Json json) => Feed(
    items: asJsonList(json['data']).map(parse).where(matches).toList(),
    nextCursor: asStringOrNull(asJson(json['meta'])['next_cursor']),
  );

  /// [items] with the ones of the next page. One that moved between two requests is not shown twice.
  List<T> _with(List<T> items, List<T> next) {
    final known = items.map(idOf).toSet();
    return [...items, ...next.where((item) => !known.contains(idOf(item)))];
  }

  @override
  Future<Owned<Feed<T>>> build() async {
    final owner = ref.watch(scheduledOwnerProvider);
    final userId = ref.watch(_userIdProvider);
    final workspaceId = ref.watch(currentWorkspaceIdProvider);
    // Not `watch`: the list stays on the screen while it loads again.
    ref.listen(scheduledChangesProvider, (_, change) => _follow(change));
    _followOthers();
    final load = ++_load;
    if (userId.isEmpty || workspaceId == null) return (owner: owner, value: Feed<T>(items: const []));
    if (_shownFor != null && _shownFor != owner && isOfOneWorkspace) return _never();
    if (owner != _shownFor) _pages = 1;
    _shownFor = owner;
    final api = ref.read(scheduledApiProvider);
    final cache = ref.read(displayCacheProvider);
    final session = ref.read(sessionProvider.notifier);
    final name = cacheName == null ? null : '$cacheName.$userId.$workspaceId';
    void keep(Json json) {
      if (name != null && load == _load && session.isUser(userId)) unawaited(cache.write(name, json));
    }

    try {
      final json = await fetch(api, null);
      _answered(load);
      keep({'data': asJsonList(json['data']).map(forPhone).toList()});
      var page = _page(json);
      var items = page.items;
      for (var loaded = 1; loaded < _pages && page.nextCursor != null; loaded++) {
        // Another workspace in the meantime: nothing is asked there for this list.
        if (!ref.mounted || ref.read(scheduledOwnerProvider) != owner) break;
        page = _page(await fetch(api, page.nextCursor));
        items = _with(items, page.items);
      }
      return (owner: owner, value: Feed(items: items, nextCursor: page.nextCursor));
    } on ApiFailure catch (failure) {
      // No longer allowed to see them: nothing of them stays on the phone.
      if (failure is ForbiddenFailure) keep(const {});
      _failed(load, owner, failure);
      // What is on the screen is newer than what the phone kept: something may have been saved since.
      final last = _shown;
      if (last != null && last.owner == owner) {
        return (owner: owner, value: Feed(items: last.value.items, nextCursor: last.value.nextCursor, fromCache: true));
      }
      final cached = name == null ? null : cache.read(name);
      if (cached == null || cached['data'] is! List) rethrow;
      return (owner: owner, value: Feed(items: _page(cached).items, fromCache: true));
    }
  }

  /// Shows a write at once and loads the list again behind it. A new record stands first until then.
  void _follow(ScheduledChange? change) {
    final now = _shown;
    if (change != null && now != null && now.owner == change.owner) {
      final saved = savedBy(change);
      final id = saved == null ? null : idOf(saved);
      final shown = saved != null && matches(saved);
      final known = now.value.items.any((item) => idOf(item) == id);
      final items = [
        if (shown && !known) saved,
        for (final item in now.value.items)
          if (idOf(item) == id) ...[
            if (shown) saved,
          ] else if (change.goneId == null || !isGone(item, change.goneId!))
            item,
      ];
      state = AsyncData((
        owner: now.owner,
        value: Feed(items: items, nextCursor: now.value.nextCursor, fromCache: now.value.fromCache),
      ));
    }
    ref.invalidateSelf();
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

  Future<void> loadMore() async {
    final now = _shown;
    if (now == null || state.isLoading) return;
    final (:owner, value: feed) = now;
    if (feed.nextCursor == null || feed.loadingMore) return;
    Feed<T> next({List<T>? items, String? cursor, bool loadingMore = false, Object? error}) => Feed(
      items: items ?? feed.items,
      nextCursor: cursor,
      loadingMore: loadingMore,
      moreError: error,
      fromCache: feed.fromCache,
    );
    final loading = next(cursor: feed.nextCursor, loadingMore: true);
    state = AsyncData((owner: owner, value: loading));
    Feed<T> after;
    try {
      final page = _page(await fetch(ref.read(scheduledApiProvider), feed.nextCursor));
      after = next(items: _with(feed.items, page.items), cursor: page.nextCursor);
    } on ApiFailure catch (failure) {
      after = next(cursor: feed.nextCursor, error: failure);
    }
    // Loaded again, or another workspace, in the meantime: this page belongs to a list that is gone.
    if (!ref.mounted || state.isLoading || !identical(state.value?.value, loading)) return;
    if (after.moreError == null) _pages++;
    state = AsyncData((owner: owner, value: after));
  }
}

class ScheduledItemsLoader extends _FeedLoader<ScheduledItem> {
  ScheduledItemsLoader(this.direction);

  final FlowDirection direction;

  @override
  Future<Json> fetch(ScheduledApi api, String? cursor) => api.itemsRaw(direction, limit: 30, cursor: cursor);

  @override
  ScheduledItem parse(Json json) => ScheduledItem.fromJson(json);

  @override
  Json forPhone(Json json) => ScheduledItem.forPhone(json);

  @override
  String? get cacheName => 'scheduled.${direction.name}';

  @override
  bool get isOfOneWorkspace => false;

  @override
  String idOf(ScheduledItem item) => item.id;

  @override
  ScheduledItem? savedBy(ScheduledChange change) => change.item;

  @override
  bool matches(ScheduledItem item) => item.direction == direction;

  @override
  bool isGone(ScheduledItem item, String goneId) => item.id == goneId;
}

final scheduledItemsLoaderProvider = AsyncNotifierProvider.autoDispose
    .family<ScheduledItemsLoader, Owned<Feed<ScheduledItem>>, FlowDirection>(ScheduledItemsLoader.new);

/// What repeats one way in the current workspace, what comes next first. [scheduledItemsLoaderProvider] loads more.
final scheduledItemsProvider = Provider.autoDispose.family<AsyncValue<Feed<ScheduledItem>>, FlowDirection>(
  (ref, direction) => _onlyOf(ref.watch(scheduledItemsLoaderProvider(direction)), ref.watch(scheduledOwnerProvider)),
);

/// The instalments on one credit card, for the page of that card.
class CardInstalmentsLoader extends _FeedLoader<ScheduledItem> {
  CardInstalmentsLoader(this.accountId);

  final String accountId;

  @override
  Future<Json> fetch(ScheduledApi api, String? cursor) => api.cardInstalmentsRaw(accountId, cursor: cursor);

  @override
  ScheduledItem parse(Json json) => ScheduledItem.fromJson(json);

  @override
  Json forPhone(Json json) => ScheduledItem.forPhone(json);

  @override
  String? get cacheName => null;

  @override
  bool get isOfOneWorkspace => true;

  @override
  String idOf(ScheduledItem item) => item.id;

  @override
  ScheduledItem? savedBy(ScheduledChange change) => change.item;

  @override
  bool matches(ScheduledItem item) =>
      item.kind == ScheduledKind.cardInstallment &&
      item.account.id == accountId &&
      item.status != ScheduledStatus.completed;

  @override
  bool isGone(ScheduledItem item, String goneId) => item.id == goneId;
}

final cardInstalmentsLoaderProvider = AsyncNotifierProvider.autoDispose
    .family<CardInstalmentsLoader, Owned<Feed<ScheduledItem>>, String>(CardInstalmentsLoader.new);

/// The instalments on the credit card with this account that are not paid off. [cardInstalmentsLoaderProvider] loads more.
final cardInstalmentsProvider = Provider.autoDispose.family<AsyncValue<Feed<ScheduledItem>>, String>(
  (ref, accountId) => _onlyOf(ref.watch(cardInstalmentsLoaderProvider(accountId)), ref.watch(scheduledOwnerProvider)),
);

/// What was bought on one card and can be paid in parts instead: recorded, and the member may cancel it. Not what has a
/// project or a cost center: a payment has none, and the API refuses it.
class CardPurchasesLoader extends _FeedLoader<Transaction> {
  CardPurchasesLoader(this.accountId);

  final String accountId;

  /// The transactions whose answer says that they cannot be turned into payments.
  final _others = <String>{};

  @override
  Future<Json> fetch(ScheduledApi api, String? cursor) => api.purchasesRaw(accountId, cursor: cursor);

  @override
  Transaction parse(Json json) {
    final entry = Transaction.fromJson(json);
    bool has(Json line) => ['project_id', 'cost_center_id', 'department_id'].any((name) => line[name] != null);
    if (json['source'] == 'scheduled' || asJsonList(json['lines']).any(has)) _others.add(entry.id);
    return entry;
  }

  @override
  Json forPhone(Json json) => const {};

  @override
  String? get cacheName => null;

  @override
  bool get isOfOneWorkspace => true;

  @override
  String idOf(Transaction item) => item.id;

  @override
  Transaction? savedBy(ScheduledChange change) => null;

  @override
  bool matches(Transaction item) => item.canVoid && !_others.contains(item.id);

  @override
  bool isGone(Transaction item, String goneId) => false;
}

final cardPurchasesLoaderProvider = AsyncNotifierProvider.autoDispose
    .family<CardPurchasesLoader, Owned<Feed<Transaction>>, String>(CardPurchasesLoader.new);

final cardPurchasesProvider = Provider.autoDispose.family<AsyncValue<Feed<Transaction>>, String>(
  (ref, accountId) => _onlyOf(ref.watch(cardPurchasesLoaderProvider(accountId)), ref.watch(scheduledOwnerProvider)),
);

class OccurrencesLoader extends _FeedLoader<Occurrence> {
  OccurrencesLoader(this.query);

  final OccurrenceQuery query;

  @override
  Future<Json> fetch(ScheduledApi api, String? cursor) => api.occurrencesRaw(
    query,
    limit: switch (query.part) {
      OccurrencePart.waiting => 20,
      // The next ones are what somebody opens an item for. All of them would push the rest away.
      OccurrencePart.coming when cursor == null => 3,
      _ => 10,
    },
    until: query.part == OccurrencePart.waiting ? _tomorrow(ref) : null,
    cursor: cursor,
  );

  @override
  Occurrence parse(Json json) => Occurrence.fromJson(json);

  @override
  Json forPhone(Json json) => Occurrence.forPhone(json);

  @override
  String? get cacheName => query.part == OccurrencePart.waiting ? 'scheduled.waiting' : null;

  @override
  bool get isOfOneWorkspace => query.itemId != null;

  @override
  String idOf(Occurrence item) => item.id;

  @override
  Occurrence? savedBy(ScheduledChange change) => change.occurrence;

  @override
  bool matches(Occurrence item) => switch (query.part) {
    OccurrencePart.waiting => item.isWaiting,
    OccurrencePart.coming => item.item.id == query.itemId && item.isOpen,
    OccurrencePart.past => item.item.id == query.itemId && !item.isOpen,
  };

  @override
  bool isGone(Occurrence item, String goneId) => item.item.id == goneId;
}

final occurrencesLoaderProvider = AsyncNotifierProvider.autoDispose
    .family<OccurrencesLoader, Owned<Feed<Occurrence>>, OccurrenceQuery>(OccurrencesLoader.new);

/// The days of a query. [occurrencesLoaderProvider] loads more.
final occurrencesProvider = Provider.autoDispose.family<AsyncValue<Feed<Occurrence>>, OccurrenceQuery>(
  (ref, query) => _onlyOf(ref.watch(occurrencesLoaderProvider(query)), ref.watch(scheduledOwnerProvider)),
);

// ---------------------------------------------------------------------------------------------------------------
// One item

/// A record with whether it is an earlier answer, shown because the API could not be reached.
typedef Loaded<T> = ({T value, bool stale});

/// One item by its id. It stays in memory only.
class ScheduledItemLoader extends AsyncNotifier<Owned<Loaded<ScheduledItem>>>
    with _KeepsRefusal<Loaded<ScheduledItem>> {
  ScheduledItemLoader(this.id);

  final String id;

  /// The workspace the item is in.
  String? _owner;

  /// It is deleted, and its screen closes: there is nothing to ask for any more.
  bool _isGone = false;

  @override
  void _again() {
    if (!_isGone) ref.invalidateSelf();
  }

  @override
  Future<Owned<Loaded<ScheduledItem>>> build() async {
    final owner = ref.watch(scheduledOwnerProvider);
    if (owner != (_owner ??= owner)) return _never();
    ref.listen(scheduledChangesProvider, (_, change) => _follow(change));
    // It names its contact.
    ref.listen(contactsChangesProvider, (_, _) => ref.invalidateSelf());
    _followOthers();
    final load = ++_load;
    try {
      final value = await ref.read(scheduledApiProvider).item(id);
      _answered(load);
      return (owner: owner, value: (value: value, stale: false));
    } on ApiFailure catch (failure) {
      _failed(load, owner, failure);
      final last = _shown;
      if (last == null || last.owner != owner) rethrow;
      return (owner: owner, value: (value: last.value.value, stale: true));
    }
  }

  void _follow(ScheduledChange? change) {
    if (change?.goneId == id) {
      _isGone = true;
      return;
    }
    final now = _shown;
    final saved = change?.item;
    if (saved != null && saved.id == id && now != null && now.owner == change!.owner) {
      state = AsyncData((owner: now.owner, value: (value: saved, stale: now.value.stale)));
    }
    ref.invalidateSelf();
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
}

final scheduledItemLoaderProvider = AsyncNotifierProvider.autoDispose
    .family<ScheduledItemLoader, Owned<Loaded<ScheduledItem>>, String>(ScheduledItemLoader.new);

final scheduledItemProvider = Provider.autoDispose.family<AsyncValue<Loaded<ScheduledItem>>, String>(
  (ref, id) => _onlyOf(ref.watch(scheduledItemLoaderProvider(id)), ref.watch(scheduledOwnerProvider)),
);

/// The item [id] as it is after a write that was refused or got no answer: every write asks for it again. Null when the
/// API could not be asked, or does not have it any more.
Future<ScheduledItem?> itemNow(WidgetRef ref, String id) async {
  try {
    final (:value, :stale) = (await ref.read(scheduledItemLoaderProvider(id).future)).value;
    return stale ? null : value;
  } on ApiFailure {
    return null;
  }
}

// ---------------------------------------------------------------------------------------------------------------
// The home page

/// The first days of the next month, late ones first, and how many there are in all.
typedef Upcoming = ({List<Occurrence> days, int count, bool stale});

/// The home widget `upcoming`. The last answer is kept on the phone for display, for one user in one workspace.
class UpcomingLoader extends AsyncNotifier<Owned<Upcoming>> with _KeepsRefusal<Upcoming> {
  static Upcoming _of(Json json, {bool stale = false}) {
    final days = asJsonList(json['occurrences']).map(Occurrence.fromJson).toList();
    return (days: days, count: asInt(json['count'], days.length), stale: stale);
  }

  @override
  Future<Owned<Upcoming>> build() async {
    final owner = ref.watch(scheduledOwnerProvider);
    final userId = ref.watch(_userIdProvider);
    final workspaceId = ref.watch(currentWorkspaceIdProvider);
    ref.listen(scheduledChangesProvider, (_, change) => _follow(change));
    _followOthers();
    // Pulling the home page down loads the capabilities again: the widget follows.
    ref.listen(capabilitiesProvider, (before, now) {
      if (before?.value != null && now.value != null && !identical(before!.value, now.value)) ref.invalidateSelf();
    });
    final load = ++_load;
    if (userId.isEmpty || workspaceId == null) return (owner: owner, value: _of(const {}));
    final cache = ref.read(displayCacheProvider);
    final session = ref.read(sessionProvider.notifier);
    final name = 'scheduled.upcoming.$userId.$workspaceId';
    void keep(Json json) {
      if (load == _load && session.isUser(userId)) unawaited(cache.write(name, json));
    }

    try {
      final data = await ref.read(scheduledApiProvider).upcomingRaw();
      _answered(load);
      keep({'occurrences': asJsonList(data['occurrences']).map(Occurrence.forPhone).toList(), 'count': data['count']});
      return (owner: owner, value: _of(data));
    } on ApiFailure catch (failure) {
      if (failure is ForbiddenFailure) keep(const {});
      _failed(load, owner, failure);
      final last = _shown;
      if (last != null && last.owner == owner) {
        return (owner: owner, value: (days: last.value.days, count: last.value.count, stale: true));
      }
      final cached = cache.read(name);
      if (cached == null || cached['occurrences'] is! List) rethrow;
      return (owner: owner, value: _of(cached, stale: true));
    }
  }

  void _follow(ScheduledChange? change) {
    final now = _shown;
    if (change != null && now != null && now.owner == change.owner) {
      final (:days, :count, :stale) = now.value;
      final left = [
        for (final day in days)
          if (day.id == change.occurrence?.id) ...[
            if (change.occurrence!.isOpen) change.occurrence!,
          ] else if (day.item.id != change.goneId)
            day,
      ];
      state = AsyncData((
        owner: now.owner,
        value: (days: left, count: count - (days.length - left.length), stale: stale),
      ));
    }
    ref.invalidateSelf();
  }
}

final upcomingLoaderProvider = AsyncNotifierProvider.autoDispose<UpcomingLoader, Owned<Upcoming>>(UpcomingLoader.new);

final upcomingProvider = Provider.autoDispose<AsyncValue<Upcoming>>(
  (ref) => _onlyOf(ref.watch(upcomingLoaderProvider), ref.watch(scheduledOwnerProvider)),
);
