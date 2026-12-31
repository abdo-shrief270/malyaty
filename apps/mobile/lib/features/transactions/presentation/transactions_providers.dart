import 'dart:async';
import 'dart:convert';

import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../core/api/api_failure.dart';
import '../../../core/api/idempotency_key.dart';
import '../../../core/api/json.dart';
import '../../../core/session/session_providers.dart';
import '../../../core/storage/display_cache.dart';
import '../../accounts/accounts_feature.dart' show Account, accountsLoaderProvider, accountsProvider;
import '../../categories/categories_feature.dart' show TagSummary, categoriesProvider, tagChangesProvider;
import '../../contacts/contacts_feature.dart' show ContactSummary, contactsChangesProvider;
import '../data/transactions_api.dart';
import '../domain/entry_draft.dart';
import '../domain/template.dart';
import '../domain/transaction.dart';

/// Whether the last answer may stand in for [failure]: only when the API gave none. A refusal is shown as one.
bool _mayShowLast(ApiFailure failure) =>
    failure is NetworkFailure || failure is ServerFailure || failure is RateLimitedFailure;

/// No longer allowed to see it, or the record is gone.
bool _isRefusal(Object? error) => error is ForbiddenFailure || error is NotFoundFailure;

final _userIdProvider = Provider<String>((ref) => ref.watch(currentUserProvider)?.id ?? '');

/// Who everything here belongs to: a user in one workspace.
final transactionsOwnerProvider = Provider<String>(
  (ref) => CapabilitiesLoader.owner(ref.watch(_userIdProvider), ref.watch(currentWorkspaceIdProvider)),
);

/// The base currency of the workspace: the one that needs no rate, and that totals are in.
final baseCurrencyProvider = Provider<String>(
  (ref) =>
      ref.watch(capabilitiesProvider).value?.baseCurrency ?? ref.watch(currentWorkspaceProvider)?.baseCurrency ?? 'EGP',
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

// ---------------------------------------------------------------------------------------------------------------
// Writes

/// The keys of one thing somebody records, one for each content it was sent with. The shell's key ends with every answer
/// that could be read as JSON, and with every change of the content. Here each content keeps its own until it is
/// recorded: whoever loses an answer, changes something, is refused and changes it back sends the first request again,
/// and that is not recorded twice. The keys end with the form or the sheet they belong to.
class OnceKey extends IdempotencyKey {
  final _keys = <String, String>{};

  /// When the API first said of a key that its request is still running.
  final _running = <String, DateTime>{};
  String? _last;

  /// The API lets a request run for a minute. One that crashed holds its key for longer.
  static const _longestRequest = Duration(minutes: 2);

  @override
  String forBody(Object? body) => _last = _keys.putIfAbsent(jsonEncode(body), () => IdempotencyKey().forBody(body));

  @override
  void renew() {}

  /// Whether sending the same again, after [failure] at the moment [now], brings nothing but the same failure: the API
  /// keeps its answer to a key for a day, also one that says it failed. After `502` and `504` it may still be working on
  /// the request, and its key says so.
  bool isStuck(ApiFailure failure, DateTime now) => switch (failure) {
    ApiFailure(code: 'idempotency_in_progress') =>
      now.difference(_running.putIfAbsent(_last ?? '', () => now)) > _longestRequest,
    ApiFailure(code: 'idempotency_key_reused') => true,
    ServerFailure(:final status) => !const {502, 503, 504}.contains(status),
    _ => false,
  };

  /// What is sent next is something new, also when it says the same.
  void forget() => _keys.clear();

  /// After the [failure] of something that is not done twice anyway, because the status of the record or the nature of
  /// the change prevents it: a new key where only that brings another answer.
  void forgetIfStuck(ApiFailure failure, DateTime now) {
    if (isStuck(failure, now) || failure.status == 503) forget();
  }
}

/// What a write did in the workspace of [owner]: [saved] is new or changed, [goneId] is deleted. Neither when nobody
/// knows what became of it, or when it was many at once, and everything has to be asked for again.
class RecordChange<T> {
  const RecordChange({required this.owner, this.saved, this.goneId});

  final String owner;
  final T? saved;
  final String? goneId;
}

/// The writes on one kind of record. The state is the last one, and whatever shows such records listens to it.
abstract class RecordChanges<T> extends Notifier<RecordChange<T>?> {
  @override
  RecordChange<T>? build() => null;

  /// After a write that was done, and after one that may have been.
  void _wrote() {}

  /// Something else changed them: everything is asked for again.
  void reload() => state = RecordChange(owner: ref.read(transactionsOwnerProvider));

  /// Somebody else deleted it: the lists that still name it are old.
  void gone(String id) => state = RecordChange(owner: ref.read(transactionsOwnerProvider), goneId: id);

  Future<R> _write<R>(
    Future<R> Function(TransactionsApi api) send, {
    RecordChange<T> Function(String owner, R answer)? change,
  }) async {
    final owner = ref.read(transactionsOwnerProvider);
    try {
      final answer = await send(ref.read(transactionsApiProvider));
      if (ref.mounted) {
        state = change == null ? RecordChange(owner: owner) : change(owner, answer);
        _wrote();
      }
      return answer;
    } on ApiFailure catch (failure) {
      // Refused for what was typed: nothing is different. Otherwise what is on the screen is out of date, or it was done
      // and the answer was lost.
      final nothingNew =
          failure is ValidationFailure || failure is RateLimitedFailure || failure is UnauthenticatedFailure;
      if (ref.mounted && !nothingNew) {
        state = RecordChange(owner: owner);
        _wrote();
      }
      rethrow;
    }
  }

  Future<void> _delete(String id, Future<void> Function(TransactionsApi api) send) => _write((api) async {
    try {
      await send(api);
    } on NotFoundFailure {
      // Somebody else was faster, or the answer to the first try was lost. It is gone, as wanted.
    }
  }, change: (owner, _) => RecordChange(owner: owner, goneId: id));
}

/// The writes on transactions. Each one may move a balance: the accounts load again.
class TransactionChanges extends RecordChanges<Transaction> {
  @override
  void _wrote() => ref.read(accountsLoaderProvider.notifier).balancesChanged();

  static RecordChange<Transaction> _saved(String owner, Transaction saved) => RecordChange(owner: owner, saved: saved);

  Future<Transaction> create(Json body, {required bool isTransfer, required IdempotencyKey once}) => _write(
    (api) => api.create(body, isTransfer: isTransfer, once: once),
    change: _saved,
  );

  Future<Transaction> save(String id, Json changes) => _write((api) => api.update(id, changes), change: _saved);

  /// Records one that waits. The answer may still be waiting: somebody has to approve it first.
  Future<Transaction> post(String id, {required IdempotencyKey once}) =>
      _write((api) => api.move(id, 'post', once: once), change: _saved);

  Future<Transaction> submit(String id, {required IdempotencyKey once}) =>
      _write((api) => api.move(id, 'submit', once: once), change: _saved);

  Future<Transaction> cancel(String id, String reason, {required IdempotencyKey once}) => _write(
    (api) => api.move(id, 'void', body: {'reason': reason}, once: once),
    change: _saved,
  );

  Future<void> delete(String id) => _delete(id, (api) => api.delete(id));

  /// All of them or none: an `UnprocessableFailure` with the code `bulk_refused` says why for each.
  Future<void> changeMany(Json body, {required IdempotencyKey once}) =>
      _write((api) => api.changeMany(body, once: once));

  Future<Transaction> use(Template template, Json body, {required IdempotencyKey once}) =>
      _write((api) => api.useTemplate(template.id, body, once: once), change: _saved);
}

final transactionChangesProvider = NotifierProvider<TransactionChanges, RecordChange<Transaction>?>(
  TransactionChanges.new,
);

class TemplateChanges extends RecordChanges<Template> {
  static RecordChange<Template> _saved(String owner, Template saved) => RecordChange(owner: owner, saved: saved);

  Future<Template> create(Json body) => _write((api) => api.createTemplate(body), change: _saved);

  Future<Template> save(String id, Json changes) => _write((api) => api.updateTemplate(id, changes), change: _saved);

  Future<void> delete(String id) => _delete(id, (api) => api.deleteTemplate(id));
}

final templateChangesProvider = NotifierProvider<TemplateChanges, RecordChange<Template>?>(TemplateChanges.new);

// ---------------------------------------------------------------------------------------------------------------
// Lists

/// What a list has loaded so far.
class Feed<T> {
  const Feed({
    required this.items,
    this.totals,
    this.nextCursor,
    this.loadingMore = false,
    this.moreError,
    this.fromCache = false,
  });

  final List<T> items;

  /// Over every page. Null while nobody knows them.
  final EntryTotals? totals;

  /// Null on the last page.
  final String? nextCursor;
  final bool loadingMore;

  /// Why the next page did not come. What is there stays on the screen.
  final Object? moreError;

  /// The last answer the phone saw, shown because the API could not be reached.
  final bool fromCache;
}

/// For a loader that shows its last answer while the API is out of reach: a refusal is the API's last word until it
/// answers again. What was on the screen before it is not shown any more, also when the next try gets no answer.
mixin _KeepsRefusal<T> on AsyncNotifier<Owned<T>> {
  /// Which load is the latest: an older answer that comes in after it says nothing.
  int _load = 0;
  ({String owner, ApiFailure failure})? _refused;

  /// What is on the screen. After a failure `state` still holds the answer from before it.
  Owned<T>? get _shown => _refused == null ? state.value : null;

  void _answered(int load) {
    if (load == _load) _refused = null;
  }

  /// Throws what [failure] comes to for [owner], unless the last answer may stand in for it.
  void _failed(int load, String owner, ApiFailure failure) {
    if (_isRefusal(failure) && load == _load) _refused = (owner: owner, failure: failure);
    if (!_mayShowLast(failure)) throw failure;
    if (_refused case (owner: final refused, failure: final refusal) when refused == owner) throw refusal;
  }

  /// Loads again when what a transaction shows of other features got another name or look. The lists of accounts and
  /// categories are not loaded for it: only when something else has them.
  void _followNames() {
    ref.listen(contactsChangesProvider, (_, _) => ref.invalidateSelf());
    ref.listen(tagChangesProvider, (_, _) => ref.invalidateSelf());
    void compare(String? before, String? now) {
      if (before != null && now != null && before != now) ref.invalidateSelf();
    }

    ref.listen<String?>(
      accountsProvider.select(
        (loaded) => loaded.value?.all.map((account) => '${account.id} ${account.name} ${account.isPrivate}').join('\n'),
      ),
      compare,
      weak: true,
    );
    ref.listen<String?>(
      categoriesProvider.select(
        (loaded) => loaded.value?.all
            .map((category) => '${category.id} ${category.name} ${category.icon} ${category.color}')
            .join('\n'),
      ),
      compare,
      weak: true,
    );
  }
}

/// A list of the API, a page at a time. It follows every write at once and loads again behind it. The list a screen
/// opens with is kept on the phone for display, for one user in one workspace.
abstract class FeedLoader<T> extends AsyncNotifier<Owned<Feed<T>>> with _KeepsRefusal<Feed<T>> {
  /// How many pages are on the screen: loading again after a change brings as many.
  int _pages = 1;
  String? _shownFor;

  /// [goOn] turns false when the list belongs to nobody any more.
  Future<Json> fetch(TransactionsApi api, String? cursor, bool Function() goOn);

  T parse(Json json);

  /// The part of a record that may be kept on the phone.
  Json forPhone(Json json);

  /// The name of what is kept, or null for a list that is not.
  String? get cacheName;

  /// Whether the query holds something of one workspace. It is never sent in another.
  bool get isOfOneWorkspace;

  String idOf(T item);

  bool matches(T item);

  /// [items] with a new or changed [item] where the API will put it.
  List<T> placed(List<T> items, T item);

  /// Loads again after the writes this list is about, with [_follow].
  void listen();

  Feed<T> _page(Json json) {
    final meta = asJson(json['meta']);
    return Feed(
      items: asJsonList(json['data']).map(parse).toList(),
      totals: meta['totals'] is Json ? EntryTotals.fromJson(asJson(meta['totals'])) : null,
      nextCursor: asStringOrNull(meta['next_cursor']),
    );
  }

  /// [items] with the ones of the next page. One that moved between two requests is not shown twice.
  List<T> _with(List<T> items, List<T> next) {
    final known = items.map(idOf).toSet();
    return [...items, ...next.where((item) => !known.contains(idOf(item)))];
  }

  @override
  Future<Owned<Feed<T>>> build() async {
    final owner = ref.watch(transactionsOwnerProvider);
    final userId = ref.watch(_userIdProvider);
    final workspaceId = ref.watch(currentWorkspaceIdProvider);
    // Not `watch`: the list stays on the screen while it loads again.
    listen();
    final load = ++_load;
    if (userId.isEmpty || workspaceId == null) return (owner: owner, value: Feed<T>(items: const []));
    if (_shownFor != null && _shownFor != owner && isOfOneWorkspace) return _never();
    if (owner != _shownFor) _pages = 1;
    _shownFor = owner;
    final api = ref.read(transactionsApiProvider);
    final cache = ref.read(displayCacheProvider);
    final session = ref.read(sessionProvider.notifier);
    final name = cacheName == null ? null : '$cacheName.$userId.$workspaceId';
    void keep(Json json) {
      if (name != null && session.isUser(userId)) unawaited(cache.write(name, json));
    }

    // Another workspace in the meantime: nothing is asked there for this list.
    bool goOn() => ref.mounted && ref.read(transactionsOwnerProvider) == owner;
    try {
      final json = await fetch(api, null, goOn);
      _answered(load);
      if (load == _load) {
        keep({
          'data': asJsonList(json['data']).map(forPhone).toList(),
          'meta': {'next_cursor': null, 'totals': asJson(json['meta'])['totals']},
        });
      }
      var page = _page(json);
      final totals = page.totals;
      var items = page.items;
      for (var loaded = 1; loaded < _pages && page.nextCursor != null && goOn(); loaded++) {
        page = _page(await fetch(api, page.nextCursor, goOn));
        items = _with(items, page.items);
      }
      return (owner: owner, value: Feed(items: items, totals: totals, nextCursor: page.nextCursor));
    } on ApiFailure catch (failure) {
      // No longer allowed to see them: nothing of them stays on the phone.
      if (failure is ForbiddenFailure) keep(const {});
      _failed(load, owner, failure);
      // What is on the screen is newer than what the phone kept: something may have been saved since.
      final last = _shown;
      if (last != null && last.owner == owner) {
        final Feed(:items, :totals, :nextCursor) = last.value;
        return (owner: owner, value: Feed(items: items, totals: totals, nextCursor: nextCursor, fromCache: true));
      }
      final cached = name == null ? null : cache.read(name);
      if (cached == null || cached['data'] is! List) rethrow;
      final page = _page(cached);
      return (owner: owner, value: Feed(items: page.items, totals: page.totals, fromCache: true));
    }
  }

  /// Shows a write at once and loads the list again behind it. The totals are left out until then: only the API adds.
  void _follow(RecordChange<T>? change) {
    final now = _shown;
    if (change != null && now != null && now.owner == change.owner) {
      final saved = change.saved;
      final gone = {?change.goneId, if (saved != null) idOf(saved)};
      final rest = [...now.value.items.where((item) => !gone.contains(idOf(item)))];
      state = AsyncData((
        owner: now.owner,
        value: Feed(
          items: saved != null && matches(saved) ? placed(rest, saved) : rest,
          nextCursor: now.value.nextCursor,
          fromCache: now.value.fromCache,
        ),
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
      totals: feed.totals,
      nextCursor: cursor,
      loadingMore: loadingMore,
      moreError: error,
      fromCache: feed.fromCache,
    );
    final loading = next(cursor: feed.nextCursor, loadingMore: true);
    state = AsyncData((owner: owner, value: loading));
    Feed<T> after;
    try {
      final page = _page(await fetch(ref.read(transactionsApiProvider), feed.nextCursor, () => true));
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

class TransactionFeedLoader extends FeedLoader<Transaction> {
  TransactionFeedLoader(this.query);

  final TransactionQuery query;

  @override
  void listen() {
    ref.listen(transactionChangesProvider, (_, change) => _follow(change));
    _followNames();
  }

  @override
  Future<Json> fetch(TransactionsApi api, String? cursor, bool Function() goOn) =>
      api.entriesRaw(query, cursor: cursor);

  @override
  Transaction parse(Json json) => Transaction.fromJson(json);

  @override
  Json forPhone(Json json) => Transaction.forPhone(json);

  /// What somebody searched for is not kept.
  @override
  String? get cacheName => query.isPlain ? 'transactions' : null;

  @override
  bool get isOfOneWorkspace => query.isOfOneWorkspace;

  @override
  String idOf(Transaction item) => item.id;

  @override
  bool matches(Transaction item) => query.matches(item);

  /// Newest day first, and the newest of a day first.
  @override
  List<Transaction> placed(List<Transaction> items, Transaction item) {
    final at = items.indexWhere((other) => other.day.compareTo(item.day) <= 0);
    return [...items]..insert(at < 0 ? items.length : at, item);
  }
}

final transactionFeedLoaderProvider = AsyncNotifierProvider.autoDispose
    .family<TransactionFeedLoader, Owned<Feed<Transaction>>, TransactionQuery>(TransactionFeedLoader.new);

/// The transactions of the current workspace that a query asks for. Another workspace's are never shown.
/// [transactionFeedLoaderProvider] loads the next page.
final transactionFeedProvider = Provider.autoDispose.family<AsyncValue<Feed<Transaction>>, TransactionQuery>(
  (ref, query) => _onlyOf(ref.watch(transactionFeedLoaderProvider(query)), ref.watch(transactionsOwnerProvider)),
);

class TemplateFeedLoader extends FeedLoader<Template> {
  @override
  void listen() {
    ref.listen(templateChangesProvider, (_, change) => _follow(change));
    // An account that became private is taken out of the shared ones.
    _followNames();
  }

  @override
  Future<Json> fetch(TransactionsApi api, String? cursor, bool Function() goOn) => api.templatesRaw(goOn: goOn);

  @override
  Template parse(Json json) => Template.fromJson(json);

  @override
  Json forPhone(Json json) => Template.forPhone(json);

  @override
  String get cacheName => 'transaction_templates';

  @override
  bool get isOfOneWorkspace => false;

  @override
  String idOf(Template item) => item.id;

  @override
  bool matches(Template item) => true;

  @override
  List<Template> placed(List<Template> items, Template item) => [...items, item];
}

final templateFeedLoaderProvider = AsyncNotifierProvider.autoDispose<TemplateFeedLoader, Owned<Feed<Template>>>(
  TemplateFeedLoader.new,
);

/// The user's own templates and the shared ones, favourites first and else in the order of the API.
final templatesProvider = Provider.autoDispose<AsyncValue<Feed<Template>>>((ref) {
  final loaded = _onlyOf(ref.watch(templateFeedLoaderProvider), ref.watch(transactionsOwnerProvider));
  return loaded.whenData(
    (feed) => Feed(
      items: [
        ...feed.items.where((template) => template.isFavorite),
        ...feed.items.where((template) => !template.isFavorite),
      ],
      fromCache: feed.fromCache,
    ),
  );
});

// ---------------------------------------------------------------------------------------------------------------
// One transaction

/// A record with whether it is an earlier answer, shown because the API could not be reached.
typedef Loaded<T> = ({T value, bool stale});

/// One transaction by its id. It stays in memory only: what the list leaves out is never kept.
class TransactionLoader extends AsyncNotifier<Owned<Loaded<Transaction>>> with _KeepsRefusal<Loaded<Transaction>> {
  TransactionLoader(this.id);

  final String id;

  /// The workspace the record is in.
  String? _owner;

  @override
  Future<Owned<Loaded<Transaction>>> build() async {
    final owner = ref.watch(transactionsOwnerProvider);
    if (owner != (_owner ??= owner)) return _never();
    ref.listen(transactionChangesProvider, (_, change) => _follow(change));
    _followNames();
    final load = ++_load;
    try {
      final value = await ref.read(transactionsApiProvider).entry(id);
      _answered(load);
      return (owner: owner, value: (value: value, stale: false));
    } on ApiFailure catch (failure) {
      _failed(load, owner, failure);
      final last = _shown;
      if (last == null || last.owner != owner) rethrow;
      return (owner: owner, value: (value: last.value.value, stale: true));
    }
  }

  void _follow(RecordChange<Transaction>? change) {
    // Its screen closes by itself.
    if (change?.goneId == id) return;
    final now = _shown;
    final saved = change?.saved;
    if (saved != null && saved.id == id && now != null && now.owner == change!.owner) {
      state = AsyncData((owner: now.owner, value: (value: saved, stale: now.value.stale)));
    }
    ref.invalidateSelf();
  }

  /// Loads it again. True when the new answer came from the API.
  Future<bool> reload() async {
    ref.invalidateSelf();
    try {
      return !(await future).value.stale;
    } on ApiFailure {
      return false;
    }
  }
}

final transactionLoaderProvider = AsyncNotifierProvider.autoDispose
    .family<TransactionLoader, Owned<Loaded<Transaction>>, String>(TransactionLoader.new);

final transactionProvider = Provider.autoDispose.family<AsyncValue<Loaded<Transaction>>, String>(
  (ref, id) => _onlyOf(ref.watch(transactionLoaderProvider(id)), ref.watch(transactionsOwnerProvider)),
);

// ---------------------------------------------------------------------------------------------------------------
// What a form starts with

/// The account a new transaction starts with: the last one that was used on this phone by this user in this workspace,
/// or the first one that counts in what can be spent. The id is kept with what the phone shows, so signing out forgets it.
class LastAccount {
  const LastAccount(this._ref);

  final Ref _ref;

  String get _name =>
      'transactions.last_account.${_ref.read(_userIdProvider)}.${_ref.read(currentWorkspaceIdProvider) ?? ''}';

  Account? choose(List<Account> inUse) {
    final last = asString(_ref.read(displayCacheProvider).read(_name)?['id']);
    return inUse.where((account) => account.id == last).firstOrNull ??
        inUse.where((account) => account.inSafeToSpend).firstOrNull ??
        inUse.firstOrNull;
  }

  void remember(String id) => unawaited(_ref.read(displayCacheProvider).write(_name, {'id': id}));
}

final lastAccountProvider = Provider<LastAccount>((ref) {
  ref.watch(transactionsOwnerProvider);
  return LastAccount(ref);
});

/// Turns a template into what the form holds, with the names of its accounts, its contact and its tags. The accounts are
/// needed: without them it fails. The name of a contact or a tag that cannot be loaded stays empty, and the form keeps
/// what it stands for.
final templateDraftProvider = Provider<Future<EntryDraft> Function(Template template)>(
  (ref) => (template) async {
    final owner = ref.read(transactionsOwnerProvider);
    bool goOn() => ref.mounted && ref.read(transactionsOwnerProvider) == owner;
    Future<R?> ask<R>(Future<R> Function() load) async {
      try {
        return goOn() ? await load() : null;
      } on ApiFailure {
        return null;
      }
    }

    final accounts = await ref.read(accountsLoaderProvider.future);
    final draft = EntryDraft.ofTemplate(template, (id) {
      final account = accounts.owner == owner ? accounts.value.find(id) : null;
      return account == null ? null : DraftAccount.of(account);
    });
    final api = ref.read(transactionsApiProvider);
    if (draft.contact case final contact?) {
      final name = await ask(() => api.contactName(contact.id));
      draft.contact = ContactSummary(id: contact.id, name: name ?? '');
    }
    if (draft.tags.isNotEmpty) {
      final names = await ask(() => api.tagNames({for (final tag in draft.tags) tag.id}, goOn: goOn));
      draft.tags = [for (final tag in draft.tags) TagSummary(id: tag.id, name: names?[tag.id] ?? '')];
    }
    return draft;
  },
);
