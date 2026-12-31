import 'dart:async';

import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../app/locale_controller.dart';
import '../../../core/api/api_failure.dart';
import '../../../core/money/money_formatter.dart';
import '../../../core/session/session_providers.dart';
import '../../../core/storage/display_cache.dart';
import '../data/currency_api.dart';
import '../domain/currency.dart';
import '../domain/rate.dart';

/// Whether the last answer may stand in for [failure]: only when the API gave none. A refusal is shown as one.
bool _mayShowLast(ApiFailure failure) =>
    failure is NetworkFailure || failure is ServerFailure || failure is RateLimitedFailure;

final _userIdProvider = Provider<String>((ref) => ref.watch(currentUserProvider)?.id ?? '');

/// Who the rates belong to: a user in one workspace.
final _ownerProvider = Provider<String>(
  (ref) => CapabilitiesLoader.owner(ref.watch(_userIdProvider), ref.watch(currentWorkspaceIdProvider)),
);

// ---------------------------------------------------------------------------------------------------------------
// Currencies

/// `GET /currencies` in the app's language: the same in every workspace, and there while the module is off. Loaded
/// once, when something first asks for it.
class CurrenciesLoader extends AsyncNotifier<CurrencyList> {
  @override
  Future<CurrencyList> build() async {
    final userId = ref.watch(_userIdProvider);
    final language = ref.watch(languageCodeProvider);
    if (userId.isEmpty) return const CurrencyList([]);
    final cache = ref.read(displayCacheProvider);
    final session = ref.read(sessionProvider.notifier);
    final cacheName = 'currencies.$language';
    CurrencyList list;
    try {
      final json = await ref.read(currencyApiProvider).currenciesRaw();
      if (session.isUser(userId)) unawaited(cache.write(cacheName, json));
      list = CurrencyList(CurrencyApi.parseCurrencies(json));
    } on ApiFailure catch (failure) {
      final cached = _mayShowLast(failure) ? cache.read(cacheName) : null;
      if (cached == null) rethrow;
      list = CurrencyList(CurrencyApi.parseCurrencies(cached), fromCache: true);
    }
    if (ref.mounted) _teachFormatter(list);
    return list;
  }

  /// `MoneyText` learns the decimals of a currency the app does not know, or knows wrongly.
  void _teachFormatter(CurrencyList list) {
    final formatter = ref.read(moneyFormatterProvider);
    final news = {
      for (final currency in list.all)
        if (formatter.exponentOf(currency.code) != currency.minorUnit) currency.code: currency.minorUnit,
    };
    if (news.isNotEmpty) ref.read(currencyExponentsProvider.notifier).learn(news);
  }

  /// For a screen or a sheet that opens after the list could not be fetched.
  void retryIfNeeded() {
    if (!state.isLoading && (state.hasError || (state.value?.fromCache ?? false))) ref.invalidateSelf();
  }
}

/// Every currency an amount can be in. Forms read `ref.watch(currenciesProvider).value?.find('KWD')`.
final currenciesProvider = AsyncNotifierProvider<CurrenciesLoader, CurrencyList>(CurrenciesLoader.new);

// ---------------------------------------------------------------------------------------------------------------
// Rates

/// What a write did to the rates of the day [on]: [rate] is the one that counts now for [foreign], null when that one
/// has to be asked for again.
class RateChange {
  const RateChange({required this.owner, required this.on, required this.foreign, this.rate});

  final String owner;
  final String on;
  final String foreign;
  final CurrencyRate? rate;
}

/// The writes on the workspace's own rates. The state is the last one: whatever shows converted amounts listens to it
/// to load again.
class RateChanges extends Notifier<RateChange?> {
  @override
  RateChange? build() => null;

  /// Sets the workspace's own rate for the day [on]: one [base] costs [rate] of [quote], a plain decimal string.
  /// [foreign] is the one of the two that is not the workspace's base currency.
  Future<void> set({
    required String on,
    required String foreign,
    required String base,
    required String quote,
    required String rate,
  }) => _write(on, foreign, (api) async {
    final now = await api.override(on: on, base: base, quote: quote, rate: rate);
    return now == null || now.base == foreign ? now : now.flipped;
  });

  /// The daily rate counts again for that day.
  Future<void> remove({required String on, required String foreign, required String base}) =>
      _write(on, foreign, (api) async {
        await api.removeOverride(on: on, base: foreign, quote: base);
        return null;
      });

  Future<void> _write(String on, String foreign, Future<CurrencyRate?> Function(CurrencyApi api) send) async {
    final owner = ref.read(_ownerProvider);
    void changed([CurrencyRate? rate]) {
      if (ref.mounted) state = RateChange(owner: owner, on: on, foreign: foreign, rate: rate);
    }

    try {
      changed(await send(ref.read(currencyApiProvider)));
    } on ApiFailure catch (failure) {
      // Somebody else removed it, switched the module off or took the right away: what is on the screen is old.
      if (failure is NotFoundFailure || failure is ForbiddenFailure) changed();
      rethrow;
    }
  }
}

final rateChangesProvider = NotifierProvider<RateChanges, RateChange?>(RateChanges.new);

/// `GET /exchange-rates` for one day ([day] null for today in the workspace). Today's last answer is kept for display.
class RatesLoader extends AsyncNotifier<Owned<DayRates>> {
  RatesLoader(this.day);

  final String? day;

  /// Which load is the latest: an older answer that comes in after it says nothing.
  int _load = 0;

  /// The refusal that was the API's last word to an owner. It stands until the API answers again: what was on the screen
  /// before it is not shown any more, also when the next try gets no answer.
  ({String owner, ApiFailure failure})? _refused;

  /// What is on the screen. After a failure `state` still holds the answer from before it.
  Owned<DayRates>? get _shown => _refused == null ? state.value : null;

  @override
  Future<Owned<DayRates>> build() async {
    final owner = ref.watch(_ownerProvider);
    final userId = ref.watch(_userIdProvider);
    final workspaceId = ref.watch(currentWorkspaceIdProvider);
    // Not `watch`: the rates stay on the screen while they load again.
    ref.listen(rateChangesProvider, (_, change) => _follow(change));
    final load = ++_load;
    if (userId.isEmpty || workspaceId == null) {
      return (owner: owner, value: const DayRates(on: '', baseCurrency: '', rates: []));
    }
    final cache = ref.read(displayCacheProvider);
    final session = ref.read(sessionProvider.notifier);
    final cacheName = 'exchange_rates.$workspaceId';
    try {
      final json = await ref.read(currencyApiProvider).ratesRaw(day);
      if (load == _load) _refused = null;
      if (day == null && session.isUser(userId)) unawaited(cache.write(cacheName, json));
      return (owner: owner, value: DayRates.fromJson(json));
    } on ApiFailure catch (failure) {
      if (failure is ForbiddenFailure) {
        if (load == _load) _refused = (owner: owner, failure: failure);
        // No longer allowed to see them: nothing of them stays on the phone.
        if (session.isUser(userId)) unawaited(cache.write(cacheName, const {}));
      }
      if (!_mayShowLast(failure)) rethrow;
      if (_refused case (owner: final refused, failure: final refusal) when refused == owner) throw refusal;
      // What is on the screen is newer than what the phone kept: a rate may have been set since.
      final last = _shown;
      if (last != null && last.owner == owner) return (owner: owner, value: last.value.asLast());
      final cached = day == null ? cache.read(cacheName) : null;
      if (cached == null || cached.isEmpty) rethrow;
      return (owner: owner, value: DayRates.fromJson(cached, fromCache: true));
    }
  }

  /// Shows a write at once and loads the day again behind it.
  void _follow(RateChange? change) {
    final now = _shown;
    if (change == null || now == null || now.owner != change.owner || now.value.on != change.on) return;
    state = AsyncData((owner: now.owner, value: now.value.withRate(change.foreign, change.rate)));
    ref.invalidateSelf();
  }
}

final ratesLoaderProvider = AsyncNotifierProvider.autoDispose.family<RatesLoader, Owned<DayRates>, String?>(
  RatesLoader.new,
);

/// The rates of a day for the current workspace: a `YYYY-MM-DD` up to today, or null for today. Another workspace's
/// are never shown.
final ratesProvider = Provider.autoDispose.family<AsyncValue<DayRates>, String?>((ref, day) {
  final loaded = ref.watch(ratesLoaderProvider(day));
  final last = loaded.value;
  final failed = loaded.hasError && !loaded.isLoading;
  // Also while it loads again after a refusal.
  final refused = loaded.error is ForbiddenFailure;
  if (last != null && last.owner == ref.watch(_ownerProvider) && !refused) return AsyncData(last.value);
  return failed ? AsyncError(loaded.error!, loaded.stackTrace!) : const AsyncLoading();
});

/// The first day the API has rates for.
const firstRateDay = '2000-01-01';

/// One unit of `from` in `to` on a day (`YYYY-MM-DD`, null for today in the workspace).
typedef RateQuestion = ({String from, String to, String? on});

/// The rate between two currencies on a day, with its source and its own day ([CurrencyRate.rateOn]), for the form of
/// an amount in another currency. For showing: the API converts, with more digits than a rate has.
///
/// The value is null when nobody knows a rate; the user then has to type one. That is also so for two foreign
/// currencies when the workspace set its own rate for one of them, because that rate counts for its own pair only. A
/// day after today gets today's rate, as the API uses it. The error is a `ForbiddenFailure` while the module is off
/// (`module_disabled`) or without `multi_currency.view`.
final exchangeRateProvider = Provider.autoDispose.family<AsyncValue<CurrencyRate?>, RateQuestion>((ref, question) {
  final (:from, :to, :on) = question;
  if (from == to) return AsyncData(CurrencyRate.same(from, on ?? ''));
  var rates = ref.watch(ratesProvider(on));
  final error = rates.error;
  if (error is ValidationFailure && error.first('on') != null && on != null && on.compareTo(firstRateDay) >= 0) {
    rates = ref.watch(ratesProvider(null));
  }
  return switch (rates) {
    AsyncData(:final value) => AsyncData(value.between(from, to)),
    AsyncError(:final error, :final stackTrace) => AsyncError(error, stackTrace),
    _ => const AsyncLoading(),
  };
});
