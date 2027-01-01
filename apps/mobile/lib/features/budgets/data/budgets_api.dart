import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../core/api/api_client.dart';
import '../../../core/api/api_failure.dart';
import '../../../core/api/json.dart';
import '../../../core/money/money.dart';
import '../../../core/session/session_providers.dart';
import '../../projects/projects_feature.dart' show recordOf;
import '../domain/budget.dart';

/// Percent of the income for needs, wants and savings. Together 100.
typedef Targets = ({int needs, int wants, int savings});

/// The routes of packages/contracts/openapi/budgets.yaml.
class BudgetsApi {
  const BudgetsApi(this._api);

  final ApiClient _api;

  static Json _month(Json json) {
    final data = asJson(json['data']);
    if (asString(data['month']).isEmpty) throw const ServerFailure(code: 'unexpected_response');
    return data;
  }

  /// The plan of [month] (`YYYY-MM`), or of the one that runs, as the API sent it.
  Future<Json> statusRaw([String? month]) async =>
      _month(await _api.get('/budgets/status', query: {'month': month}));

  Future<Json> envelopesRaw([String? month]) async => _month(await _api.get('/envelopes', query: {'month': month}));

  /// The plan of [month] with its envelopes, where those were the way.
  Future<({Json status, Json? envelopes})> planRaw([String? month]) async {
    final status = await statusRaw(month);
    final isShared = BudgetMode.parse(status['mode']) == BudgetMode.envelopes;
    return (status: status, envelopes: isShared ? await envelopesRaw(month) : null);
  }

  /// The way starts with the month that runs, for everybody in the workspace. [targets] only for parts of the income.
  Future<void> setWay(BudgetMode way, {Targets? targets}) => _api.put(
    '/workspace/budget-mode',
    body: {
      'mode': way.api,
      if (targets != null) 'targets': {'needs': targets.needs, 'wants': targets.wants, 'savings': targets.savings},
    },
  );

  /// [limits] are all the limits there will be: one that is not among them ends.
  Future<void> saveLimits(List<Json> limits) => _api.put('/budgets/category-limits', body: {'limits': limits});

  /// Only the envelopes in [envelopes] change. An amount is the whole one of [month], so that sending it twice does no
  /// harm.
  Future<void> fillEnvelopes(String month, List<Json> envelopes) =>
      _api.put('/envelopes?month=$month', body: {'envelopes': envelopes});

  /// The limits that are for more than a category, at most 100.
  Future<List<Budget>> limits() async => [
    for (final json in asJsonList((await _api.get('/budgets', query: {'limit': '100'}))['data'])) Budget.fromJson(json),
  ];

  Future<Budget> add(Json body) async => Budget.fromJson(recordOf(await _api.post('/budgets', body: body)));

  /// [changes] holds only what changes.
  Future<Budget> change(String id, Json changes) async =>
      Budget.fromJson(recordOf(await _api.patch('/budgets/$id', body: changes)));

  Future<void> delete(String id) => _api.delete('/budgets/$id');

  /// What each category cost between two days, with what is inside it (packages/contracts/openapi/reports.yaml).
  Future<Map<String, Money>> spentByCategory({required String from, required String to}) async {
    final json = await _api.get('/reports/by-category', query: {'from': from, 'to': to, 'type': 'expense'});
    return {
      for (final row in asJsonList(asJson(json['data'])['categories'])) ...{
        if (row['category'] case final Json category) asString(category['id']): Money.fromJson(asJson(row['amount'])),
        for (final child in asJsonList(row['children']))
          asString(asJson(child['category'])['id']): Money.fromJson(asJson(child['amount'])),
      },
    };
  }

  /// The data of the home widget `budgets` (packages/contracts/openapi/dashboard.yaml), or null when the API has none.
  Future<Json?> widgetRaw() async {
    final json = await _api.get('/dashboard', query: {'keys': 'budgets'});
    final data = asJsonList(json['widgets']).where((widget) => widget['key'] == 'budgets').firstOrNull?['data'];
    return data is Json ? data : null;
  }
}

final budgetsApiProvider = Provider<BudgetsApi>((ref) => BudgetsApi(ref.watch(apiClientProvider)));
