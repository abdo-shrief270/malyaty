import 'dart:convert';

import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:malyaty/features/budgets/domain/plan_month.dart';

import '../categories/support.dart' show categoriesJson;
import '../projects/support.dart';

export '../goals/support.dart' show chooseDay;
export '../projects/support.dart';

const budgetRights = ['budgets.view', 'budgets.create', 'budgets.update', 'budgets.delete', 'budgets.manage'];
const planRights = [...workRights, ...budgetRights, 'goals.view', 'reports.view', 'categories.update'];
const planViewerRights = [...workViewerRights, 'budgets.view'];

/// Fills in the envelopes and shares out more, but does not choose the way.
const planFillerRights = [...workViewerRights, 'budgets.view', 'budgets.update'];

const thisMonth = '2026-12';

Map<String, dynamic> usageJson(
  int amount,
  int spent, {
  int carried = 0,
  List<int> thresholds = const [80, 100],
  String currency = 'EGP',
}) {
  final there = amount + carried;
  final percent = there > 0 ? spent * 100 ~/ there : null;
  return {
    'amount': money(amount, currency),
    'carried_over': money(carried, currency),
    'spent': money(spent, currency),
    'left': money(there - spent, currency),
    'percent': percent,
    'thresholds_passed': [
      for (final threshold in thresholds)
        if ((percent ?? 0) >= threshold) threshold,
    ],
  };
}

/// An API that remembers how a workspace plans. The other workspace has no plan.
class BudgetHarness extends WorkHarness {
  BudgetHarness({super.language, super.permissions = planRights, super.fields, this.mode = 'category_limit'}) {
    final may = can('budgets.update');
    categoriesNow = (categoriesJson()['data'] as List).cast();
    budgets = [
      limit('food', 600000),
      limit('groceries', 200000),
      limit('home', 150000),
      limit('fees', 50000),
      projectLimit('web', 'shop', 300000),
      projectLimit('chat', 'talks', 1000000, from: '2026-11-15', to: '2027-02-28'),
    ];
    envelopes = {
      thisMonth: {
        'food': (amount: 600000, rollover: true),
        'home': (amount: 150000, rollover: true),
        'fees': (amount: 50000, rollover: false),
      },
    };
    nav = [
      if (can('budgets.view')) {'key': 'budgets', 'route': '/app/budgets', 'icon': 'gauge'},
      ...nav,
    ];
    widgets = [
      if (can('budgets.view')) {'key': 'budgets', 'size': 'md'},
    ];
    api
      ..on('GET /categories', (_) => FakeApi.jsonResponse({'data': categoriesNow}))
      ..on('GET /budgets/status', (request) => FakeApi.jsonResponse({'data': _status(request)}))
      ..on('GET /envelopes', (request) => FakeApi.jsonResponse({'data': envelopeMonth(_month(request))}))
      ..on('PUT /envelopes', may ? fill : _forbidden)
      ..on('PUT /workspace/budget-mode', can('budgets.manage') ? setWay : _forbidden)
      ..on('PUT /budgets/category-limits', can('budgets.manage') ? saveLimits : _forbidden)
      ..on(
        'GET /budgets',
        (_) => FakeApi.jsonResponse({
          'data': budgets,
          'meta': {'next_cursor': null},
        }),
      )
      ..on('POST /budgets', addLimit)
      ..on(
        'GET /reports/by-category',
        (_) => FakeApi.jsonResponse({
          'data': {
            'categories': [
              {
                'category': {'id': 'food', 'name': 'الطعام'},
                'amount': money(565000),
                'children': [
                  {
                    'category': {'id': 'groceries', 'name': 'بقالة'},
                    'amount': money(230000),
                  },
                ],
              },
              {'category': null, 'amount': money(12000), 'children': <Object>[]},
            ],
          },
        }),
      );
    for (final budget in budgets) {
      _knowsLimit(budget['id'] as String);
    }
  }

  static http.Response _forbidden(http.Request _) => FakeApi.error(403, 'forbidden', 'Not allowed.');

  late List<Map<String, dynamic>> categoriesNow;

  /// The way now, and where it was another one.
  String mode;
  final modes = <String, String>{};

  /// What each category and project cost. In the month that runs, and in every other one.
  Map<String, int> spent = {'food': 320000, 'groceries': 185000, 'home': 172000, 'fees': 50000, 'shop': 120000};
  late List<Map<String, dynamic>> budgets;
  late Map<String, Map<String, ({int amount, bool rollover})>> envelopes;

  /// Limits from before that come back with the way.
  List<Map<String, dynamic>> sleeping = [];
  Map<String, int> targets = {'needs': 50, 'wants': 30, 'savings': 20};
  int income = 2200000;
  int fromBefore = 0;
  int carried = 0;
  int members = 1;
  List<String> unconverted = const [];
  int withoutEnvelope = 135000;
  int withoutGroup = 45000;
  int setAside = 300000;

  @override
  Map<String, dynamic> capabilities(String workspace) {
    final json = super.capabilities(workspace);
    return {
      ...json,
      'workspace': {
        ...json['workspace'] as Map<String, dynamic>,
        'budget_mode': workspace == '01WSHOME' ? mode : 'none',
      },
      'limits': {
        'members': {'used': members, 'limit': null},
      },
    };
  }

  static String _month(http.Request request) => request.url.queryParameters['month'] ?? thisMonth;

  String modeOf(String month) => modes[month] ?? mode;

  Map<String, dynamic>? _summary(String id) {
    final category = categoriesNow.where((category) => category['id'] == id).firstOrNull;
    return category == null
        ? null
        : {
            for (final key in const ['id', 'name', 'icon', 'color', 'is_archived', 'parent_id']) key: category[key],
          };
  }

  Map<String, dynamic> limit(
    String category,
    int amount, {
    bool rollover = false,
    List<int> thresholds = const [80, 100],
  }) => {
    'id': 'limit-$category',
    'scope_type': 'category',
    'scope_id': category,
    'category': _summary(category),
    'period': 'monthly',
    'amount': money(amount),
    'rollover': rollover,
    'alert_thresholds': thresholds,
    'starts_on': '2026-10-01',
    'ends_on': null,
    'can': {'update': can('budgets.update'), 'delete': can('budgets.delete')},
  };

  Map<String, dynamic> projectLimit(
    String id,
    String project,
    int amount, {
    String? from,
    String? to,
    bool rollover = false,
    List<int> thresholds = const [80, 100],
    String scope = 'project',
  }) => {
    ...limit(project, amount, rollover: rollover, thresholds: thresholds),
    'id': id,
    'scope_type': scope,
    'category': null,
    'period': to == null ? 'monthly' : 'total',
    'starts_on': from ?? '$thisMonth-01',
    'ends_on': to,
  };

  Map<String, dynamic>? limitOf(String id) => budgets.where((budget) => budget['id'] == id).firstOrNull;

  Map<String, dynamic> _status(http.Request request) =>
      isHome(request) ? status(_month(request)) : {...status(_month(request), as: 'none'), 'budgets': <Object>[]};

  Map<String, dynamic> status(String month, {String? as}) {
    final mode = as ?? modeOf(month);
    final isNow = month == thisMonth;
    final isLimits = mode == 'category_limit';
    int spentOn(Object? id) => month.compareTo(thisMonth) > 0 ? 0 : spent[id] ?? 0;
    final shown = [
      for (final budget in budgets)
        if (budget['category'] != null
            ? isLimits
            : budget['period'] == 'monthly' ||
                  ('${budget['starts_on']}'.compareTo('$month-31') <= 0 &&
                      '${budget['ends_on']}'.compareTo('$month-01') >= 0))
          {
            ...usageJson(
              (budget['amount'] as Map)['amount'] as int,
              spentOn(budget['scope_id']),
              carried: budget['rollover'] == true ? carried : 0,
              thresholds: (budget['alert_thresholds'] as List).cast(),
            ),
            'budget': budget,
          },
    ];
    final main = [
      for (final item in shown)
        if ((item['budget'] as Map)['category'] case final Map category when category['parent_id'] == null) item,
    ];
    int sum(String key) => main.fold(0, (sum, item) => sum + ((item[key] as Map)['amount'] as int));
    final total = isLimits && main.isNotEmpty
        ? usageJson(sum('amount'), sum('spent'), carried: sum('carried_over'))
        : mode == 'percentage'
        ? usageJson(income, 542000)
        : null;
    final left = total == null ? 0 : (total['left'] as Map)['amount'] as int;
    return {
      'month': month,
      'mode': mode,
      'income': money(income),
      'expense': money(542000),
      'days_left': isNow ? 10 : null,
      'total': total,
      'per_day': isNow && total != null ? money(left > 0 ? left ~/ 10 : 0) : null,
      'budgets': shown,
      'percentage': mode == 'percentage' ? _parts() : null,
    };
  }

  Map<String, dynamic> _spentIn(String? id, int amount) => {
    'category': id == null ? null : _summary(id),
    'spent': money(amount),
  };

  Map<String, dynamic> _parts() {
    Map<String, dynamic> group(String key, int spent, List<Object> categories) => {
      ...usageJson(income * targets[key]! ~/ 100, spent, thresholds: const [80, 100]),
      'group': key,
      'target_percent': targets[key],
      'spending': money(key == 'savings' ? 0 : spent),
      'set_aside': key == 'savings' ? money(setAside) : null,
      'categories': categories,
    };
    return {
      'has_income': income > 0,
      'groups': [
        group('needs', 370000, [_spentIn('food', 320000), _spentIn('fees', 50000)]),
        group('wants', 672000, [_spentIn('home', 172000), _spentIn('cafes', 500000)]),
        group('savings', setAside, const []),
      ],
      'without_group': {
        'spent': money(withoutGroup),
        'categories': [if (withoutGroup > 0) _spentIn(null, withoutGroup)],
      },
      'unconverted_currencies': unconverted,
    };
  }

  Map<String, dynamic> envelopeMonth(String month) {
    final filled = envelopes[month] ?? const {};
    final allotted = filled.values.fold(0, (sum, envelope) => sum + envelope.amount);
    final received = month.compareTo(thisMonth) > 0 ? 0 : income;
    return {
      'month': month,
      'since': '2026-10',
      'income': money(received),
      'from_before': money(fromBefore),
      'allotted': money(allotted),
      'to_allot': money(received + fromBefore - allotted),
      'envelopes': [
        for (final MapEntry(key: id, value: (:amount, :rollover)) in filled.entries)
          {
            ...usageJson(amount, spent[id] ?? 0, carried: rollover ? carried : 0),
            'category': _summary(id),
            'rollover': rollover,
          },
      ],
      'without_envelope': {
        'spent': money(withoutEnvelope),
        'left': money(0),
        'categories': [if (withoutEnvelope > 0) _spentIn('cafes', withoutEnvelope)],
      },
    };
  }

  http.Response _conflict() => FakeApi.error(409, 'budget_mode', 'Another way.', {'mode': mode});

  http.Response setWay(http.Request request) {
    final body = jsonDecode(request.body) as Map<String, dynamic>;
    final to = body['mode'] as String;
    if (to == 'category_limit' && mode != to) budgets = [...budgets, ...sleeping];
    mode = to;
    if (body['targets'] case final Map wanted) targets = wanted.cast();
    return FakeApi.jsonResponse({
      'data': {'mode': mode, 'since': thisMonth, 'targets': mode == 'percentage' ? targets : null},
    });
  }

  http.Response saveLimits(http.Request request) {
    if (mode != 'category_limit') return _conflict();
    final wanted = (jsonDecode(request.body) as Map)['limits'] as List;
    budgets = [
      for (final row in wanted.cast<Map<String, dynamic>>())
        limit(
          row['category_id'] as String,
          (row['amount'] as Map)['amount'] as int,
          rollover: row['rollover'] as bool,
          thresholds: (row['alert_thresholds'] as List).cast(),
        ),
      ...budgets.where((budget) => budget['category'] == null),
    ];
    return FakeApi.jsonResponse({'data': status(thisMonth)});
  }

  http.Response fill(http.Request request) {
    if (mode != 'envelope') return _conflict();
    final month = _month(request);
    final now = envelopes[month] = {...?envelopes[month]};
    for (final row in ((jsonDecode(request.body) as Map)['envelopes'] as List).cast<Map<String, dynamic>>()) {
      final id = row['category_id'] as String;
      if (row['amount'] case final Map amount) {
        now[id] = (amount: amount['amount'] as int, rollover: row['rollover'] as bool? ?? now[id]?.rollover ?? false);
      } else {
        now.remove(id);
      }
    }
    return FakeApi.jsonResponse({'data': envelopeMonth(month)});
  }

  http.Response addLimit(http.Request request) {
    final body = jsonDecode(request.body) as Map<String, dynamic>;
    if (budgets.any((budget) => budget['scope_id'] == body['scope_id'])) {
      return FakeApi.error(409, 'budget_exists', 'There is one.');
    }
    final id = 'made${budgets.length}';
    budgets = [
      ...budgets,
      projectLimit(
        id,
        body['scope_id'] as String,
        (body['amount'] as Map)['amount'] as int,
        from: body['starts_on'] as String?,
        to: body['ends_on'] as String?,
        rollover: body['rollover'] as bool,
        thresholds: (body['alert_thresholds'] as List).cast(),
        scope: body['scope_type'] as String,
      ),
    ];
    _knowsLimit(id);
    return FakeApi.jsonResponse({'data': limitOf(id)}, 201);
  }

  http.Response changeLimit(String id, http.Request request) {
    final changes = jsonDecode(request.body) as Map<String, dynamic>;
    budgets = [
      for (final budget in budgets) budget['id'] == id ? {...budget, ...changes} : budget,
    ];
    return FakeApi.jsonResponse({'data': limitOf(id)});
  }

  http.Response deleteLimit(String id) {
    if (limitOf(id) == null) return FakeApi.error(404, 'not_found', 'Not found.');
    budgets = [...budgets.where((budget) => budget['id'] != id)];
    return http.Response('', 204);
  }

  void _knowsLimit(String id) => api
    ..on('PATCH /budgets/$id', (request) => changeLimit(id, request))
    ..on('DELETE /budgets/$id', (_) => deleteLimit(id));

  /// Answers [route] as it does now, but the answer never arrives.
  void losesAnswer(String route, http.Response Function(http.Request request) does) => api.on(route, (request) {
    does(request);
    throw http.ClientException('lost');
  });

  @override
  List<Map<String, dynamic>> widgetsOf(http.Request request) {
    if (request.url.queryParameters['keys'] != 'budgets') return super.widgetsOf(request);
    final now = _status(request);
    final shown = (now['budgets'] as List).cast<Map<String, dynamic>>();
    Map<String, dynamic> row(Map<String, dynamic> usage, String type, Object? id, Object? category) => {
      for (final key in const ['amount', 'carried_over', 'spent', 'left', 'percent', 'thresholds_passed'])
        key: usage[key],
      'type': type,
      'id': id,
      'category': category,
    };
    return [
      {
        'key': 'budgets',
        'data': {
          'month': thisMonth,
          'mode': now['mode'],
          'days_left': 10,
          'total': now['total'],
          'per_day': now['per_day'],
          'rows': [
            if (now['percentage'] case final Map parts)
              for (final group in (parts['groups'] as List).cast<Map<String, dynamic>>())
                row(group, 'budget_group', group['group'], null),
            for (final item in shown.take(5))
              if (item['budget'] case final Map budget)
                row(item, budget['scope_type'] as String, budget['scope_id'], budget['category']),
          ],
        },
      },
    ];
  }
}

/// The days the app asked for, for a request on its transactions or a report.
Map<String, String> queryOf(http.Request request) => request.url.queryParameters;

/// The month before the one that runs.
String get lastMonth => addMonths(thisMonth, -1);

/// The words that are on the screen with [part] in them.
Finder saying(String part) => find.textContaining(part);
