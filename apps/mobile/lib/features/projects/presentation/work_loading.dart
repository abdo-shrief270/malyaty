import 'dart:async';

import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../core/api/api_failure.dart';
import '../../../core/api/json.dart';
import '../../../core/session/session_providers.dart';
import '../../../core/storage/display_cache.dart';

// How the features about work (projects, time, and whoever builds on them) load, follow a write and keep an answer for
// display. It knows nothing of one kind of record.

final _userIdProvider = Provider<String>((ref) => ref.watch(currentUserProvider)?.id ?? '');

/// Who everything here belongs to: a user in one workspace.
final workOwnerProvider = Provider<String>(
  (ref) => CapabilitiesLoader.owner(ref.watch(_userIdProvider), ref.watch(currentWorkspaceIdProvider)),
);

/// Whether the last answer may stand in for [failure]: only when the API gave none. A refusal is shown as one.
bool _mayShowLast(ApiFailure failure) =>
    failure is NetworkFailure || failure is ServerFailure || failure is RateLimitedFailure;

/// No longer allowed to see it, or the record is gone.
bool _isRefusal(Object? error) => error is ForbiddenFailure || error is NotFoundFailure;

/// For a question about one workspace after a switch to another: it is not asked there. Its screen closes.
Future<T> _never<T>() => Completer<T>().future;

/// What [loaded] holds for [owner], as a screen shows it: the last answer while it loads again, never the one of another
/// workspace, and nothing once the API refused it or the record is gone.
AsyncValue<T> onlyOf<T>(AsyncValue<Owned<T>> loaded, String owner) {
  final last = loaded.value;
  final failed = loaded.hasError && !loaded.isLoading;
  // Also while it loads again after a refusal.
  if (last != null && last.owner == owner && !_isRefusal(loaded.error)) return AsyncData(last.value);
  return failed ? AsyncError(loaded.error!, loaded.stackTrace!) : AsyncLoading<T>();
}

// ---------------------------------------------------------------------------------------------------------------
// Writes

/// What a write did in the workspace of [owner]: [saved] is new or changed, [goneId] is deleted. Neither when nobody
/// knows what became of it, or when something else changed, and everything has to be asked for again.
class WorkChange<T> {
  const WorkChange({required this.owner, this.saved, this.goneId});

  final String owner;
  final T? saved;
  final String? goneId;
}

/// The writes on one kind of record. The state is the last one, and whatever shows such records listens to it.
abstract class WorkChanges<T> extends Notifier<WorkChange<T>?> {
  @override
  WorkChange<T>? build() => null;

  /// Something else changed them: everything is asked for again.
  void reload() => state = WorkChange(owner: ref.read(workOwnerProvider));

  /// Somebody else deleted it: the lists that still name it are old.
  void gone(String id) => state = WorkChange(owner: ref.read(workOwnerProvider), goneId: id);

  /// Sends a write and tells everybody what it did. [saved] picks the record out of the answer, and [goneId] is the one it
  /// deletes. [also] tells other features, after a write that was done and after one that may have been.
  Future<R> write<R>(
    Future<R> Function() send, {
    T? Function(R answer)? saved,
    String? goneId,
    void Function()? also,
  }) async {
    final owner = ref.read(workOwnerProvider);
    try {
      final answer = await send();
      if (ref.mounted) {
        state = WorkChange(owner: owner, saved: saved?.call(answer), goneId: goneId);
        also?.call();
      }
      return answer;
    } on ApiFailure catch (failure) {
      // Refused for what was typed: nothing is different. Otherwise what is on the screen is out of date, or it was done
      // and the answer was lost.
      final nothingNew =
          failure is ValidationFailure || failure is RateLimitedFailure || failure is UnauthenticatedFailure;
      if (ref.mounted && !nothingNew) {
        state = WorkChange(owner: owner);
        also?.call();
      }
      rethrow;
    }
  }

  /// Deletes with [send]. That it was gone already is what was wanted: somebody else was faster, or the answer to the
  /// first try was lost.
  Future<void> remove(String? id, Future<void> Function() send, {void Function()? also}) => write<void>(
    () async {
      try {
        await send();
      } on NotFoundFailure {
        return;
      }
    },
    goneId: id,
    also: also,
  );
}

// ---------------------------------------------------------------------------------------------------------------
// Loading

/// Loads one answer for the current owner. Without a connection it shows the last one, but a refusal is the API's last
/// word until it answers again: what was on the screen before it is not shown any more.
abstract class WorkLoader<T> extends AsyncNotifier<Owned<T>> {
  /// Which load is the latest: an older answer that comes in after it says nothing.
  int _load = 0;
  ({String owner, ApiFailure failure})? _refused;
  String? _shownFor;

  /// What is on the screen. After a failure `state` still holds the answer from before it.
  Owned<T>? get shown => _refused == null ? state.value : null;

  /// Whether the question names something of one workspace. It is never asked in another.
  bool get isOfOneWorkspace;

  /// The name under which the phone keeps the answer for display, or null.
  String? get cacheName => null;

  /// Loads again after the writes this answer is about. Not `watch`: what is there stays on the screen meanwhile.
  void listen();

  /// Asks the API. [goOn] turns false when nobody waits for the answer any more. [keep] keeps what is shown of it.
  Future<T> ask(bool Function() goOn, void Function(Json json) keep);

  /// The answer that was kept. Throws a [FormatException] when it is none.
  T cached(Json json) => throw const FormatException();

  /// An answer that is shown once more because the API is out of reach.
  T asLast(T value) => value;

  /// Another workspace than the one before.
  void moved() {}

  @override
  Future<Owned<T>> build() async {
    final owner = ref.watch(workOwnerProvider);
    final userId = ref.watch(_userIdProvider);
    final workspaceId = ref.watch(currentWorkspaceIdProvider);
    listen();
    final load = ++_load;
    if (userId.isEmpty || workspaceId == null) return _never();
    if (_shownFor != null && _shownFor != owner && isOfOneWorkspace) return _never();
    if (_shownFor != owner) moved();
    _shownFor = owner;
    final cache = ref.read(displayCacheProvider);
    final session = ref.read(sessionProvider.notifier);
    final name = cacheName == null ? null : '$cacheName.$userId.$workspaceId';
    void keep(Json json) {
      if (name != null && load == _load && session.isUser(userId)) unawaited(cache.write(name, json));
    }

    try {
      final value = await ask(() => ref.mounted && ref.read(workOwnerProvider) == owner, keep);
      if (load == _load) _refused = null;
      return (owner: owner, value: value);
    } on ApiFailure catch (failure) {
      // No longer allowed to see it: nothing of it stays on the phone.
      if (failure is ForbiddenFailure) keep(const {});
      if (_isRefusal(failure) && load == _load) _refused = (owner: owner, failure: failure);
      if (!_mayShowLast(failure)) rethrow;
      if (_refused case (owner: final refused, failure: final refusal) when refused == owner) throw refusal;
      // What is on the screen is newer than what the phone kept: something may have been saved since.
      final last = shown;
      if (last != null && last.owner == owner) return (owner: owner, value: asLast(last.value));
      final json = name == null ? null : cache.read(name);
      if (json == null) rethrow;
      try {
        return (owner: owner, value: cached(json));
      } on FormatException {
        // Nothing worth showing was kept.
      }
      rethrow;
    }
  }

  /// Loads it again behind what is on the screen. True when the new answer came.
  Future<bool> refresh() async {
    ref.invalidateSelf();
    try {
      await future;
      return true;
    } on ApiFailure {
      // The screen shows it.
      return false;
    }
  }
}

/// A record with whether it is an earlier answer, shown because the API could not be reached.
typedef Loaded<T> = ({T value, bool stale});

/// One answer that is kept in memory only.
abstract class WorkRecordLoader<T> extends WorkLoader<Loaded<T>> {
  Future<T> fetch(bool Function() goOn);

  @override
  Future<Loaded<T>> ask(bool Function() goOn, void Function(Json json) keep) async =>
      (value: await fetch(goOn), stale: false);

  @override
  Loaded<T> asLast(Loaded<T> value) => (value: value.value, stale: true);

  /// It was deleted here: nothing is asked for any more, and every page that still shows it says that it is gone.
  bool get isGone => _isGone;
  bool _isGone = false;

  void leave() {
    if (_isGone) return;
    _isGone = true;
    state = AsyncError(const NotFoundFailure(code: 'not_found'), StackTrace.current);
  }

  /// Shows what a write gave back at once.
  void put(String owner, T value) {
    final now = shown;
    if (now == null || now.owner != owner) return;
    state = AsyncData((owner: owner, value: (value: value, stale: now.value.stale)));
  }

  @override
  Future<bool> refresh() async => await super.refresh() && !(state.value?.value.stale ?? true);
}

/// What a list has loaded so far.
class WorkFeed<T> {
  const WorkFeed({
    required this.items,
    this.meta = const {},
    this.nextCursor,
    this.loadingMore = false,
    this.moreError,
    this.fromCache = false,
  });

  final List<T> items;

  /// What the API says about all pages together. Empty while nobody knows it.
  final Json meta;

  /// Null on the last page.
  final String? nextCursor;
  final bool loadingMore;

  /// Why the next page did not come. What is there stays on the screen.
  final Object? moreError;

  /// The last answer the phone saw, shown because the API could not be reached.
  final bool fromCache;
}

/// A list of the API, a page at a time. It follows a write at once and loads again behind it.
abstract class WorkFeedLoader<T> extends WorkLoader<WorkFeed<T>> {
  /// How many pages are on the screen: loading again after a change brings as many.
  int _pages = 1;

  Future<Json> page(String? cursor);

  T parse(Json json);

  String idOf(T item);

  /// Whether the list shows [item], as far as the app can tell: the API decides when it is loaded again.
  bool matches(T item);

  /// [items] with a new or changed [item] where the API will put it. [at] is where it was, or -1 for a new one.
  List<T> placed(List<T> items, T item, int at) => [...items]..insert(at < 0 ? 0 : at, item);

  /// The part of a record that may be kept on the phone.
  Json forPhone(Json json) => const {};

  WorkFeed<T> _read(Json json, {bool fromCache = false}) => WorkFeed(
    items: asJsonList(json['data']).map(parse).toList(),
    meta: asJson(json['meta']),
    nextCursor: fromCache ? null : asStringOrNull(asJson(json['meta'])['next_cursor']),
    fromCache: fromCache,
  );

  /// [items] with the ones of the next page. One that moved between two requests is not shown twice.
  List<T> _with(List<T> items, List<T> next) {
    final known = items.map(idOf).toSet();
    return [...items, ...next.where((item) => !known.contains(idOf(item)))];
  }

  @override
  void moved() => _pages = 1;

  @override
  Future<WorkFeed<T>> ask(bool Function() goOn, void Function(Json json) keep) async {
    final json = await page(null);
    keep({
      'data': [for (final item in asJsonList(json['data'])) forPhone(item)],
      'meta': json['meta'],
    });
    var next = _read(json);
    final meta = next.meta;
    var items = next.items;
    for (var loaded = 1; loaded < _pages && next.nextCursor != null && goOn(); loaded++) {
      next = _read(await page(next.nextCursor));
      items = _with(items, next.items);
    }
    return WorkFeed(items: items, meta: meta, nextCursor: next.nextCursor);
  }

  @override
  WorkFeed<T> cached(Json json) => json['data'] is List ? _read(json, fromCache: true) : throw const FormatException();

  @override
  WorkFeed<T> asLast(WorkFeed<T> value) =>
      WorkFeed(items: value.items, meta: value.meta, nextCursor: value.nextCursor, fromCache: true);

  /// Shows [change] at once and loads the list again behind it. What the API says about all of it is left out until then:
  /// only the API adds.
  void follow(WorkChange<T>? change) {
    final now = shown;
    if (change != null && now != null && now.owner == change.owner) {
      final (saved, feed) = (change.saved, now.value);
      final gone = {?change.goneId, if (saved != null) idOf(saved)};
      final at = saved == null ? -1 : feed.items.indexWhere((item) => idOf(item) == idOf(saved));
      final rest = [...feed.items.where((item) => !gone.contains(idOf(item)))];
      state = AsyncData((
        owner: now.owner,
        value: WorkFeed(
          items: saved != null && matches(saved) ? placed(rest, saved, at) : rest,
          nextCursor: feed.nextCursor,
          fromCache: feed.fromCache,
        ),
      ));
    }
    ref.invalidateSelf();
  }

  Future<void> loadMore() async {
    final now = shown;
    if (now == null || state.isLoading) return;
    final (:owner, value: feed) = now;
    if (feed.nextCursor == null || feed.loadingMore) return;
    WorkFeed<T> next({List<T>? items, String? cursor, bool loadingMore = false, Object? error}) => WorkFeed(
      items: items ?? feed.items,
      meta: feed.meta,
      nextCursor: cursor,
      loadingMore: loadingMore,
      moreError: error,
      fromCache: feed.fromCache,
    );
    final loading = next(cursor: feed.nextCursor, loadingMore: true);
    state = AsyncData((owner: owner, value: loading));
    WorkFeed<T> after;
    try {
      final more = _read(await page(feed.nextCursor));
      after = next(items: _with(feed.items, more.items), cursor: more.nextCursor);
    } on ApiFailure catch (failure) {
      after = next(cursor: feed.nextCursor, error: failure);
    }
    // Loaded again, or another workspace, in the meantime: this page belongs to a list that is gone.
    if (!ref.mounted || state.isLoading || !identical(state.value?.value, loading)) return;
    if (after.moreError == null) _pages++;
    state = AsyncData((owner: owner, value: after));
  }
}

/// The data of one widget of the home page. The last answer is kept on the phone for display.
abstract class HomeWidgetLoader extends WorkLoader<Json?> {
  Future<Json?> fetch();

  /// The part of it that may be kept on the phone.
  Json forPhone(Json json) => json;

  @override
  bool get isOfOneWorkspace => false;

  /// The member arranged the home page, or pulled it down.
  @override
  void listen() => ref.listen(capabilitiesProvider, (before, now) {
    if (before?.value != null && now.value != null && !identical(before!.value, now.value)) ref.invalidateSelf();
  });

  @override
  Future<Json?> ask(bool Function() goOn, void Function(Json json) keep) async {
    final data = await fetch();
    keep(data == null ? const {} : forPhone(data));
    return data;
  }

  @override
  Json? cached(Json json) => json.isEmpty ? throw const FormatException() : json;
}
