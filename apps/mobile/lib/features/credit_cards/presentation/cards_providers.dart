import 'dart:async';

import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../core/api/api_failure.dart';
import '../../../core/api/idempotency_key.dart';
import '../../../core/api/json.dart';
import '../../../core/session/session_providers.dart';
import '../../../core/storage/storage_providers.dart';
import '../../accounts/accounts_feature.dart' show AccountType, accountsLoaderProvider, accountsProvider;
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
import '../../scheduled/scheduled_feature.dart' show scheduledChangesProvider;
import '../../transactions/transactions_feature.dart' show Transaction, transactionChangesProvider;
import '../data/credit_cards_api.dart';
import '../domain/card.dart';

/// The writes on credit cards and on what stands on them. The state is the last one, and whatever shows a card listens.
class CardChanges extends WorkChanges<CreditCard> {
  CreditCardsApi get _api => ref.read(creditCardsApiProvider);

  Future<CreditCard> save(String id, Json settings) => write(
    () => _api.save(id, settings),
    saved: (card) => card,
    // What can be spent, the calendar and what is owed go by the card's days and its least payment.
    also: () => ref.read(scheduledChangesProvider.notifier).reload(),
  );

  /// Returns whether it waits for somebody's approval.
  Future<bool> record(String id, Json body, {required IdempotencyKey once}) => write(
    () => _api.record(id, body, once: once),
    // It is an expense like any other.
    also: () {
      ref.read(transactionChangesProvider.notifier).reload();
      ref.read(accountsLoaderProvider.notifier).balancesChanged();
    },
  );

  Future<void> addReward(String id, Json body, {required IdempotencyKey once}) =>
      write(() => _api.addReward(id, body, once: once));

  /// The card stays: only what stands on it is old.
  Future<void> removeReward(String id, String reward) => remove(null, () => _api.removeReward(id, reward));
}

final cardChangesProvider = NotifierProvider<CardChanges, WorkChange<CreditCard>?>(CardChanges.new);

/// What is used and what is to pay follow from the transactions, and what the bank keeps from the instalments. The name of
/// a card is the one of its account.
void _followOthers(Ref ref) {
  ref.listen(transactionChangesProvider, (_, _) => ref.invalidateSelf());
  ref.listen(scheduledChangesProvider, (_, _) => ref.invalidateSelf());
  ref.listen<String?>(
    accountsProvider.select(
      (accounts) => accounts.value?.all
          .where((account) => account.type == AccountType.creditCard)
          .map((a) => '${a.id} ${a.name} ${a.institution} ${a.lastFour} ${a.isPrivate} ${a.isArchived}')
          .join('\n'),
    ),
    (before, now) => before != null && now != null ? ref.invalidateSelf() : null,
    weak: true,
  );
}

// ---------------------------------------------------------------------------------------------------------------
// The cards

/// All the cards in use. The API has no pages of them.
class CardFeedLoader extends WorkFeedLoader<CreditCard> {
  @override
  void listen() {
    ref.listen(cardChangesProvider, (_, change) => follow(change));
    _followOthers(ref);
  }

  @override
  Future<Json> page(String? cursor) => ref.read(creditCardsApiProvider).cardsRaw();

  @override
  CreditCard parse(Json json) => CreditCard.fromJson(json);

  @override
  Json forPhone(Json json) => CreditCard.forPhone(json);

  @override
  String? get cacheName => 'credit_cards';

  @override
  bool get isOfOneWorkspace => false;

  @override
  String idOf(CreditCard item) => item.id;

  @override
  bool matches(CreditCard item) => !item.isArchived;
}

final cardFeedLoaderProvider = AsyncNotifierProvider.autoDispose<CardFeedLoader, Owned<WorkFeed<CreditCard>>>(
  CardFeedLoader.new,
);

final cardFeedProvider = Provider.autoDispose<AsyncValue<WorkFeed<CreditCard>>>(
  (ref) => onlyOf(ref.watch(cardFeedLoaderProvider), ref.watch(workOwnerProvider)),
);

/// One card, asked for by itself: one in the archive is in no list, and a form starts with what the API says now.
class CardLoader extends WorkRecordLoader<CreditCard> {
  CardLoader(this.id);

  final String id;

  @override
  bool get isOfOneWorkspace => true;

  @override
  void listen() {
    ref.listen(cardChangesProvider, (_, change) {
      if (change?.saved case final saved? when saved.id == id) put(change!.owner, saved);
      ref.invalidateSelf();
    });
    _followOthers(ref);
  }

  @override
  Future<CreditCard> fetch(bool Function() goOn) => ref.read(creditCardsApiProvider).card(id);
}

final cardLoaderProvider = AsyncNotifierProvider.autoDispose.family<CardLoader, Owned<Loaded<CreditCard>>, String>(
  CardLoader.new,
);

final cardProvider = Provider.autoDispose.family<AsyncValue<Loaded<CreditCard>>, String>(
  (ref, id) => onlyOf(ref.watch(cardLoaderProvider(id)), ref.watch(workOwnerProvider)),
);

/// The card [id] as its page shows it: the one of the list, and only what is not in there is asked for by itself.
final shownCardProvider = Provider.autoDispose.family<AsyncValue<Loaded<CreditCard>>, String>((ref, id) {
  final cards = ref.watch(cardFeedProvider);
  final feed = cards.value;
  final card = feed?.items.where((card) => card.id == id).firstOrNull;
  if (card != null) return AsyncData((value: card, stale: feed!.fromCache));
  if (feed != null) return ref.watch(cardProvider(id));
  return cards.hasError ? AsyncError(cards.error!, cards.stackTrace!) : const AsyncLoading();
});

// ---------------------------------------------------------------------------------------------------------------
// What stands on a card

abstract class _PartLoader<T> extends WorkFeedLoader<T> {
  @override
  void listen() {
    ref.listen(cardChangesProvider, (_, _) => ref.invalidateSelf());
    ref.listen(transactionChangesProvider, (_, _) => ref.invalidateSelf());
  }

  @override
  bool get isOfOneWorkspace => true;

  @override
  bool matches(T item) => true;
}

class StatementFeedLoader extends _PartLoader<CardStatement> {
  StatementFeedLoader(this.id);

  final String id;

  @override
  Future<Json> page(String? cursor) => ref.read(creditCardsApiProvider).statementsRaw(id, cursor: cursor);

  @override
  CardStatement parse(Json json) => CardStatement.fromJson(json);

  @override
  String idOf(CardStatement item) => item.id;
}

final statementFeedLoaderProvider = AsyncNotifierProvider.autoDispose
    .family<StatementFeedLoader, Owned<WorkFeed<CardStatement>>, String>(StatementFeedLoader.new);

final statementFeedProvider = Provider.autoDispose.family<AsyncValue<WorkFeed<CardStatement>>, String>(
  (ref, id) => onlyOf(ref.watch(statementFeedLoaderProvider(id)), ref.watch(workOwnerProvider)),
);

class RewardFeedLoader extends _PartLoader<CardReward> {
  RewardFeedLoader(this.id);

  final String id;

  @override
  Future<Json> page(String? cursor) => ref.read(creditCardsApiProvider).rewardsRaw(id, cursor: cursor);

  @override
  CardReward parse(Json json) => CardReward.fromJson(json);

  @override
  String idOf(CardReward item) => item.id;
}

final rewardFeedLoaderProvider = AsyncNotifierProvider.autoDispose
    .family<RewardFeedLoader, Owned<WorkFeed<CardReward>>, String>(RewardFeedLoader.new);

final rewardFeedProvider = Provider.autoDispose.family<AsyncValue<WorkFeed<CardReward>>, String>(
  (ref, id) => onlyOf(ref.watch(rewardFeedLoaderProvider(id)), ref.watch(workOwnerProvider)),
);

/// What went off the card [id] since the day [from].
typedef SpentQuery = ({String id, String from});

/// The newest of it. The rest is in the list of transactions.
class SpentFeedLoader extends _PartLoader<Transaction> {
  SpentFeedLoader(this.query);

  final SpentQuery query;

  @override
  Future<Json> page(String? cursor) => ref.read(creditCardsApiProvider).spentRaw(query.id, query.from);

  @override
  Transaction parse(Json json) => Transaction.fromJson(json);

  @override
  String idOf(Transaction item) => item.id;
}

final spentFeedLoaderProvider = AsyncNotifierProvider.autoDispose
    .family<SpentFeedLoader, Owned<WorkFeed<Transaction>>, SpentQuery>(SpentFeedLoader.new);

final spentFeedProvider = Provider.autoDispose.family<AsyncValue<WorkFeed<Transaction>>, SpentQuery>(
  (ref, query) => onlyOf(ref.watch(spentFeedLoaderProvider(query)), ref.watch(workOwnerProvider)),
);

/// What the bank has probably added to a card.
class SuggestionsLoader extends WorkRecordLoader<List<CardSuggestion>> {
  SuggestionsLoader(this.id);

  final String id;

  @override
  bool get isOfOneWorkspace => true;

  @override
  void listen() {
    ref.listen(cardChangesProvider, (_, _) => ref.invalidateSelf());
    ref.listen(transactionChangesProvider, (_, _) => ref.invalidateSelf());
  }

  @override
  Future<List<CardSuggestion>> fetch(bool Function() goOn) => ref.read(creditCardsApiProvider).suggestions(id);
}

final suggestionsLoaderProvider = AsyncNotifierProvider.autoDispose
    .family<SuggestionsLoader, Owned<Loaded<List<CardSuggestion>>>, String>(SuggestionsLoader.new);

final suggestionsProvider = Provider.autoDispose.family<AsyncValue<Loaded<List<CardSuggestion>>>, String>(
  (ref, id) => onlyOf(ref.watch(suggestionsLoaderProvider(id)), ref.watch(workOwnerProvider)),
);

/// What somebody said no to on the card [id]. The API has no place for a no, so the phone remembers it, for this user in
/// this workspace.
class RefusedSuggestions extends Notifier<List<String>> {
  RefusedSuggestions(this.id);

  final String id;

  String get _name =>
      'credit_cards.no.${ref.read(currentUserProvider)?.id}.${ref.read(currentWorkspaceIdProvider)}.$id';

  @override
  List<String> build() {
    ref.watch(workOwnerProvider);
    final kept = ref.read(keyValueStoreProvider).read(_name) ?? '';
    return kept.isEmpty ? const [] : kept.split(' ');
  }

  void add(String about) {
    // The last few are enough: older ones are not suggested any more.
    final all = [...state, about];
    state = all.sublist(all.length > 20 ? all.length - 20 : 0);
    unawaited(ref.read(keyValueStoreProvider).write(_name, state.join(' ')));
  }
}

final refusedSuggestionsProvider = NotifierProvider.autoDispose.family<RefusedSuggestions, List<String>, String>(
  RefusedSuggestions.new,
);

// ---------------------------------------------------------------------------------------------------------------
// The home page

/// The cards with something to pay, the first day first, and how many there are in all.
typedef CardsDue = ({List<CreditCard> cards, int count});

class CardsDueLoader extends HomeWidgetLoader {
  @override
  String get cacheName => 'credit_cards.home';

  @override
  void listen() {
    super.listen();
    ref.listen(cardChangesProvider, (_, _) => ref.invalidateSelf());
    _followOthers(ref);
  }

  @override
  Future<Json?> fetch() => ref.read(creditCardsApiProvider).widgetRaw();

  @override
  Json forPhone(Json json) => {
    'cards': asJsonList(json['cards']).map(CreditCard.forPhone).toList(),
    'count': json['count'],
  };
}

final cardsDueLoaderProvider = AsyncNotifierProvider.autoDispose<CardsDueLoader, Owned<Json?>>(CardsDueLoader.new);

/// Null when the API has no data for it.
final cardsDueProvider = Provider.autoDispose<AsyncValue<CardsDue?>>(
  (ref) => onlyOf(ref.watch(cardsDueLoaderProvider), ref.watch(workOwnerProvider)).whenData(
    (json) => json == null
        ? null
        : (cards: asJsonList(json['cards']).map(CreditCard.fromJson).toList(), count: asInt(json['count'])),
  ),
);

/// Whether [failure] says that what was asked about is not there any more.
bool isGoneSuggestion(ApiFailure failure) => failure is NotFoundFailure || failure.code == 'suggestion_gone';
