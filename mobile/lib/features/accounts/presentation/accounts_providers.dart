import 'dart:async';

import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../core/api/api_failure.dart';
import '../../../core/api/json.dart';
import '../../../core/session/session_providers.dart';
import '../../../core/storage/display_cache.dart';
import '../../currency/currency_feature.dart' show rateChangesProvider;
import '../data/accounts_api.dart';
import '../domain/account.dart';

/// Whether the last answer may stand in for [failure]: only when the API gave none. A refusal is shown as one.
bool _mayShowLast(ApiFailure failure) =>
    failure is NetworkFailure || failure is ServerFailure || failure is RateLimitedFailure;

/// Whether nobody knows what became of the write that ended with [error]: it may have been done.
bool isAnswerLost(Object error) => error is NetworkFailure || error is ServerFailure;

final _userIdProvider = Provider<String>((ref) => ref.watch(currentUserProvider)?.id ?? '');

/// Who the accounts belong to: a user in one workspace. A screen that is about to write remembers it, so that nothing
/// typed in one workspace is sent to another.
final accountsOwnerProvider = Provider<String>(
  (ref) => CapabilitiesLoader.owner(ref.watch(_userIdProvider), ref.watch(currentWorkspaceIdProvider)),
);

/// Loads `GET /accounts` for the current workspace and keeps it for every screen, picker and widget. The writes go
/// through here too, so the list follows each of them at once.
class AccountsLoader extends AsyncNotifier<Owned<AccountList>> {
  /// Which load is the latest: an older answer that comes in after it is not kept on the phone.
  int _load = 0;

  /// The refusal that was the API's last word to an owner. It stands until the API answers again: what was on the screen
  /// before it is not shown any more, also when the next try gets no answer.
  ({String owner, ApiFailure failure})? _refused;

  /// What is on the screen. After a failure `state` still holds the answer from before it.
  Owned<AccountList>? get _shown => _refused == null ? state.value : null;

  @override
  Future<Owned<AccountList>> build() async {
    final owner = ref.watch(accountsOwnerProvider);
    final userId = ref.watch(_userIdProvider);
    final workspaceId = ref.watch(currentWorkspaceIdProvider);
    // The workspace's own rate changes what the accounts come to. Not `watch`: they stay on the screen meanwhile.
    ref.listen(rateChangesProvider, (_, _) => ref.invalidateSelf());
    final load = ++_load;
    if (userId.isEmpty || workspaceId == null) return (owner: owner, value: const AccountList([]));
    final cache = ref.read(displayCacheProvider);
    final session = ref.read(sessionProvider.notifier);
    final cacheName = 'accounts.$workspaceId.$userId';
    try {
      final json = await ref.read(accountsApiProvider).listRaw();
      if (load == _load) {
        _refused = null;
        if (session.isUser(userId)) unawaited(cache.write(cacheName, json));
      }
      return (owner: owner, value: AccountsApi.parseList(json));
    } on ApiFailure catch (failure) {
      if (failure is ForbiddenFailure && load == _load) {
        _refused = (owner: owner, failure: failure);
        // No longer allowed to see them: nothing of them stays on the phone.
        if (session.isUser(userId)) unawaited(cache.write(cacheName, const {}));
      }
      if (!_mayShowLast(failure)) rethrow;
      if (_refused case (owner: final refused, failure: final refusal) when refused == owner) throw refusal;
      // What is on the screen is newer than what the phone kept: something may have been saved since.
      final last = _shown;
      if (last != null && last.owner == owner) {
        final AccountList(:all, :totals, :changed) = last.value;
        // The old total does not fit accounts that have changed.
        return (
          owner: owner,
          value: AccountList(all, totals: changed ? null : totals, fromCache: true, changed: changed),
        );
      }
      final cached = cache.read(cacheName);
      if (cached == null || cached.isEmpty) rethrow;
      return (owner: owner, value: AccountsApi.parseList(cached, fromCache: true));
    }
  }

  /// Loads again behind what is on the screen, for a screen or a sheet that opens: somebody else may have changed it.
  void refresh() {
    if (!state.isLoading) ref.invalidateSelf();
  }

  /// For other features, after a write that moved balances (a transaction was posted, a transfer deleted...): the
  /// accounts stay on the screen and load again. A load that is on its way does not count, it may be from before.
  void balancesChanged() {
    final now = _shown;
    if (now != null) {
      final AccountList(:all, :totals, :fromCache) = now.value;
      state = AsyncData((
        owner: now.owner,
        value: AccountList(all, totals: totals, fromCache: fromCache, changed: true),
      ));
    }
    ref.invalidateSelf();
  }

  /// `POST /accounts`. The new one goes to the end, where the API puts it. What it switched on for the workspace is in
  /// the capabilities, which load again.
  Future<({Account account, List<String> modulesEnabled})> create(Json body) => _write((api) async {
    final answer = await api.create(body);
    if (answer.modulesEnabled.isNotEmpty && ref.mounted) ref.invalidate(capabilitiesLoaderProvider);
    return answer;
  }, (list, answer) => [...list.where((a) => a.id != answer.account.id), answer.account]);

  Future<Account> save(String id, Json changes) => _write((api) => api.update(id, changes), _replaced);

  Future<Account> archive(String id) => _write((api) => api.archive(id), _replaced);

  Future<void> delete(String id) =>
      _write((api) => api.delete(id), (list, _) => list.where((a) => a.id != id).toList());

  static List<Account> _replaced(List<Account> list, Account saved) => [
    for (final account in list) account.id == saved.id ? saved : account,
  ];

  /// Sends a write, shows what it did at once ([shown]), and loads the list again for the totals. A failure also loads it
  /// again: a refusal means that the list on the screen is out of date, and a write whose answer was lost may have been
  /// done.
  Future<T> _write<T>(
    Future<T> Function(AccountsApi api) send,
    List<Account> Function(List<Account> list, T answer) shown,
  ) async {
    final owner = ref.read(accountsOwnerProvider);
    try {
      final answer = await send(ref.read(accountsApiProvider));
      if (ref.mounted) {
        final now = _shown;
        if (now != null && now.owner == owner) {
          final next = AccountList(shown(now.value.all, answer), totals: now.value.totals, changed: true);
          state = AsyncData((owner: owner, value: next));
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

final accountsLoaderProvider = AsyncNotifierProvider<AccountsLoader, Owned<AccountList>>(AccountsLoader.new);

/// The accounts of the current workspace: what every screen, picker and widget reads. Another workspace's are never
/// shown, and nothing after a 403. Writes go through [accountsLoaderProvider]; a feature that moves balances calls
/// `ref.read(accountsLoaderProvider.notifier).balancesChanged()`.
final accountsProvider = Provider<AsyncValue<AccountList>>((ref) {
  final loaded = ref.watch(accountsLoaderProvider);
  final last = loaded.value;
  final failed = loaded.hasError && !loaded.isLoading;
  // Also while it loads again after a refusal.
  final refused = loaded.error is ForbiddenFailure;
  if (last != null && last.owner == ref.watch(accountsOwnerProvider) && !refused) return AsyncData(last.value);
  return failed ? AsyncError(loaded.error!, loaded.stackTrace!) : const AsyncLoading();
});

/// Who can hold a custody. Without the right to see the members the user can only name themself.
final accountHoldersProvider = FutureProvider.autoDispose<List<AccountHolder>>((ref) async {
  ref.watch(accountsOwnerProvider);
  final user = ref.watch(currentUserProvider);
  if (!ref.watch(canProvider('tenancy.view'))) return [if (user != null) (id: user.id, name: user.name)];
  return ref.watch(accountsApiProvider).members();
});
