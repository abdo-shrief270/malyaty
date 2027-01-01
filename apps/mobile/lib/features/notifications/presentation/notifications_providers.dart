import 'dart:async';
import 'dart:math';

import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../app/locale_controller.dart';
import '../../../core/api/api_failure.dart';
import '../../../core/api/json.dart';
import '../../../core/session/session_providers.dart';
import '../../projects/projects_feature.dart' show WorkFeed, WorkFeedLoader, onlyOf, workOwnerProvider;
import '../data/notifications_api.dart';
import '../domain/app_notification.dart';

// ---------------------------------------------------------------------------------------------------------------
// The bell

/// How many are not read, for the bell. Null while nobody knows: the bell then has no number. It is asked for when it is
/// first shown, for each workspace, and when the app comes back to the front, at most once a minute. The list brings the
/// number as well.
class UnreadController extends Notifier<int?> {
  static const _pause = Duration(minutes: 1);

  /// Counts the questions. An answer to one that was asked before the last change here says nothing any more.
  int _asked = 0;
  int _known = 0;

  /// Marks that are on their way: until they are done no answer is certain to know of them.
  int _marking = 0;
  DateTime? _askedAt;

  @override
  int? build() {
    ref.watch(workOwnerProvider);
    _known = ++_asked;
    _marking = 0;
    _askedAt = null;
    if (ref.watch(currentWorkspaceIdProvider) != null) unawaited(_ask());
    return null;
  }

  /// The app is in front again. [now] is for a sign that there is something new.
  Future<void> refresh({bool now = false}) async {
    if (ref.read(currentWorkspaceIdProvider) == null) return;
    final last = _askedAt;
    if (!now && last != null && ref.read(clockProvider)().difference(last).abs() < _pause) return;
    final before = state;
    await _ask();
    // The list behind it is old too.
    if (ref.mounted && state != before) ref.invalidate(notificationFeedLoaderProvider);
  }

  Future<void> _ask() async {
    final at = _askedAt = ref.read(clockProvider)();
    final question = ask();
    try {
      answer(question, await ref.read(notificationsApiProvider).unread());
    } on ApiFailure catch (failure) {
      // The last number stays. Without a connection the next look asks again.
      if (ref.mounted && failure is NetworkFailure && _askedAt == at) _askedAt = null;
    }
  }

  /// Before something is asked whose answer has the number: what [answer] wants to know.
  int ask() => ++_asked;

  void answer(int question, int unread) {
    if (!ref.mounted || question <= _known || _marking > 0) return;
    _known = question;
    state = unread;
  }

  /// One less from now on, while the API is told. Gives back what to call when it knows, with whether it was done.
  void Function({required bool done}) markOne() {
    final owner = ref.read(workOwnerProvider);
    _marking++;
    _change(-1);
    return ({required done}) {
      if (!ref.mounted || ref.read(workOwnerProvider) != owner) return;
      _marking = max(0, _marking - 1);
      _change(done ? 0 : 1);
    };
  }

  void _change(int by) {
    _known = ++_asked;
    final now = state;
    if (now != null) state = max(0, now + by);
  }

  /// What the API says is left after all were marked.
  void left(String owner, int unread) {
    if (!ref.mounted || ref.read(workOwnerProvider) != owner) return;
    _known = ++_asked;
    state = unread;
  }
}

final unreadProvider = NotifierProvider<UnreadController, int?>(UnreadController.new);

// ---------------------------------------------------------------------------------------------------------------
// The list

/// Which ones were read here. An answer of the list that was on its way meanwhile does not know of them.
class ReadHere extends Notifier<Set<String>> {
  @override
  Set<String> build() {
    ref.watch(workOwnerProvider);
    return const {};
  }

  void add(Iterable<String> ids) => state = {...state, ...ids};

  void takeBack(String id) => state = {...state}..remove(id);
}

final _readHereProvider = NotifierProvider<ReadHere, Set<String>>(ReadHere.new);

class NotificationFeedLoader extends WorkFeedLoader<AppNotification> {
  @override
  void listen() {
    // The API writes the texts, in the language of the question.
    ref.listen(languageCodeProvider, (_, _) => ref.invalidateSelf());
  }

  @override
  Future<Json> page(String? cursor) async {
    final unread = ref.read(unreadProvider.notifier);
    final question = unread.ask();
    final json = await ref.read(notificationsApiProvider).pageRaw(cursor: cursor);
    if (asJson(json['meta'])['unread'] case final int count) unread.answer(question, count);
    return json;
  }

  @override
  AppNotification parse(Json json) => AppNotification.fromJson(json);

  /// In the language it was asked for: with another one the phone has nothing to show.
  @override
  String get cacheName => 'notifications.${ref.read(languageCodeProvider)}';

  @override
  Json forPhone(Json json) => json;

  @override
  bool get isOfOneWorkspace => false;

  @override
  String idOf(AppNotification item) => item.id;

  @override
  bool matches(AppNotification item) => true;
}

final notificationFeedLoaderProvider =
    AsyncNotifierProvider.autoDispose<NotificationFeedLoader, ({String owner, WorkFeed<AppNotification> value})>(
      NotificationFeedLoader.new,
    );

/// The notifications of the user in the current workspace, the newest first. [notificationFeedLoaderProvider] loads the
/// next page.
final notificationFeedProvider = Provider.autoDispose<AsyncValue<WorkFeed<AppNotification>>>((ref) {
  final feed = onlyOf(ref.watch(notificationFeedLoaderProvider), ref.watch(workOwnerProvider));
  final read = ref.watch(_readHereProvider);
  if (read.isEmpty) return feed;
  return feed.whenData(
    (feed) => WorkFeed(
      items: [for (final item in feed.items) read.contains(item.id) ? item.asRead() : item],
      meta: feed.meta,
      nextCursor: feed.nextCursor,
      loadingMore: feed.loadingMore,
      moreError: feed.moreError,
      fromCache: feed.fromCache,
    ),
  );
});

// ---------------------------------------------------------------------------------------------------------------
// Marking as read

/// Tells the API what was read. The list and the bell show it at once, and take it back when it did not work.
class NotificationMarks {
  const NotificationMarks(this._ref);

  final Ref _ref;

  /// Null when it was done.
  Future<ApiFailure?> read(AppNotification item) async {
    if (item.isRead) return null;
    final owner = _ref.read(workOwnerProvider);
    final told = _ref.read(unreadProvider.notifier).markOne();
    _ref.read(_readHereProvider.notifier).add([item.id]);
    try {
      await _ref.read(notificationsApiProvider).read(item.id);
      told(done: true);
      return null;
    } on NotFoundFailure {
      // Older than what is kept: there is nothing left to mark.
      told(done: true);
      return null;
    } on ApiFailure catch (failure) {
      told(done: false);
      if (_ref.mounted && _ref.read(workOwnerProvider) == owner) {
        _ref.read(_readHereProvider.notifier).takeBack(item.id);
      }
      return failure;
    }
  }

  /// For one that was opened from outside the list: only its id is known, so the API has the number.
  Future<void> readById(String id) async {
    final owner = _ref.read(workOwnerProvider);
    try {
      await _ref.read(notificationsApiProvider).read(id);
    } on ApiFailure {
      // It stays unread in the list. Nothing here depends on it.
      return;
    }
    if (!_ref.mounted || _ref.read(workOwnerProvider) != owner) return;
    _ref.read(_readHereProvider.notifier).add([id]);
    await _ref.read(unreadProvider.notifier).refresh(now: true);
  }

  /// Marks all of [items] and what is older. What came after the first of them stays unread.
  Future<void> readAll(List<AppNotification> items) async {
    final owner = _ref.read(workOwnerProvider);
    final left = await _ref.read(notificationsApiProvider).readAll(upTo: items.first.id);
    if (!_ref.mounted || _ref.read(workOwnerProvider) != owner) return;
    _ref.read(_readHereProvider.notifier).add([for (final item in items) item.id]);
    _ref.read(unreadProvider.notifier).left(owner, left);
    _ref.invalidate(notificationFeedLoaderProvider);
  }
}

final notificationMarksProvider = Provider<NotificationMarks>(NotificationMarks.new);
