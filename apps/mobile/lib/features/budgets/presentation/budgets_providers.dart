import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../core/api/api_failure.dart';
import '../../../core/api/json.dart';
import '../../../core/session/session_providers.dart';
import '../../categories/categories_feature.dart' show CategoryList, categoriesProvider;
import '../../cost_centers/cost_centers_feature.dart' show costCenterChangesProvider, costCenterProvider;
import '../../currency/currency_feature.dart' show isoDay;
import '../../goals/goals_feature.dart' show goalChangesProvider;
import '../../projects/projects_feature.dart'
    show
        HomeWidgetLoader,
        Loaded,
        WorkChange,
        WorkChanges,
        WorkLoader,
        addDays,
        onlyOf,
        projectChangesProvider,
        projectProvider,
        workOwnerProvider;
import '../../transactions/transactions_feature.dart' show transactionChangesProvider;
import '../data/budgets_api.dart';
import '../domain/budget.dart';
import '../domain/plan_month.dart';

/// The writes on the plan of the workspace. The state is the last one, and whatever shows a plan listens to it.
class BudgetChanges extends WorkChanges<Budget> {
  BudgetsApi get _api => ref.read(budgetsApiProvider);

  Future<void> setWay(BudgetMode way, {Targets? targets}) => write<void>(() => _api.setWay(way, targets: targets));

  Future<void> saveLimits(List<Json> limits) => write<void>(() => _api.saveLimits(limits));

  Future<void> fillEnvelopes(String month, List<Json> envelopes) =>
      write<void>(() => _api.fillEnvelopes(month, envelopes));

  Future<Budget> add(Json body) => write(() => _api.add(body), saved: (budget) => budget);

  Future<Budget> change(String id, Json changes) => write(() => _api.change(id, changes), saved: (budget) => budget);

  Future<void> delete(String id) => remove(id, () => _api.delete(id));
}

final budgetChangesProvider = NotifierProvider<BudgetChanges, WorkChange<Budget>?>(BudgetChanges.new);

/// What a plan shows of the categories.
String _categoriesAsShown(CategoryList list) => [
  for (final category in list.all)
    '${category.id} ${category.name} ${category.icon} ${category.color} ${category.parentId} ${category.budgetGroup}',
].join('\n');

/// Loads again after everything the numbers of a plan come from. None of it is loaded for this.
void _followPlan(Ref ref) {
  void again() => ref.invalidateSelf();
  ref
    ..listen(budgetChangesProvider, (_, _) => again())
    ..listen(transactionChangesProvider, (_, _) => again())
    // What is put aside counts as savings.
    ..listen(goalChangesProvider, (_, _) => again())
    // The limit of what is deleted goes with it.
    ..listen(projectChangesProvider, (_, _) => again())
    ..listen(costCenterChangesProvider, (_, _) => again())
    ..listen(categoriesProvider, weak: true, (before, now) {
      final (last, next) = (before?.value, now.value);
      if (last != null && next != null && _categoriesAsShown(last) != _categoriesAsShown(next)) again();
    });
}

// ---------------------------------------------------------------------------------------------------------------
// A month

/// The plan of [month] as the API has it now, or null when it gives no answer. For what is written on top of it.
Future<MonthPlan?> planNow(ProviderContainer container, String month) async {
  try {
    final (:status, :envelopes) = await container.read(budgetsApiProvider).planRaw(month);
    return MonthPlan.fromJson(status, envelopes: envelopes);
  } on ApiFailure {
    return null;
  }
}

/// The plan of one month (`YYYY-MM`), or of the one that runs, which only the API knows: the phone may be in another
/// timezone than the workspace. That one is kept on the phone for display.
class MonthLoader extends WorkLoader<Loaded<MonthPlan>> {
  MonthLoader(this.month);

  final String? month;

  @override
  bool get isOfOneWorkspace => false;

  @override
  String? get cacheName => month == null ? 'budgets' : null;

  @override
  void listen() {
    _followPlan(ref);
    // Somebody else changed the way.
    ref.listen(capabilitiesProvider, (before, now) {
      final (last, next) = (before?.value?.budgetMode, now.value?.budgetMode);
      if (last != null && next != null && last != next) ref.invalidateSelf();
    });
  }

  @override
  Future<Loaded<MonthPlan>> ask(bool Function() goOn, void Function(Json json) keep) async {
    final (:status, :envelopes) = await ref.read(budgetsApiProvider).planRaw(month);
    keep({'status': _forPhone(status), 'envelopes': envelopes});
    return (value: MonthPlan.fromJson(status, envelopes: envelopes), stale: false);
  }

  /// Without what the member may do, which only the API decides.
  static Json _forPhone(Json status) => {
    ...status,
    'budgets': [
      for (final item in asJsonList(status['budgets']))
        {
          ...item,
          'budget': {...asJson(item['budget'])}..remove('can'),
        },
    ],
  };

  @override
  Loaded<MonthPlan> cached(Json json) {
    final (status, envelopes) = (asJson(json['status']), json['envelopes']);
    // The month that ran when it was kept: an earlier one is over. In the workspace it may still be yesterday.
    final yesterday = addDays(isoDay(ref.read(clockProvider)().toLocal()), -1);
    if (asString(status['month']).compareTo(monthOf(yesterday)) < 0) throw const FormatException();
    return (value: MonthPlan.fromJson(status, envelopes: envelopes is Json ? envelopes : null), stale: true);
  }

  @override
  Loaded<MonthPlan> asLast(Loaded<MonthPlan> value) => (value: value.value, stale: true);
}

final monthLoaderProvider = AsyncNotifierProvider.autoDispose.family<MonthLoader, Owned<Loaded<MonthPlan>>, String?>(
  MonthLoader.new,
);

final monthPlanProvider = Provider.autoDispose.family<AsyncValue<Loaded<MonthPlan>>, String?>(
  (ref, month) => onlyOf(ref.watch(monthLoaderProvider(month)), ref.watch(workOwnerProvider)),
);

// ---------------------------------------------------------------------------------------------------------------
// The names of projects, cars and other things

/// Whether the member sees what such a limit is for. Without that nobody could say which one it is.
bool seesScope(WidgetRef ref, LimitScope scope) => ref.watch(
  canProvider(switch (scope) {
    LimitScope.project => 'projects.view',
    LimitScope.costCenter => 'cost_centers.view',
  }),
);

/// What the thing a limit is for is called: [name] is null for one the member cannot see, and while it loads. [failed] when
/// it could not be asked for.
({String? name, bool isLoading, bool failed}) scopeNameOf(WidgetRef ref, LimitScope scope, String id) {
  if (!seesScope(ref, scope)) return (name: null, isLoading: false, failed: false);
  final AsyncValue<String> found = switch (scope) {
    LimitScope.project => ref.watch(projectProvider(id)).whenData((loaded) => loaded.value.name),
    LimitScope.costCenter => ref.watch(costCenterProvider(id)).whenData((loaded) => loaded.value.name),
  };
  final error = found.hasValue ? null : found.error;
  return (
    name: found.value,
    isLoading: !found.hasValue && error == null,
    failed: error != null && error is! NotFoundFailure && error is! ForbiddenFailure,
  );
}

// ---------------------------------------------------------------------------------------------------------------
// The home page

class BudgetsWidgetLoader extends HomeWidgetLoader {
  @override
  String get cacheName => 'budgets.home';

  @override
  void listen() {
    super.listen();
    _followPlan(ref);
  }

  @override
  Future<Json?> fetch() => ref.read(budgetsApiProvider).widgetRaw();
}

final budgetsWidgetLoaderProvider = AsyncNotifierProvider.autoDispose<BudgetsWidgetLoader, Owned<Json?>>(
  BudgetsWidgetLoader.new,
);

/// The plan on the home page, or null when the API has no data for it.
final budgetsWidgetProvider = Provider.autoDispose<AsyncValue<WidgetPlan?>>(
  (ref) => onlyOf(
    ref.watch(budgetsWidgetLoaderProvider),
    ref.watch(workOwnerProvider),
  ).whenData((json) => json == null ? null : WidgetPlan.fromJson(json)),
);
