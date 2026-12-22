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

/// Who the answers belong to: a user in one workspace.
String _owner(Ref ref) => CapabilitiesLoader.owner(ref.watch(_userIdProvider), ref.watch(currentWorkspaceIdProvider));

final _userIdProvider = Provider<String>((ref) => ref.watch(currentUserProvider)?.id ?? '');

// ---------------------------------------------------------------------------------------------------------------
// Categories

/// Loads `GET /categories` for the current workspace and keeps it for every screen and picker. The writes go through
/// here too, so the list follows each of them at once.
class CategoriesLoader extends AsyncNotifier<Owned<CategoryList>> {
  @override
  Future<Owned<CategoryList>> build() async {
    final owner = _owner(ref);
    final userId = ref.watch(_userIdProvider);
    final workspaceId = ref.watch(currentWorkspaceIdProvider);
    if (userId.isEmpty || workspaceId == null) return (owner: owner, value: const CategoryList([]));
    final cache = ref.read(displayCacheProvider);
    final session = ref.read(sessionProvider.notifier);
    final cacheName = 'categories.$workspaceId';
    try {
      final json = await ref.read(categoriesApiProvider).listRaw();
      if (session.isUser(userId)) unawaited(cache.write(cacheName, json));
      return (owner: owner, value: CategoryList(CategoriesApi.parseList(json)));
    } on ApiFailure catch (failure) {
      final cached = _mayShowLast(failure) ? cache.read(cacheName) : null;
      if (cached == null) rethrow;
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
  /// children too. A refusal also loads it again, because it means the list on the screen is out of date.
  Future<T> _write<T>(
    Future<T> Function(CategoriesApi api) send,
    List<Category> Function(List<Category> list, T answer) shown,
  ) async {
    final owner = state.value?.owner;
    try {
      final answer = await send(ref.read(categoriesApiProvider));
      if (ref.mounted) {
        final now = state.value;
        if (now != null && now.owner == owner) {
          state = AsyncData((owner: now.owner, value: CategoryList(shown(now.value.all, answer))));
        }
        ref.invalidateSelf();
      }
      return answer;
    } on ApiFailure catch (failure) {
      final stale = failure is! NetworkFailure && failure is! UnauthenticatedFailure;
      if (ref.mounted && stale) ref.invalidateSelf();
      rethrow;
    }
  }
}

final categoriesLoaderProvider = AsyncNotifierProvider<CategoriesLoader, Owned<CategoryList>>(CategoriesLoader.new);

/// The categories of the current workspace: what every screen and picker reads. Another workspace's are never shown.
/// Writes go through [categoriesLoaderProvider].
final categoriesProvider = Provider<AsyncValue<CategoryList>>((ref) {
  final loaded = ref.watch(categoriesLoaderProvider);
  final last = loaded.value;
  final failed = loaded.hasError && !loaded.isLoading;
  if (last != null && last.owner == _owner(ref) && !(failed && loaded.error is ForbiddenFailure)) {
    return AsyncData(last.value);
  }
  return failed ? AsyncError(loaded.error!, loaded.stackTrace!) : const AsyncLoading();
});

// ---------------------------------------------------------------------------------------------------------------
// Tags

/// The writes on tags. The state counts them: a list that shows tags listens to it to load again, because a renamed or
/// deleted tag changes everywhere it is shown.
class TagChanges extends Notifier<int> {
  @override
  int build() => 0;

  Future<Tag> create(String name) => _write((api) => api.createTag(name));

  Future<Tag> rename(String id, String name) => _write((api) => api.renameTag(id, name));

  Future<void> delete(String id) => _write((api) => api.deleteTag(id));

  Future<T> _write<T>(Future<T> Function(CategoriesApi api) send) async {
    try {
      final answer = await send(ref.read(categoriesApiProvider));
      if (ref.mounted) state++;
      return answer;
    } on NotFoundFailure {
      // Somebody else deleted it.
      if (ref.mounted) state++;
      rethrow;
    }
  }
}

final tagChangesProvider = NotifierProvider<TagChanges, int>(TagChanges.new);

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
}

/// `GET /tags`, a page at a time, for one search ([query], empty for all).
class TagFeedLoader extends AsyncNotifier<TagFeed> {
  TagFeedLoader(this.query);

  final String query;

  /// How many pages are on the screen: loading again after a change brings as many.
  int _pages = 1;
  String? _shownFor;

  @override
  Future<TagFeed> build() async {
    final owner = _owner(ref);
    final userId = ref.watch(_userIdProvider);
    final workspaceId = ref.watch(currentWorkspaceIdProvider);
    // Not `watch`: the list stays on the screen while it loads again.
    ref.listen(tagChangesProvider, (_, _) => ref.invalidateSelf());
    if (owner != _shownFor) _pages = 1;
    _shownFor = owner;
    final api = ref.read(categoriesApiProvider);
    final cache = ref.read(displayCacheProvider);
    final session = ref.read(sessionProvider.notifier);
    final cacheName = 'tags.$workspaceId';
    try {
      final json = await api.tagsRaw(name: query);
      if (query.isEmpty && session.isUser(userId)) unawaited(cache.write(cacheName, json));
      var page = CategoriesApi.parseTags(json);
      final tags = [...page.tags];
      for (var loaded = 1; loaded < _pages && page.nextCursor != null; loaded++) {
        page = CategoriesApi.parseTags(await api.tagsRaw(name: query, cursor: page.nextCursor));
        tags.addAll(page.tags);
      }
      return TagFeed(tags: tags, nextCursor: page.nextCursor);
    } on ApiFailure catch (failure) {
      final cached = query.isEmpty && _mayShowLast(failure) ? cache.read(cacheName) : null;
      if (cached == null) rethrow;
      return TagFeed(tags: CategoriesApi.parseTags(cached).tags, fromCache: true);
    }
  }

  Future<void> loadMore() async {
    final feed = state.value;
    if (feed == null || feed.nextCursor == null || feed.loadingMore || state.isLoading) return;
    final loading = TagFeed(tags: feed.tags, nextCursor: feed.nextCursor, loadingMore: true);
    state = AsyncData(loading);
    TagFeed next;
    try {
      final json = await ref.read(categoriesApiProvider).tagsRaw(name: query, cursor: feed.nextCursor);
      final page = CategoriesApi.parseTags(json);
      next = TagFeed(tags: [...feed.tags, ...page.tags], nextCursor: page.nextCursor);
    } on ApiFailure catch (failure) {
      next = TagFeed(tags: feed.tags, nextCursor: feed.nextCursor, moreError: failure);
    }
    // Loaded again, or another workspace, in the meantime: this page belongs to a list that is gone.
    if (!ref.mounted || state.isLoading || !identical(state.value, loading)) return;
    if (next.moreError == null) _pages++;
    state = AsyncData(next);
  }
}

final tagFeedProvider = AsyncNotifierProvider.autoDispose.family<TagFeedLoader, TagFeed, String>(TagFeedLoader.new);
