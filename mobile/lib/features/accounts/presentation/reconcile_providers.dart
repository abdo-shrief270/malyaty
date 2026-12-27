import 'dart:async';

import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../core/api/api_failure.dart';
import '../../../core/api/idempotency_key.dart';
import '../../../core/api/json.dart';
import '../../transactions/transactions_feature.dart' show transactionChangesProvider;
import '../data/accounts_api.dart';
import '../domain/reconciliation.dart';
import 'accounts_providers.dart';

/// For a question about one workspace after a switch to another: it is not asked there. Its screen closes.
Future<T> _never<T>() => Completer<T>().future;

/// Compares the balance of the account [accountId] with the real one (`POST /accounts/{id}/reconcile`). What shows the
/// account, its transactions and its earlier checks loads again afterwards: also after a refusal, because the screen was
/// out of date then, and when no answer came, because it may have been done.
Future<Reconciliation> reconcile(
  ProviderContainer container,
  String accountId,
  Json body, {
  required IdempotencyKey once,
}) async {
  void changed() {
    container.read(accountsLoaderProvider.notifier).balancesChanged();
    container.read(transactionChangesProvider.notifier).reload();
  }

  try {
    final answer = await container.read(accountsApiProvider).reconcile(accountId, body, once: once);
    changed();
    return answer;
  } on ApiFailure catch (failure) {
    // Refused for what was typed: nothing is different.
    final nothingNew =
        failure is ValidationFailure || failure is RateLimitedFailure || failure is UnauthenticatedFailure;
    if (!nothingNew) changed();
    rethrow;
  }
}

class _BalanceOnDayLoader extends AsyncNotifier<BalanceOnDay> {
  _BalanceOnDayLoader(this.question);

  final ({String accountId, String? on}) question;

  /// The workspace the account is in.
  String? _owner;

  @override
  Future<BalanceOnDay> build() {
    final owner = ref.watch(accountsOwnerProvider);
    if (owner != (_owner ??= owner)) return _never();
    ref.listen(transactionChangesProvider, (_, _) => ref.invalidateSelf());
    return ref.read(accountsApiProvider).balanceOn(question.accountId, question.on);
  }
}

/// What the app has in an account at the end of a day, and whether a correction still waits. It follows every write on
/// transactions. Without a day it is today of the workspace.
final balanceOnDayProvider = AsyncNotifierProvider.autoDispose
    .family<_BalanceOnDayLoader, BalanceOnDay, ({String accountId, String? on})>(_BalanceOnDayLoader.new);

/// The earlier checks of an account that are loaded so far.
class Checks {
  const Checks(this.items, {this.nextCursor, this.loadingMore = false, this.moreError, this.stale = false});

  final List<Reconciliation> items;

  /// Null on the last page.
  final String? nextCursor;
  final bool loadingMore;

  /// Why the next page did not come. What is there stays on the screen.
  final Object? moreError;

  /// An earlier answer, shown because the API could not be reached.
  final bool stale;
}

/// The earlier checks of an account, a page at a time. A correction that was cancelled or approved shows here too, so it
/// follows every write on transactions.
class ChecksLoader extends AsyncNotifier<Checks> {
  ChecksLoader(this.accountId);

  final String accountId;
  String? _owner;

  /// How many pages are on the screen: loading again after a change brings as many.
  int _pages = 1;

  /// The API's last word was a refusal. What was there before it is not shown any more.
  bool _refused = false;

  @override
  Future<Checks> build() async {
    final owner = ref.watch(accountsOwnerProvider);
    if (owner != (_owner ??= owner)) return _never();
    ref.listen(transactionChangesProvider, (_, _) => ref.invalidateSelf());
    final api = ref.read(accountsApiProvider);
    try {
      var page = await api.reconciliations(accountId);
      var items = page.items;
      for (var loaded = 1; loaded < _pages && page.nextCursor != null; loaded++) {
        // Another workspace in the meantime: nothing is asked there for this list.
        if (!ref.mounted || ref.read(accountsOwnerProvider) != owner) break;
        page = await api.reconciliations(accountId, cursor: page.nextCursor);
        items = _with(items, page.items);
      }
      _refused = false;
      return Checks(items, nextCursor: page.nextCursor);
    } on ApiFailure catch (failure) {
      if (failure is ForbiddenFailure || failure is NotFoundFailure) _refused = true;
      final last = state.value;
      if (_refused || last == null || !isAnswerLost(failure)) rethrow;
      return Checks(last.items, nextCursor: last.nextCursor, stale: true);
    }
  }

  /// [items] with the ones of the next page. One that moved between two requests is not shown twice.
  static List<Reconciliation> _with(List<Reconciliation> items, List<Reconciliation> next) {
    final known = {for (final item in items) item.id};
    return [...items, ...next.where((item) => !known.contains(item.id))];
  }

  Future<void> loadMore() async {
    final now = state.value;
    if (now == null || now.nextCursor == null || now.loadingMore || state.isLoading) return;
    final loading = Checks(now.items, nextCursor: now.nextCursor, loadingMore: true, stale: now.stale);
    state = AsyncData(loading);
    Checks after;
    try {
      final page = await ref.read(accountsApiProvider).reconciliations(accountId, cursor: now.nextCursor);
      after = Checks(_with(now.items, page.items), nextCursor: page.nextCursor, stale: now.stale);
    } on ApiFailure catch (failure) {
      after = Checks(now.items, nextCursor: now.nextCursor, moreError: failure, stale: now.stale);
    }
    // Loaded again in the meantime: this page belongs to a list that is gone.
    if (!ref.mounted || state.isLoading || !identical(state.value, loading)) return;
    if (after.moreError == null) _pages++;
    state = AsyncData(after);
  }
}

final checksLoaderProvider = AsyncNotifierProvider.autoDispose.family<ChecksLoader, Checks, String>(ChecksLoader.new);
