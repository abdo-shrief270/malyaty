import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../core/api/api_failure.dart';
import '../../../core/api/idempotency_key.dart';
import '../../../core/api/json.dart';
import '../../../core/session/session_providers.dart';
import '../../accounts/accounts_feature.dart' show accountsProvider;
import '../../contacts/contacts_feature.dart' show contactsChangesProvider;
import '../../currency/currency_feature.dart' show rateChangesProvider;
import '../../goals/goals_feature.dart' show goalChangesProvider;
import '../../projects/projects_feature.dart'
    show Loaded, WorkChange, WorkChanges, WorkRecordLoader, onlyOf, workOwnerProvider;
import '../../scheduled/scheduled_feature.dart' show scheduledChangesProvider;
import '../../transactions/transactions_feature.dart' show transactionChangesProvider;
import '../data/forecast_api.dart';
import '../domain/forecast.dart';
import '../domain/scenario.dart';

/// Whether the member may see numbers that stand on the balances.
final canSeeAheadProvider = Provider<bool>(
  (ref) => ref.watch(canProvider('forecast.view')) && ref.watch(canProvider('accounts.view')),
);

/// Whether the member may see what they tried. Each answer is a forecast, so it takes what that takes.
final canSeeScenariosProvider = Provider<bool>(
  (ref) => ref.watch(canProvider('planning.view')) && ref.watch(canSeeAheadProvider),
);

/// Loads again what stands on the balances and on all that is planned: after every write on one of them, and when the
/// home page is pulled down or the app comes back.
void followMoney(Ref ref, void Function() reload) {
  ref
    ..listen(transactionChangesProvider, (_, _) => reload())
    ..listen(scheduledChangesProvider, (_, _) => reload())
    ..listen(contactsChangesProvider, (_, _) => reload())
    ..listen(goalChangesProvider, (_, _) => reload())
    // Balances in other currencies are added with their rates, and left out without one.
    ..listen(rateChangesProvider, (_, _) => reload())
    ..listen(
      accountsProvider.select(
        (accounts) => accounts.value?.inUse
            .map((account) => '${account.id} ${account.balance.amount} ${account.inSafeToSpend}')
            .join(' '),
      ),
      (before, now) {
        if (before != null && now != null) reload();
      },
    )
    ..listen(capabilitiesProvider, (before, now) {
      if (before?.value != null && now.value != null && !identical(before!.value, now.value)) reload();
    });
}

/// An answer whose last one the phone keeps for display.
abstract class KeptLoader<T> extends WorkRecordLoader<T> {
  Future<Json> raw();

  /// Throws a [FormatException] for something that is no such answer.
  T parse(Json json);

  @override
  String? get cacheName;

  @override
  bool get isOfOneWorkspace => false;

  T _read(Json json) {
    try {
      return parse(json);
    } on FormatException {
      throw const ServerFailure(code: 'unexpected_response');
    }
  }

  @override
  Future<T> fetch(bool Function() goOn) async => _read(await raw());

  @override
  Future<Loaded<T>> ask(bool Function() goOn, void Function(Json json) keep) async {
    final json = await raw();
    final value = _read(json);
    keep(json);
    return (value: value, stale: false);
  }

  @override
  Loaded<T> cached(Json json) => (value: parse(json), stale: true);
}

// ---------------------------------------------------------------------------------------------------------------
// What counts

/// The writes on what counts. Every number here listens to them.
class SettingsChanges extends WorkChanges<ForecastSettings> {
  Future<ForecastSettings> save(Json body) =>
      write(() => ref.read(forecastApiProvider).saveSettings(body), saved: (settings) => settings);
}

final settingsChangesProvider = NotifierProvider<SettingsChanges, WorkChange<ForecastSettings>?>(SettingsChanges.new);

class SettingsLoader extends KeptLoader<ForecastSettings> {
  @override
  String get cacheName => 'forecast.settings';

  @override
  void listen() => ref.listen(settingsChangesProvider, (_, change) {
    if (change?.saved case final saved?) put(change!.owner, saved);
    ref.invalidateSelf();
  });

  @override
  Future<Json> raw() => ref.read(forecastApiProvider).settingsRaw();

  @override
  ForecastSettings parse(Json json) => ForecastSettings.fromJson(asJson(json['data']));
}

final settingsLoaderProvider = AsyncNotifierProvider.autoDispose<SettingsLoader, Owned<Loaded<ForecastSettings>>>(
  SettingsLoader.new,
);

final settingsProvider = Provider.autoDispose<AsyncValue<Loaded<ForecastSettings>>>(
  (ref) => onlyOf(ref.watch(settingsLoaderProvider), ref.watch(workOwnerProvider)),
);

// ---------------------------------------------------------------------------------------------------------------
// The numbers

class SafeLoader extends KeptLoader<SafeToSpend> {
  @override
  String get cacheName => 'safe_to_spend';

  @override
  void listen() {
    followMoney(ref, ref.invalidateSelf);
    ref.listen(settingsChangesProvider, (_, _) => ref.invalidateSelf());
  }

  @override
  Future<Json> raw() => ref.read(forecastApiProvider).safeRaw();

  @override
  SafeToSpend parse(Json json) => SafeToSpend.fromJson(asJson(json['data']));
}

/// What can be spent, asked for once for everything that shows it.
final safeLoaderProvider = AsyncNotifierProvider.autoDispose<SafeLoader, Owned<Loaded<SafeToSpend>>>(SafeLoader.new);

final safeProvider = Provider.autoDispose<AsyncValue<Loaded<SafeToSpend>>>(
  (ref) => onlyOf(ref.watch(safeLoaderProvider), ref.watch(workOwnerProvider)),
);

class ForecastLoader extends KeptLoader<Forecast> {
  ForecastLoader(this.months);

  final int months;

  @override
  String get cacheName => 'forecast.$months';

  @override
  void listen() {
    followMoney(ref, ref.invalidateSelf);
    ref.listen(settingsChangesProvider, (_, _) => ref.invalidateSelf());
  }

  @override
  Future<Json> raw() => ref.read(forecastApiProvider).forecastRaw(months);

  @override
  Forecast parse(Json json) => Forecast.fromJson(asJson(json['data']));
}

final forecastLoaderProvider = AsyncNotifierProvider.autoDispose.family<ForecastLoader, Owned<Loaded<Forecast>>, int>(
  ForecastLoader.new,
);

/// The balance day by day for so many months.
final forecastProvider = Provider.autoDispose.family<AsyncValue<Loaded<Forecast>>, int>(
  (ref, months) => onlyOf(ref.watch(forecastLoaderProvider(months)), ref.watch(workOwnerProvider)),
);

// ---------------------------------------------------------------------------------------------------------------
// What if?

/// The writes on what the member tried.
class ScenarioChanges extends WorkChanges<Scenario> {
  ForecastApi get _api => ref.read(forecastApiProvider);

  Future<Scenario> create(Json body, {required IdempotencyKey once}) =>
      write(() => _api.createScenario(body, once: once), saved: (scenario) => scenario);

  Future<Scenario> save(String id, Json changes) =>
      write(() => _api.updateScenario(id, changes), saved: (scenario) => scenario);

  Future<void> delete(String id) => remove(id, () => _api.deleteScenario(id));
}

final scenarioChangesProvider = NotifierProvider<ScenarioChanges, WorkChange<Scenario>?>(ScenarioChanges.new);

class ScenariosLoader extends KeptLoader<List<Scenario>> {
  ScenariosLoader(this.months);

  final int months;

  @override
  String get cacheName => 'scenarios.$months';

  @override
  void listen() {
    followMoney(ref, ref.invalidateSelf);
    ref
      ..listen(settingsChangesProvider, (_, _) => ref.invalidateSelf())
      ..listen(scenarioChangesProvider, (_, change) {
        final now = shown;
        // What a new one comes to is only in the list.
        if (change?.goneId case final gone? when now != null) {
          put(change!.owner, [...now.value.value.where((scenario) => scenario.id != gone)]);
        }
        ref.invalidateSelf();
      });
  }

  @override
  Future<Json> raw() => ref.read(forecastApiProvider).scenariosRaw(months);

  @override
  List<Scenario> parse(Json json) => json['data'] is List
      ? [for (final scenario in asJsonList(json['data'])) Scenario.fromJson(scenario)]
      : throw const FormatException();
}

final scenariosLoaderProvider = AsyncNotifierProvider.autoDispose
    .family<ScenariosLoader, Owned<Loaded<List<Scenario>>>, int>(ScenariosLoader.new);

/// What the member tried and kept, each with what it comes to in so many months.
final scenariosProvider = Provider.autoDispose.family<AsyncValue<Loaded<List<Scenario>>>, int>(
  (ref, months) => onlyOf(ref.watch(scenariosLoaderProvider(months)), ref.watch(workOwnerProvider)),
);

/// The one that is in the chart, in so many months.
typedef ScenarioQuery = ({String id, int months});

class ScenarioViewLoader extends WorkRecordLoader<ScenarioView> {
  ScenarioViewLoader(this.query);

  final ScenarioQuery query;

  @override
  bool get isOfOneWorkspace => true;

  @override
  void listen() {
    followMoney(ref, _reload);
    ref
      ..listen(settingsChangesProvider, (_, _) => _reload())
      ..listen(scenarioChangesProvider, (_, change) => change?.goneId == query.id ? leave() : _reload());
  }

  void _reload() {
    if (!isGone) ref.invalidateSelf();
  }

  @override
  Future<ScenarioView> fetch(bool Function() goOn) async =>
      readAnswer(await ref.read(forecastApiProvider).scenarioViewRaw(query.id, query.months), ScenarioView.fromJson);
}

final scenarioViewLoaderProvider = AsyncNotifierProvider.autoDispose
    .family<ScenarioViewLoader, Owned<Loaded<ScenarioView>>, ScenarioQuery>(ScenarioViewLoader.new);

final scenarioViewProvider = Provider.autoDispose.family<AsyncValue<Loaded<ScenarioView>>, ScenarioQuery>(
  (ref, query) => onlyOf(ref.watch(scenarioViewLoaderProvider(query)), ref.watch(workOwnerProvider)),
);

/// What repeats, for the form. Asked for when it is needed, and again the next time.
final repeatingProvider = FutureProvider.autoDispose<List<Repeating>>((ref) {
  ref.watch(workOwnerProvider);
  ref.listen(scheduledChangesProvider, (_, _) => ref.invalidateSelf());
  return ref.watch(forecastApiProvider).repeating();
});
