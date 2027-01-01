import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../core/api/idempotency_key.dart';
import '../../../core/api/json.dart';
import '../../../core/session/session_providers.dart';
import '../../accounts/accounts_feature.dart' show accountsLoaderProvider;
import '../../contacts/contacts_feature.dart' show contactsChangesProvider;
import '../../projects/projects_feature.dart'
    show
        HomeWidgetLoader,
        Loaded,
        WorkChange,
        WorkChanges,
        WorkFeed,
        WorkFeedLoader,
        WorkRecordLoader,
        onlyOf,
        workOwnerProvider;
import '../../transactions/transactions_feature.dart' show transactionChangesProvider;
import '../data/people_api.dart';
import '../domain/people.dart';

/// Money moved between people outside of the payments of a due: what is owed, the transactions and the balances of the
/// accounts are others now. For loans and shared costs alike.
void peopleMoneyMoved(Ref ref) {
  ref.read(contactsChangesProvider.notifier).reload();
  ref.read(transactionChangesProvider.notifier).reload();
  ref.read(accountsLoaderProvider.notifier).balancesChanged();
}

/// The writes on loans. The state is the last one. Who owes whom follows what is owed, whoever changed it, so the lists
/// listen to the dues and the transactions.
class LoansChanges extends WorkChanges<Loan> {
  PeopleApi get _api => ref.read(peopleApiProvider);

  static Loan _same(Loan loan) => loan;

  Future<Loan> create(Json body, {required IdempotencyKey once}) => write(
    () => _api.create(body, once: once),
    saved: _same,
    also: () => peopleMoneyMoved(ref),
  );

  Future<Loan> cancel(String id, {required IdempotencyKey once}) => write(
    () => _api.cancel(id, once: once),
    saved: _same,
    also: () => peopleMoneyMoved(ref),
  );
}

final loansChangesProvider = NotifierProvider<LoansChanges, WorkChange<Loan>?>(LoansChanges.new);

/// Loads again after everything that changes what somebody owes: a payment, a due, a shared cost, a transaction that was
/// cancelled, a contact with another name.
void _followDues(Ref ref, void Function() reload) => ref
  ..listen(contactsChangesProvider, (_, _) => reload())
  ..listen(transactionChangesProvider, (_, _) => reload());

typedef PeopleFeed = WorkFeed<PersonBalance>;

/// Who owes whom, the most first. The first page is kept on the phone for display.
class PeopleLoader extends WorkFeedLoader<PersonBalance> {
  @override
  void listen() => _followDues(ref, ref.invalidateSelf);

  @override
  Future<Json> page(String? cursor) => ref.read(peopleApiProvider).balancesRaw(cursor: cursor);

  @override
  PersonBalance parse(Json json) => PersonBalance.fromJson(json);

  @override
  Json forPhone(Json json) => json;

  @override
  String get cacheName => 'people';

  @override
  bool get isOfOneWorkspace => false;

  /// Somebody can come twice when a rate changes between two pages.
  @override
  String idOf(PersonBalance item) => item.person.id;

  @override
  bool matches(PersonBalance item) => true;
}

final peopleLoaderProvider = AsyncNotifierProvider.autoDispose<PeopleLoader, Owned<PeopleFeed>>(PeopleLoader.new);

/// Who owes whom in the current workspace. [peopleLoaderProvider] loads the next page.
final peopleProvider = Provider.autoDispose<AsyncValue<PeopleFeed>>(
  (ref) => onlyOf(ref.watch(peopleLoaderProvider), ref.watch(workOwnerProvider)),
);

/// One loan by its id. It stays in memory only.
class LoanLoader extends WorkRecordLoader<Loan> {
  LoanLoader(this.id);

  final String id;

  @override
  bool get isOfOneWorkspace => true;

  @override
  void listen() {
    ref.listen(loansChangesProvider, (_, change) {
      if (change?.saved case final saved? when saved.id == id) put(change!.owner, saved);
      ref.invalidateSelf();
    });
    _followDues(ref, ref.invalidateSelf);
  }

  @override
  Future<Loan> fetch(bool Function() goOn) => ref.read(peopleApiProvider).loan(id);

  /// Asks again and gives the new answer, or null when the API gave none.
  Future<Loan?> look() async => await refresh() ? shown?.value.value : null;
}

final loanLoaderProvider = AsyncNotifierProvider.autoDispose.family<LoanLoader, Owned<Loaded<Loan>>, String>(
  LoanLoader.new,
);

final loanProvider = Provider.autoDispose.family<AsyncValue<Loaded<Loan>>, String>(
  (ref, id) => onlyOf(ref.watch(loanLoaderProvider(id)), ref.watch(workOwnerProvider)),
);

/// The widget `people_balances`: the people with the most open, both ways.
class PeopleWidgetLoader extends HomeWidgetLoader {
  @override
  String get cacheName => 'people.home';

  @override
  void listen() {
    super.listen();
    _followDues(ref, ref.invalidateSelf);
  }

  @override
  Future<Json?> fetch() => ref.read(peopleApiProvider).widgetRaw();

  @override
  Json forPhone(Json json) => {'data': json['data']};
}

final peopleWidgetLoaderProvider = AsyncNotifierProvider.autoDispose<PeopleWidgetLoader, Owned<Json?>>(
  PeopleWidgetLoader.new,
);

/// Loading, failed, null when the API has no data for it, or the people.
final peopleWidgetProvider = Provider.autoDispose<AsyncValue<List<PersonBalance>?>>(
  (ref) => onlyOf(
    ref.watch(peopleWidgetLoaderProvider),
    ref.watch(workOwnerProvider),
  ).whenData((json) => json == null ? null : asJsonList(json['data']).map(PersonBalance.fromJson).toList()),
);

/// Whether the member may see who owes whom.
final seesPeopleProvider = Provider<bool>(
  (ref) => ref.watch(canProvider('people_ledger.view')) && ref.watch(canProvider('dues.view')),
);

/// Whether the member may record a loan. Without `contacts.view` nobody could be chosen for it.
final mayLendProvider = Provider<bool>(
  (ref) => const ['people_ledger.create', 'dues.create', 'contacts.view'].every((it) => ref.watch(canProvider(it))),
);
