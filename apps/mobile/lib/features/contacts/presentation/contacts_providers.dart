import 'dart:async';

import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../core/api/api_failure.dart';
import '../../../core/api/idempotency_key.dart';
import '../../../core/api/json.dart';
import '../../../core/session/session_providers.dart';
import '../../../core/storage/display_cache.dart';
import '../../accounts/accounts_feature.dart' show accountsLoaderProvider;
import '../../transactions/transactions_feature.dart' show transactionChangesProvider;
import '../data/contacts_api.dart';
import '../domain/contact.dart';
import '../domain/due.dart';

/// Whether the last answer may stand in for [failure]: only when the API gave none. A refusal is shown as one.
bool _mayShowLast(ApiFailure failure) =>
    failure is NetworkFailure || failure is ServerFailure || failure is RateLimitedFailure;

/// No longer allowed to see it, or the record is gone.
bool _isRefusal(Object? error) => error is ForbiddenFailure || error is NotFoundFailure;

final _userIdProvider = Provider<String>((ref) => ref.watch(currentUserProvider)?.id ?? '');

/// Who everything here belongs to: a user in one workspace.
final contactsOwnerProvider = Provider<String>(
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

// ---------------------------------------------------------------------------------------------------------------
// Writes

/// What a write did in the workspace of [owner]: [contact] or [due] is new or changed, [goneId] is deleted. None of them
/// when nobody knows what became of it and everything has to be asked for again.
class ContactsChange {
  const ContactsChange({required this.owner, this.contact, this.due, this.goneId});

  final String owner;
  final Contact? contact;
  final Due? due;
  final String? goneId;
}

/// The writes on contacts and dues. The state is the last one. Whatever shows a contact, a due or a balance listens to it
/// to load again: a due changes the balance of its contact, and a contact's new name stands on its dues.
class ContactsChanges extends Notifier<ContactsChange?> {
  @override
  ContactsChange? build() => null;

  Future<Contact> createContact(Json body) =>
      _write((api) => api.createContact(body), (owner, contact) => ContactsChange(owner: owner, contact: contact));

  Future<Contact> saveContact(String id, Json changes) => _write(
    (api) => api.updateContact(id, changes),
    (owner, contact) => ContactsChange(owner: owner, contact: contact),
  );

  Future<void> deleteContact(String id) => _delete(id, (api) => api.deleteContact(id));

  Future<Due> createDue(Json body, {required IdempotencyKey once}) =>
      _write((api) => api.createDue(body, once: once), (owner, due) => ContactsChange(owner: owner, due: due));

  Future<Due> saveDue(String id, Json changes) =>
      _write((api) => api.updateDue(id, changes), (owner, due) => ContactsChange(owner: owner, due: due));

  Future<void> deleteDue(String id) => _delete(id, (api) => api.deleteDue(id));

  /// Pays a due, all of it or a part, with a new transaction or one that is there.
  Future<({Due due, DuePayment? payment})> settle(String dueId, Json body, {required IdempotencyKey once}) => _write(
    (api) => api.settle(dueId, body, once: once),
    (owner, answer) => ContactsChange(owner: owner, due: answer.due),
    withTransactions: true,
  );

  /// Takes a payment off a due. The transaction stays, and is not fixed by the due any more.
  Future<void> removePayment(String dueId, String paymentId) => _write(
    (api) async {
      try {
        await api.removePayment(dueId, paymentId);
      } on NotFoundFailure {
        // Somebody else was faster, or the answer to the first try was lost. It is off, as wanted.
      }
    },
    (owner, _) => ContactsChange(owner: owner),
    withTransactions: true,
  );

  /// Something else changed what is owed, such as a payment another feature recorded: everything is asked for again.
  void reload() => state = ContactsChange(owner: ref.read(contactsOwnerProvider));

  /// Somebody else deleted it: the lists that still name it are old.
  void gone(String id) => state = ContactsChange(owner: ref.read(contactsOwnerProvider), goneId: id);

  Future<void> _delete(String id, Future<void> Function(ContactsApi api) send) => _write((api) async {
    try {
      await send(api);
    } on NotFoundFailure {
      // Somebody else was faster, or the answer to the first try was lost. It is gone, as wanted.
    }
  }, (owner, _) => ContactsChange(owner: owner, goneId: id));

  Future<T> _write<T>(
    Future<T> Function(ContactsApi api) send,
    ContactsChange Function(String owner, T answer) change, {
    bool withTransactions = false,
  }) async {
    final owner = ref.read(contactsOwnerProvider);
    // A payment is a transaction: what shows those, and the balances of the accounts, loads again too.
    void tell(ContactsChange change) {
      state = change;
      if (!withTransactions) return;
      ref.read(transactionChangesProvider.notifier).reload();
      ref.read(accountsLoaderProvider.notifier).balancesChanged();
    }

    try {
      final answer = await send(ref.read(contactsApiProvider));
      if (ref.mounted) tell(change(owner, answer));
      return answer;
    } on ApiFailure catch (failure) {
      // Refused for what was typed: nothing is different. Otherwise what is on the screen is out of date, or it was done
      // and the answer was lost.
      final nothingNew =
          failure is ValidationFailure || failure is RateLimitedFailure || failure is UnauthenticatedFailure;
      if (ref.mounted && !nothingNew) tell(ContactsChange(owner: owner));
      rethrow;
    }
  }
}

final contactsChangesProvider = NotifierProvider<ContactsChanges, ContactsChange?>(ContactsChanges.new);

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

  /// Of a list of dues, over every page. Null while nobody knows them.
  final DueTotals? totals;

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

  /// Loads again after a write on transactions: one that pays a due may have been recorded, cancelled or approved.
  void _followPayments() => ref.listen(transactionChangesProvider, (_, _) => ref.invalidateSelf());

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

/// A list of the API, a page at a time. It follows every write at once and loads again behind it. The first page of the
/// list a screen opens with is kept on the phone for display, for one user in one workspace.
abstract class FeedLoader<T> extends AsyncNotifier<Owned<Feed<T>>> with _KeepsRefusal<Feed<T>> {
  /// How many pages are on the screen: loading again after a change brings as many.
  int _pages = 1;
  String? _shownFor;

  Future<Json> fetch(ContactsApi api, String? cursor);

  T parse(Json json);

  /// The part of a record that may be kept on the phone.
  Json forPhone(Json json);

  /// The name of what is kept, or null for a list that is not.
  String? get cacheName;

  /// Whether the query holds something of one workspace: a contact, or what was typed there. It is never sent in another.
  bool get isOfOneWorkspace;

  String idOf(T item);

  /// The record of this list that a write gave back.
  T? savedBy(ContactsChange change);

  bool matches(T item);

  Feed<T> _page(Json json) {
    final meta = asJson(json['meta']);
    return Feed(
      items: asJsonList(json['data']).map(parse).toList(),
      totals: meta['totals'] is Json ? DueTotals.fromJson(asJson(meta['totals'])) : null,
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
    final owner = ref.watch(contactsOwnerProvider);
    final userId = ref.watch(_userIdProvider);
    final workspaceId = ref.watch(currentWorkspaceIdProvider);
    // Not `watch`: the list stays on the screen while it loads again.
    ref.listen(contactsChangesProvider, (_, change) => _follow(change));
    _followPayments();
    final load = ++_load;
    if (userId.isEmpty || workspaceId == null) return (owner: owner, value: Feed<T>(items: const []));
    if (_shownFor != null && _shownFor != owner && isOfOneWorkspace) return _never();
    if (owner != _shownFor) _pages = 1;
    _shownFor = owner;
    final api = ref.read(contactsApiProvider);
    final cache = ref.read(displayCacheProvider);
    final session = ref.read(sessionProvider.notifier);
    final name = cacheName == null ? null : '$cacheName.$userId.$workspaceId';
    void keep(Json json) {
      if (name != null && session.isUser(userId)) unawaited(cache.write(name, json));
    }

    try {
      final json = await fetch(api, null);
      _answered(load);
      keep({
        'data': asJsonList(json['data']).map(forPhone).toList(),
        'meta': {'next_cursor': null, 'totals': asJson(json['meta'])['totals']},
      });
      var page = _page(json);
      final totals = page.totals;
      var items = page.items;
      for (var loaded = 1; loaded < _pages && page.nextCursor != null; loaded++) {
        // Another workspace in the meantime: nothing is asked there for this list.
        if (!ref.mounted || ref.read(contactsOwnerProvider) != owner) break;
        page = _page(await fetch(api, page.nextCursor));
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

  /// Shows a write at once and loads the list again behind it. A new record stands first until then, and the totals are
  /// left out: only the API adds.
  void _follow(ContactsChange? change) {
    final now = _shown;
    if (change != null && now != null && now.owner == change.owner) {
      final saved = savedBy(change);
      final id = saved == null ? null : idOf(saved);
      final shown = saved != null && matches(saved);
      final known = now.value.items.any((item) => idOf(item) == id);
      final items = [
        if (shown && !known) saved,
        for (final item in now.value.items)
          if (idOf(item) == id) ...[if (shown) saved] else if (idOf(item) != change.goneId) item,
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
      final page = _page(await fetch(ref.read(contactsApiProvider), feed.nextCursor));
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

class ContactFeedLoader extends FeedLoader<Contact> {
  ContactFeedLoader(this.query);

  final ContactQuery query;

  @override
  Future<Json> fetch(ContactsApi api, String? cursor) => api.contactsRaw(query, cursor: cursor);

  @override
  Contact parse(Json json) => Contact.fromJson(json);

  @override
  Json forPhone(Json json) => Contact.forPhone(json);

  /// What somebody searched for is not kept.
  @override
  String? get cacheName => query == (search: '', role: null, archived: false) ? 'contacts' : null;

  @override
  bool get isOfOneWorkspace => query.search.isNotEmpty;

  @override
  String idOf(Contact item) => item.id;

  @override
  Contact? savedBy(ContactsChange change) => change.contact;

  @override
  bool matches(Contact item) => query.matches(item);
}

final contactFeedLoaderProvider = AsyncNotifierProvider.autoDispose
    .family<ContactFeedLoader, Owned<Feed<Contact>>, ContactQuery>(ContactFeedLoader.new);

/// The contacts of the current workspace that a query asks for. Another workspace's are never shown.
/// [contactFeedLoaderProvider] loads the next page.
final contactFeedProvider = Provider.autoDispose.family<AsyncValue<Feed<Contact>>, ContactQuery>(
  (ref, query) => _onlyOf(ref.watch(contactFeedLoaderProvider(query)), ref.watch(contactsOwnerProvider)),
);

class DueFeedLoader extends FeedLoader<Due> {
  DueFeedLoader(this.query);

  final DueQuery query;

  @override
  Future<Json> fetch(ContactsApi api, String? cursor) => api.duesRaw(query, cursor: cursor);

  @override
  Due parse(Json json) => Due.fromJson(json);

  @override
  Json forPhone(Json json) => Due.forPhone(json);

  /// The two lists the screen of dues opens with.
  @override
  String? get cacheName {
    final direction = query.direction;
    final (:contactId, direction: _, :state, :kind, :from, :to) = query;
    final plain = contactId == null && state == DueState.owed && kind == null && from == null && to == null;
    return plain && direction != null ? 'dues.${direction.name}' : null;
  }

  @override
  bool get isOfOneWorkspace => query.contactId != null;

  @override
  String idOf(Due item) => item.id;

  @override
  Due? savedBy(ContactsChange change) => change.due;

  @override
  bool matches(Due item) => query.matches(item);
}

final dueFeedLoaderProvider = AsyncNotifierProvider.autoDispose.family<DueFeedLoader, Owned<Feed<Due>>, DueQuery>(
  DueFeedLoader.new,
);

/// The dues of the current workspace that a query asks for. [dueFeedLoaderProvider] loads the next page.
final dueFeedProvider = Provider.autoDispose.family<AsyncValue<Feed<Due>>, DueQuery>(
  (ref, query) => _onlyOf(ref.watch(dueFeedLoaderProvider(query)), ref.watch(contactsOwnerProvider)),
);

// ---------------------------------------------------------------------------------------------------------------
// One record

/// A record with whether it is an earlier answer, shown because the API could not be reached.
typedef Loaded<T> = ({T value, bool stale});

/// One record by its id. It stays in memory only: what a list leaves out (a phone number, notes) is never kept.
abstract class RecordLoader<T> extends AsyncNotifier<Owned<Loaded<T>>> with _KeepsRefusal<Loaded<T>> {
  RecordLoader(this.id);

  final String id;

  /// The workspace the record is in.
  String? _owner;

  Future<T> fetch(ContactsApi api);

  /// This record as a write gave it back.
  T? savedBy(ContactsChange change);

  @override
  Future<Owned<Loaded<T>>> build() async {
    final owner = ref.watch(contactsOwnerProvider);
    if (owner != (_owner ??= owner)) return _never();
    ref.listen(contactsChangesProvider, (_, change) => _follow(change));
    _followPayments();
    final load = ++_load;
    try {
      final value = await fetch(ref.read(contactsApiProvider));
      _answered(load);
      return (owner: owner, value: (value: value, stale: false));
    } on ApiFailure catch (failure) {
      _failed(load, owner, failure);
      final last = _shown;
      if (last == null || last.owner != owner) rethrow;
      return (owner: owner, value: (value: last.value.value, stale: true));
    }
  }

  void _follow(ContactsChange? change) {
    // Its screen closes by itself.
    if (change?.goneId == id) return;
    final now = _shown;
    final saved = change == null ? null : savedBy(change);
    if (saved != null && now != null && now.owner == change!.owner) {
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

class ContactLoader extends RecordLoader<Contact> {
  ContactLoader(super.id);

  @override
  Future<Contact> fetch(ContactsApi api) => api.contact(id);

  @override
  Contact? savedBy(ContactsChange change) => change.contact?.id == id ? change.contact : null;
}

final contactLoaderProvider = AsyncNotifierProvider.autoDispose.family<ContactLoader, Owned<Loaded<Contact>>, String>(
  ContactLoader.new,
);

final contactProvider = Provider.autoDispose.family<AsyncValue<Loaded<Contact>>, String>(
  (ref, id) => _onlyOf(ref.watch(contactLoaderProvider(id)), ref.watch(contactsOwnerProvider)),
);

class ContactBalanceLoader extends RecordLoader<ContactBalance> {
  ContactBalanceLoader(super.id);

  @override
  Future<ContactBalance> fetch(ContactsApi api) => api.balance(id);

  @override
  ContactBalance? savedBy(ContactsChange change) => null;
}

final contactBalanceLoaderProvider = AsyncNotifierProvider.autoDispose
    .family<ContactBalanceLoader, Owned<Loaded<ContactBalance>>, String>(ContactBalanceLoader.new);

/// What is open with a contact. Asked for only by a member with `dues.view`.
final contactBalanceProvider = Provider.autoDispose.family<AsyncValue<Loaded<ContactBalance>>, String>(
  (ref, id) => _onlyOf(ref.watch(contactBalanceLoaderProvider(id)), ref.watch(contactsOwnerProvider)),
);

class DueLoader extends RecordLoader<Due> {
  DueLoader(super.id);

  @override
  Future<Due> fetch(ContactsApi api) => api.due(id);

  @override
  Due? savedBy(ContactsChange change) => change.due?.id == id ? change.due : null;
}

final dueLoaderProvider = AsyncNotifierProvider.autoDispose.family<DueLoader, Owned<Loaded<Due>>, String>(
  DueLoader.new,
);

final dueProvider = Provider.autoDispose.family<AsyncValue<Loaded<Due>>, String>(
  (ref, id) => _onlyOf(ref.watch(dueLoaderProvider(id)), ref.watch(contactsOwnerProvider)),
);

// ---------------------------------------------------------------------------------------------------------------
// The home page

/// The two widgets of the home page: `dues_receivable` and `dues_payable`.
String openDuesKey(DueDirection direction) => 'dues_${direction.name}';

/// What is still owed each way, from one request for the widgets that are on the home page. The last answer is kept on the
/// phone for display, for one user in one workspace.
class OpenDuesLoader extends AsyncNotifier<Owned<Json>> with _KeepsRefusal<Json> {
  @override
  Future<Owned<Json>> build() async {
    final owner = ref.watch(contactsOwnerProvider);
    final userId = ref.watch(_userIdProvider);
    final workspaceId = ref.watch(currentWorkspaceIdProvider);
    // Not `watch`: the figures stay on the screen while they load again.
    ref.listen(contactsChangesProvider, (_, _) => ref.invalidateSelf());
    _followPayments();
    // The member arranged the home page, or pulled it down. In another workspace they come after this was asked for the
    // first time, and until then there was nothing to ask.
    ref.listen(capabilitiesProvider, (before, now) {
      if (now.value != null && !identical(before?.value, now.value)) ref.invalidateSelf();
    });
    final load = ++_load;
    final offered = {...?ref.read(capabilitiesProvider).value?.widgets.map((entry) => entry.key)};
    final keys = [...DueDirection.values.map(openDuesKey).where(offered.contains)];
    if (userId.isEmpty || workspaceId == null || keys.isEmpty) return (owner: owner, value: const <String, dynamic>{});
    final cache = ref.read(displayCacheProvider);
    final session = ref.read(sessionProvider.notifier);
    final name = 'dues.home.$userId.$workspaceId';
    void keep(Json json) {
      if (session.isUser(userId)) unawaited(cache.write(name, json));
    }

    try {
      final data = await ref.read(contactsApiProvider).widgetsRaw(keys);
      _answered(load);
      final value = {for (final key in keys) key: data[key]};
      keep(value);
      return (owner: owner, value: value);
    } on ApiFailure catch (failure) {
      if (failure is ForbiddenFailure) keep(const {});
      _failed(load, owner, failure);
      final last = _shown;
      if (last != null && last.owner == owner && last.value.isNotEmpty) return last;
      final cached = cache.read(name);
      if (cached == null || cached.isEmpty) rethrow;
      return (owner: owner, value: cached);
    }
  }
}

final openDuesLoaderProvider = AsyncNotifierProvider.autoDispose<OpenDuesLoader, Owned<Json>>(OpenDuesLoader.new);

/// What is still owed one way: loading, failed, null when the API has no data for it, or the figures.
final openDuesProvider = Provider.autoDispose.family<AsyncValue<OpenDues?>, DueDirection>((ref, direction) {
  final loader = ref.watch(openDuesLoaderProvider);
  final loaded = _onlyOf(loader, ref.watch(contactsOwnerProvider));
  // Shown again a moment ago: it is on its way.
  if (loaded.value case final json? when !json.containsKey(openDuesKey(direction)) && loader.isLoading) {
    return const AsyncLoading();
  }
  return loaded.whenData((json) {
    final data = json[openDuesKey(direction)];
    return data is Json ? OpenDues.fromJson(data) : null;
  });
});

// ---------------------------------------------------------------------------------------------------------------
// The people of the workspace

// By owner, so that one workspace's members are never offered in the next.
final _membersOfProvider = FutureProvider.autoDispose.family<List<LinkableMember>, String>(
  (ref, owner) =>
      ref.read(contactsApiProvider).members(goOn: () => ref.mounted && ref.read(contactsOwnerProvider) == owner),
);

/// The active members, for linking a contact to one. Asked for only by a member with `tenancy.view`.
final linkableMembersProvider = Provider.autoDispose<AsyncValue<List<LinkableMember>>>(
  (ref) => ref.watch(_membersOfProvider(ref.watch(contactsOwnerProvider))),
);

/// Loads the members again after a failure.
void retryMembers(WidgetRef ref) => ref.invalidate(_membersOfProvider);

/// Whether nobody else can see what is recorded here: a personal workspace with one member and no open invitation, as
/// far as the capabilities say.
final isAloneProvider = Provider<bool>((ref) {
  final capabilities = ref.watch(capabilitiesProvider).value;
  final members = capabilities?.limits['members'];
  return capabilities?.workspaceType == 'personal' && members != null && members.used <= 1;
});
