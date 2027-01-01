import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../core/api/idempotency_key.dart';
import '../../../core/api/json.dart';
import '../../../core/session/session_providers.dart' show Owned;
import '../../accounts/accounts_feature.dart' show accountsLoaderProvider;
import '../../holdings/holdings_feature.dart' show AnswerLoader, answerOf, followWorth;
import '../../projects/projects_feature.dart'
    show Loaded, WorkChange, WorkChanges, WorkFeed, WorkFeedLoader, onlyOf, workOwnerProvider;
import '../../transactions/transactions_feature.dart' show transactionChangesProvider;
import '../data/zakat_api.dart';
import '../domain/zakat.dart';

/// The writes on somebody's own zakat. Whatever shows some of it listens to them.
class ZakatChanges extends WorkChanges<ZakatCalculation> {
  ZakatApi get _api => ref.read(zakatApiProvider);

  Future<void> saveProfile(Json changes) => write(() => _api.saveProfile(changes));

  /// Keeps the figures of today, so that something can be paid of them.
  Future<ZakatCalculation> calculate({required IdempotencyKey once}) => write(() => _api.calculate(once: once));

  /// A payment is an expense: the money left an account.
  Future<ZakatCalculation> pay(String id, Json body, {required IdempotencyKey once}) => write(
    () => _api.pay(id, body, once: once),
    also: () {
      ref.read(transactionChangesProvider.notifier).reload();
      ref.read(accountsLoaderProvider.notifier).balancesChanged();
    },
  );
}

final zakatChangesProvider = NotifierProvider<ZakatChanges, WorkChange<ZakatCalculation>?>(ZakatChanges.new);

/// Loads it again after a write on zakat and after everything that changes what somebody has: another number counts then.
void _follow(Ref ref) {
  ref.listen(zakatChangesProvider, (_, _) => ref.invalidateSelf());
  followWorth(ref);
}

class ZakatLoader extends AnswerLoader {
  @override
  String get cacheName => 'zakat';

  @override
  void listen() => _follow(ref);

  @override
  Future<Json> fetch() => ref.read(zakatApiProvider).estimateRaw();
}

final zakatLoaderProvider = AsyncNotifierProvider.autoDispose<ZakatLoader, Owned<Loaded<Json>>>(ZakatLoader.new);

final zakatProvider = Provider.autoDispose<AsyncValue<Loaded<ZakatEstimate>>>(
  (ref) => answerOf(ref, ref.watch(zakatLoaderProvider), ZakatEstimate.fromJson),
);

/// What counts, with the choices. It is changed from what the API says now, so it is not kept on the phone.
class ZakatProfileLoader extends AnswerLoader {
  @override
  void listen() => _follow(ref);

  @override
  Future<Json> fetch() => ref.read(zakatApiProvider).profileRaw();
}

final zakatProfileLoaderProvider = AsyncNotifierProvider.autoDispose<ZakatProfileLoader, Owned<Loaded<Json>>>(
  ZakatProfileLoader.new,
);

final zakatProfileProvider = Provider.autoDispose<AsyncValue<Loaded<ZakatProfile>>>(
  (ref) => answerOf(ref, ref.watch(zakatProfileLoaderProvider), ZakatProfile.fromJson),
);

/// The years, the latest first.
class ZakatYearsLoader extends WorkFeedLoader<ZakatCalculation> {
  @override
  void listen() => ref
    ..listen(zakatChangesProvider, (_, _) => ref.invalidateSelf())
    // A payment that is cancelled is not paid any more.
    ..listen(transactionChangesProvider, (_, _) => ref.invalidateSelf());

  @override
  Future<Json> page(String? cursor) => ref.read(zakatApiProvider).calculationsRaw(cursor: cursor);

  @override
  ZakatCalculation parse(Json json) => ZakatCalculation.fromJson(json);

  @override
  bool get isOfOneWorkspace => false;

  @override
  String idOf(ZakatCalculation item) => item.id;

  @override
  bool matches(ZakatCalculation item) => true;
}

final zakatYearsLoaderProvider = AsyncNotifierProvider.autoDispose<ZakatYearsLoader, Owned<WorkFeed<ZakatCalculation>>>(
  ZakatYearsLoader.new,
);

final zakatYearsProvider = Provider.autoDispose<AsyncValue<WorkFeed<ZakatCalculation>>>(
  (ref) => onlyOf(ref.watch(zakatYearsLoaderProvider), ref.watch(workOwnerProvider)),
);
