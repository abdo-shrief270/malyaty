import 'dart:async';

import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../core/api/api_failure.dart';
import '../../../core/api/json.dart';
import '../../../core/session/session_providers.dart';
import '../../../core/storage/display_cache.dart';
import '../data/categories_api.dart';
import '../domain/category.dart';
import '../domain/tag.dart';

/// Whether the last answer may stand in for [failure]: only when the API gave none. A refusal is shown as one.
bool _mayShowLast(ApiFailure failure) =>
    failure is NetworkFailure || failure is ServerFailure || failure is RateLimitedFailure;

final _userIdProvider = Provider<String>((ref) => ref.watch(currentUserProvider)?.id ?? '');

/// Who the answers belong to: a user in one workspace.
final _ownerProvider = Provider<String>(
  (ref) => CapabilitiesLoader.owner(ref.watch(_userIdProvider), ref.watch(currentWorkspaceIdProvider)),
);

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
    if (failure is ForbiddenFailure && load == _load) _refused = (owner: owner, failure: failure);
    if (!_mayShowLast(failure)) throw failure;
    if (_refused case (owner: final refused, failure: final refusal) when refused == owner) throw refusal;
  }
}

// ---------------------------------------------------------------------------------------------------------------
// Categories

/// Loads `GET /categories` for the current workspace and keeps it for every screen and picker. The writes go through
/// here too, so the list follows each of them at once.
class CategoriesLoader extends AsyncNotifier<Owned<CategoryList>> with _KeepsRefusal<CategoryList> {
  @override
  Future<Owned<CategoryList>> build() async {
    final owner = ref.watch(_ownerProvider);
    final userId = ref.watch(_userIdProvider);
    final workspaceId = ref.watch(currentWorkspaceIdProvider);
    final load = ++_load;
    if (userId.isEmpty || workspaceId == null) return (owner: owner, value: const CategoryList([]));
    final cache = ref.read(displayCacheProvider);
    final session = ref.read(sessionProvider.notifier);
    final cacheName = 'categories.$workspaceId';
    try {
      final json = await ref.read(categoriesApiProvider).listRaw();
      _answered(load);
      if (session.isUser(userId)) unawaited(cache.write(cacheName, json));
      return (owner: owner, value: CategoryList(CategoriesApi.parseList(json)));
    } on ApiFailure catch (failure) {
      // No longer allowed to see them: nothing of them stays on the phone.
      if (failure is ForbiddenFailure && session.isUser(userId)) unawaited(cache.write(cacheName, const {}));
      _failed(load, owner, failure);
      // What is on the screen is newer than what the phone kept: something may have been saved since.
      final last = _shown;
      if (last != null && last.owner == owner) {
        return (owner: owner, value: CategoryList(last.value.all, fromCache: true));
      }
      final cached = cache.read(cacheName);
      if (cached == null || cached.isEmpty) rethrow;
      return (owner: owner, value: CategoryList(CategoriesApi.parseList(cached), fromCache: true));
    }
  }

  /// Loads again behind what is on the screen, for a screen or a sheet that opens: somebody else may have changed it.
  void refresh() {
    if (!state.isLoading) ref.invalidateSelf();
  }

  Future<Category> create(Json body) => _write((api) => api.create(body), (list, created) {
    // Where the API puts it: at the end of its group. A parent stands before its children, wherever they are.
    final last = list.lastIndexWhere((c) => c.id == created.parentId || c.parentId == created.parentId);
    final at = created.parentId == null || last < 0 ? list.length : last + 1;
    return [...list.take(at), created, ...list.skip(at)];
  });

  Future<Category> save(String id, Json changes) =>
      _write((api) => api.update(id, changes), (list, saved) => [for (final c in list) c.id == id ? saved : c]);

  Future<void> delete(String id) =>
      _write((api) => api.delete(id), (list, _) => list.where((c) => c.id != id).toList());

  Future<void> reorder(List<String> ids) => _write((api) => api.reorder(ids), (list, _) {
    final byId = {for (final category in list) category.id: category};
    final next = ids.iterator;
    // The group keeps its places in the list; only who stands on which one changes.
    return [for (final c in list) !ids.contains(c.id) || !next.moveNext() ? c : byId[next.current] ?? c];
  });

  /// Sends a write, shows what it did at once ([shown]), and loads the list again: archiving a parent changes its
  /// children too. A failure also loads it again: a refusal means that the list on the screen is out of date, and a write
  /// whose answer was lost may have been done.
  Future<T> _write<T>(
    Future<T> Function(CategoriesApi api) send,
    List<Category> Function(List<Category> list, T answer) shown,
  ) async {
    final owner = _shown?.owner;
    try {
      final answer = await send(ref.read(categoriesApiProvider));
      if (ref.mounted) {
        final now = _shown;
        if (now != null && now.owner == owner) {
          state = AsyncData((owner: now.owner, value: CategoryList(shown(now.value.all, answer))));
        }
        ref.invalidateSelf();
      }
      return answer;
    } on ApiFailure catch (failure) {
      if (ref.mounted && failure is! UnauthenticatedFailure) ref.invalidateSelf();
      rethrow;
    }
  }
}

final categoriesLoaderProvider = AsyncNotifierProvider<CategoriesLoader, Owned<CategoryList>>(CategoriesLoader.new);

/// What [loaded] holds for [owner], as a screen shows it: the last answer while it loads again, never the one of another
/// workspace, and nothing after a 403.
AsyncValue<T> _onlyOf<T>(AsyncValue<Owned<T>> loaded, String owner) {
  final last = loaded.value;
  final failed = loaded.hasError && !loaded.isLoading;
  // Also while it loads again after a refusal.
  final refused = loaded.error is ForbiddenFailure;
  if (last != null && last.owner == owner && !refused) return AsyncData(last.value);
  return failed ? AsyncError(loaded.error!, loaded.stackTrace!) : AsyncLoading<T>();
}

/// The categories of the current workspace: what every screen and picker reads. Another workspace's are never shown.
/// Writes go through [categoriesLoaderProvider].
final categoriesProvider = Provider<AsyncValue<CategoryList>>(
  (ref) => _onlyOf(ref.watch(categoriesLoaderProvider), ref.watch(_ownerProvider)),
);

// ---------------------------------------------------------------------------------------------------------------
// Tags

/// What a write did to the tags of [owner]: [saved] is new or has another name, [deletedId] is gone. Neither when nobody
/// knows what became of it and the tags have to be asked for again.
class TagChange {
  const TagChange({required this.owner, this.saved, this.deletedId});

  final String owner;
  final Tag? saved;
  final String? deletedId;
}

/// The writes on tags. The state is the last one: a list that shows tags listens to it to load again, because a renamed
/// or deleted tag changes everywhere it is shown.
class TagChanges extends Notifier<TagChange?> {
  @override
  TagChange? build() => null;

  Future<Tag> create(String name) => _write((api) => api.createTag(name), saved: (tag) => tag);

  Future<Tag> rename(String id, String name) => _write((api) => api.renameTag(id, name), saved: (tag) => tag);

  Future<void> delete(String id) => _write((api) => api.deleteTag(id), deletedId: id);

  Future<T> _write<T>(
    Future<T> Function(CategoriesApi api) send, {
    Tag Function(T answer)? saved,
    String? deletedId,
  }) async {
    final owner = ref.read(_ownerProvider);
    try {
      final answer = await send(ref.read(categoriesApiProvider));
      if (ref.mounted) state = TagChange(owner: owner, saved: saved?.call(answer), deletedId: deletedId);
      return answer;
    } on ApiFailure catch (failure) {
      // Somebody else added or deleted it, or it was done and the answer was lost: what is on the screen is old.
      if (ref.mounted && failure is! UnauthenticatedFailure) state = TagChange(owner: owner);
      rethrow;
    }
  }
}

final tagChangesProvider = NotifierProvider<TagChanges, TagChange?>(TagChanges.new);

/// What a list of tags has loaded so far.
class TagFeed {
  const TagFeed({
    required this.tags,
    this.nextCursor,
    this.loadingMore = false,
    this.moreError,
    this.fromCache = false,
  });

  final List<Tag> tags;

  /// Null on the last page.
  final String? nextCursor;
  final bool loadingMore;

  /// Why the next page did not come. The tags stay on the screen.
  final Object? moreError;

  /// The last answer the phone saw, shown because the API could not be reached.
  final bool fromCache;

  /// The same with other [tags], as the answer to a write or to the API being out of reach.
  TagFeed _with({List<Tag>? tags, bool? fromCache}) => TagFeed(
    tags: tags ?? this.tags,
    nextCursor: nextCursor,
    moreError: moreError,
    fromCache: fromCache ?? this.fromCache,
  );
}

/// `GET /tags`, a page at a time, for one search ([query], empty for all).
class TagFeedLoader extends AsyncNotifier<Owned<TagFeed>> with _KeepsRefusal<TagFeed> {
  TagFeedLoader(this.query);

  final String query;

  /// How many pages are on the screen: loading again after a change brings as many.
  int _pages = 1;
  String? _shownFor;

  @override
  Future<Owned<TagFeed>> build() async {
    final owner = ref.watch(_ownerProvider);
    final userId = ref.watch(_userIdProvider);
    final workspaceId = ref.watch(currentWorkspaceIdProvider);
    // Not `watch`: the list stays on the screen while it loads again.
    ref.listen(tagChangesProvider, (_, change) => _follow(change));
    final load = ++_load;
    if (owner != _shownFor) _pages = 1;
    _shownFor = owner;
    final api = ref.read(categoriesApiProvider);
    final cache = ref.read(displayCacheProvider);
    final session = ref.read(sessionProvider.notifier);
    final cacheName = 'tags.$workspaceId';
    try {
      final json = await api.tagsRaw(name: query);
      _answered(load);
      if (query.isEmpty && session.isUser(userId)) unawaited(cache.write(cacheName, json));
      var page = CategoriesApi.parseTags(json);
      final tags = [...page.tags];
      for (var loaded = 1; loaded < _pages && page.nextCursor != null; loaded++) {
        page = CategoriesApi.parseTags(await api.tagsRaw(name: query, cursor: page.nextCursor));
        tags.addAll(page.tags);
      }
      return (owner: owner, value: TagFeed(tags: tags, nextCursor: page.nextCursor));
    } on ApiFailure catch (failure) {
      // No longer allowed to see them: nothing of them stays on the phone.
      if (failure is ForbiddenFailure && session.isUser(userId)) unawaited(cache.write(cacheName, const {}));
      _failed(load, owner, failure);
      // What is on the screen is newer than what the phone kept: something may have been saved since.
      final last = _shown;
      if (last != null && last.owner == owner) return (owner: owner, value: last.value._with(fromCache: true));
      final cached = query.isEmpty ? cache.read(cacheName) : null;
      if (cached == null || cached.isEmpty) rethrow;
      return (owner: owner, value: TagFeed(tags: CategoriesApi.parseTags(cached).tags, fromCache: true));
    }
  }

  /// Shows a write at once and loads the tags again behind it. A new tag stands first until then.
  void _follow(TagChange? change) {
    final now = _shown;
    if (change != null && now != null && now.owner == change.owner) {
      final saved = change.saved;
      final isKnown = now.value.tags.any((tag) => tag.id == saved?.id);
      final tags = [
        if (saved != null && !isKnown && searchKey(saved.name).contains(searchKey(query))) saved,
        for (final tag in now.value.tags)
          if (tag.id != change.deletedId) tag.id == saved?.id ? saved! : tag,
      ];
      state = AsyncData((owner: now.owner, value: now.value._with(tags: tags)));
    }
    ref.invalidateSelf();
  }

  Future<void> loadMore() async {
    final now = _shown;
    if (now == null || state.isLoading) return;
    final (:owner, value: feed) = now;
    if (feed.nextCursor == null || feed.loadingMore) return;
    final loading = TagFeed(tags: feed.tags, nextCursor: feed.nextCursor, loadingMore: true, fromCache: feed.fromCache);
    state = AsyncData((owner: owner, value: loading));
    TagFeed next;
    try {
      final json = await ref.read(categoriesApiProvider).tagsRaw(name: query, cursor: feed.nextCursor);
      final page = CategoriesApi.parseTags(json);
      next = TagFeed(tags: [...feed.tags, ...page.tags], nextCursor: page.nextCursor, fromCache: feed.fromCache);
    } on ApiFailure catch (failure) {
      next = TagFeed(tags: feed.tags, nextCursor: feed.nextCursor, moreError: failure, fromCache: feed.fromCache);
    }
    // Loaded again, or another workspace, in the meantime: this page belongs to a list that is gone.
    if (!ref.mounted || state.isLoading || !identical(state.value?.value, loading)) return;
    if (next.moreError == null) _pages++;
    state = AsyncData((owner: owner, value: next));
  }
}

final tagFeedLoaderProvider = AsyncNotifierProvider.autoDispose.family<TagFeedLoader, Owned<TagFeed>, String>(
  TagFeedLoader.new,
);

/// The tags of the current workspace that contain a text: what the screen and the picker read. Another workspace's are
/// never shown. [tagFeedLoaderProvider] loads the next page.
final tagFeedProvider = Provider.autoDispose.family<AsyncValue<TagFeed>, String>(
  (ref, query) => _onlyOf(ref.watch(tagFeedLoaderProvider(query)), ref.watch(_ownerProvider)),
);
