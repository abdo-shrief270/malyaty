import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../core/api/idempotency_key.dart';
import '../../../core/api/json.dart';
import '../../../core/session/session_providers.dart';
import '../../contacts/contacts_feature.dart' show contactsChangesProvider;
import '../../people_ledger/people_ledger_feature.dart' show peopleMoneyMoved;
import '../../projects/projects_feature.dart'
    show Loaded, WorkChange, WorkChanges, WorkFeed, WorkFeedLoader, WorkRecordLoader, onlyOf, workOwnerProvider;
import '../../transactions/transactions_feature.dart' show transactionChangesProvider;
import '../data/splits_api.dart';
import '../domain/shared_expense.dart';

/// The writes on shared costs. The state is the last one. What is owed, the transactions and the balances follow.
class SplitsChanges extends WorkChanges<SharedExpense> {
  SplitsApi get _api => ref.read(splitsApiProvider);

  static SharedExpense _same(SharedExpense split) => split;

  void _others() => peopleMoneyMoved(ref);

  Future<SharedExpense> create(Json body, {required IdempotencyKey once}) => write(
    () => _api.create(body, once: once),
    saved: _same,
    also: _others,
  );

  Future<SharedExpense> save(String id, Json changes) =>
      write(() => _api.update(id, changes), saved: _same, also: _others);

  /// Nobody owes a part of it any more. That it was gone already is what was wanted, unless its expense was to go too.
  Future<void> delete(String id, {required bool withExpense}) => withExpense
      ? write(() => _api.delete(id, withExpense: true), goneId: id, also: _others)
      : remove(id, () => _api.delete(id, withExpense: false), also: _others);
}

final splitsChangesProvider = NotifierProvider<SplitsChanges, WorkChange<SharedExpense>?>(SplitsChanges.new);

/// Loads again after a payment of somebody's part, a contact with another name, and a change of the expense.
void _followOthers(Ref ref, void Function() reload) => ref
  ..listen(contactsChangesProvider, (_, _) => reload())
  ..listen(transactionChangesProvider, (_, _) => reload());

typedef SplitFeed = WorkFeed<SharedExpense>;

/// The costs that were split, the newest first. The first page of all of them is kept on the phone for display.
class SplitFeedLoader extends WorkFeedLoader<SharedExpense> {
  SplitFeedLoader(this.show);

  final SplitShow show;

  @override
  void listen() {
    ref.listen(splitsChangesProvider, (_, change) => follow(change));
    _followOthers(ref, ref.invalidateSelf);
  }

  @override
  Future<Json> page(String? cursor) => ref.read(splitsApiProvider).splitsRaw(show, cursor: cursor);

  @override
  SharedExpense parse(Json json) => SharedExpense.fromJson(json);

  @override
  Json forPhone(Json json) => json;

  @override
  String? get cacheName => show == SplitShow.all ? 'splits' : null;

  @override
  bool get isOfOneWorkspace => false;

  @override
  String idOf(SharedExpense item) => item.id;

  @override
  bool matches(SharedExpense item) => show.matches(item);

  /// The newest day first, and the newest of a day first.
  @override
  List<SharedExpense> placed(List<SharedExpense> items, SharedExpense item, int at) {
    final place = at >= 0 ? at : items.indexWhere((other) => other.day.compareTo(item.day) <= 0);
    return [...items]..insert(place < 0 ? items.length : place, item);
  }
}

final splitFeedLoaderProvider = AsyncNotifierProvider.autoDispose.family<SplitFeedLoader, Owned<SplitFeed>, SplitShow>(
  SplitFeedLoader.new,
);

/// The shared costs of the current workspace. [splitFeedLoaderProvider] loads the next page.
final splitFeedProvider = Provider.autoDispose.family<AsyncValue<SplitFeed>, SplitShow>(
  (ref, show) => onlyOf(ref.watch(splitFeedLoaderProvider(show)), ref.watch(workOwnerProvider)),
);

/// One shared cost by its id. It stays in memory only.
class SplitLoader extends WorkRecordLoader<SharedExpense> {
  SplitLoader(this.id);

  final String id;

  /// Taken away: there is nothing left to ask for, and its screen closes by itself.
  bool _isGone = false;

  @override
  bool get isOfOneWorkspace => true;

  void _reload() {
    if (!_isGone) ref.invalidateSelf();
  }

  @override
  void listen() {
    ref.listen(splitsChangesProvider, (_, change) {
      if (change?.goneId == id) _isGone = true;
      if (change?.saved case final saved? when saved.id == id) put(change!.owner, saved);
      _reload();
    });
    _followOthers(ref, _reload);
  }

  @override
  Future<SharedExpense> fetch(bool Function() goOn) => ref.read(splitsApiProvider).split(id);

  /// Asks again and gives the new answer, or null when the API gave none.
  Future<SharedExpense?> look() async => await refresh() ? shown?.value.value : null;
}

final splitLoaderProvider = AsyncNotifierProvider.autoDispose.family<SplitLoader, Owned<Loaded<SharedExpense>>, String>(
  SplitLoader.new,
);

final splitProvider = Provider.autoDispose.family<AsyncValue<Loaded<SharedExpense>>, String>(
  (ref, id) => onlyOf(ref.watch(splitLoaderProvider(id)), ref.watch(workOwnerProvider)),
);

/// Whether the member may see shared costs: each stands on an expense, and on what others owe of it.
final seesSplitsProvider = Provider<bool>(
  (ref) => const ['shared_expenses.view', 'transactions.view', 'dues.view'].every((it) => ref.watch(canProvider(it))),
);

/// Whether the member may split an expense that is recorded.
final maySplitEntryProvider = Provider<bool>(
  (ref) => const ['shared_expenses.create', 'dues.create', 'contacts.view'].every((it) => ref.watch(canProvider(it))),
);
