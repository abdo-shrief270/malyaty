import 'dart:convert';

import 'package:http/http.dart' as http;
import 'package:malyaty/features/forecast/domain/days.dart';

import '../goals/support.dart';
import '../scheduled/support.dart' as scheduled;

export '../goals/support.dart';

const aheadRights = [
  ...savingRights,
  'forecast.view',
  'forecast.manage',
  'planning.view',
  'planning.create',
  'planning.update',
  'planning.delete',
  'calendar.view',
  'calendar.create',
  'calendar.update',
  'scheduled.view',
  'scheduled.create',
  'credit_cards.view',
];
const aheadViewerRights = [
  ...savingViewerRights,
  'forecast.view',
  'planning.view',
  'calendar.view',
  'scheduled.view',
  'credit_cards.view',
];

/// One movement as the API gives it. What comes in is above zero.
Map<String, dynamic> movementJson(
  String on,
  int amount, {
  required String group,
  required String kind,
  String? title,
  required (String, String) record,
  String? item,
  String? plannedOn,
  Map<String, dynamic>? contact,
  String currency = 'EGP',
  bool estimate = false,
  bool counts = true,
  bool hasRate = true,
}) => {
  'on': on,
  'planned_on': plannedOn ?? on,
  'direction': amount > 0 ? 'in' : 'out',
  'amount': money(amount.abs(), currency),
  'worth': hasRate ? money(amount.abs()) : null,
  'group': group,
  'kind': kind,
  'title': title,
  'contact': contact,
  'account_id': 'salary',
  'record': {'type': record.$1, 'id': record.$2},
  'scheduled_item_id': item,
  'is_estimate': estimate,
  'counts': counts,
};

String _dayOf(int month, int day) => DateTime.utc(2026, month, day).toIso8601String().substring(0, 10);

/// What repeats on a [day] of 13 months from December 2026 on.
List<Map<String, dynamic>> repeating(
  String item,
  String title,
  int amount, {
  required int day,
  required String group,
  required String kind,
  bool estimate = false,
}) => [
  for (var month = 12; month < 25; month++)
    if (_dayOf(month, day).compareTo(today) >= 0)
      movementJson(
        _dayOf(month, day),
        amount,
        group: group,
        kind: kind,
        title: title,
        record: ('scheduled_occurrence', '$item-$month'),
        item: item,
        estimate: estimate,
      ),
];

/// One that was recorded: in the balance already.
Map<String, dynamic> recordedJson(String id, String title, String on, int amount) => {
  ...movementJson(
    on,
    amount,
    group: '',
    kind: amount > 0 ? 'income' : 'expense',
    title: title,
    record: ('transaction', id),
    counts: false,
  ),
  'group': null,
  'worth': null,
  'is_done': true,
};

const phoneBuy = 'شراء هاتف بـ 15,000 في فبراير';

/// An API that remembers what is planned, what somebody tries and the addresses for phone calendars. The other workspace
/// has nothing of it. 46,250 are in the accounts, 19,250 go out until the salary of January 5.
class PlannedHarness extends GoalHarness {
  PlannedHarness({super.language, super.permissions = aheadRights}) {
    nav = [
      ...nav,
      if (can('calendar.view')) {'key': 'calendar', 'route': '/app/calendar', 'icon': 'calendar-days'},
      if (can('forecast.view')) {'key': 'forecast', 'route': '/app/ahead', 'icon': 'trending-up'},
    ];
    widgets = [
      if (can('accounts.view')) {'key': 'account_balances', 'size': 'sm'},
      if (can('forecast.view')) ...[
        {'key': 'safe_to_spend', 'size': 'lg'},
        {'key': 'forecast_chart', 'size': 'lg'},
      ],
      if (can('scheduled.view')) {'key': 'upcoming', 'size': 'md'},
    ];
    quickActions = [
      if (can('transactions.create')) ...['transaction.expense', 'transaction.income'],
    ];
    settings = {
      'card_payment': 'full',
      'with_goals': false,
      'can': {'update': can('forecast.manage')},
    };
    final may = {'update': can('planning.update'), 'delete': can('planning.delete')};
    scenarios = [
      {
        'id': 'phone',
        'name': phoneBuy,
        'adjustments': [
          {'type': 'purchase', 'title': 'هاتف', 'on': '2027-02-02', 'amount': money(1500000)},
        ],
        'can': may,
      },
      {
        'id': 'flat',
        'name': 'شقة بـ 11,000',
        'adjustments': [
          {'type': 'change_item', 'item_id': 'rent', 'from': '2027-01', 'amount': money(1100000)},
        ],
        'can': may,
      },
    ];
    api
      ..on('GET /safe-to-spend', (request) => _data(safe(isHome(request))))
      ..on('GET /forecast', (request) => _data(forecast(_months(request), isHome(request))))
      ..on('GET /forecast/settings', (_) => _data(settings))
      ..on('PUT /forecast/settings', (request) {
        settings = {...settings, ...jsonDecode(request.body) as Map<String, dynamic>};
        return _data(settings);
      })
      ..on(
        'GET /scenarios',
        (request) => _data(isHome(request) ? [for (final one in scenarios) listed(one, request)] : []),
      )
      ..on('POST /scenarios', _createScenario)
      ..on('POST /scenarios/preview', (request) {
        final body = jsonDecode(request.body) as Map<String, dynamic>;
        return _data(scenarioView(body['adjustments'] as List, body['months'] as int));
      })
      ..on('GET /scheduled-items', (request) {
        final asked = request.url.queryParameters['filter[status]'] == 'active';
        return FakeApi.jsonResponse({
          'data': asked && isHome(request) ? items : <Object>[],
          'meta': {'next_cursor': null},
        });
      })
      ..on('GET /calendar', (request) {
        final query = request.url.queryParameters;
        return _data(calendar(query['from']!, query['to']!, isHome(request)));
      })
      ..on('GET /calendar-feeds', (request) => _data(isHome(request) ? feeds : []))
      ..on('POST /calendar-feeds', makeFeed);
    for (final scenario in scenarios) {
      knowsScenario(scenario['id'] as String);
    }
  }

  @override
  List<Map<String, dynamic>> widgetsOf(http.Request request) => request.url.queryParameters['keys'] != 'upcoming'
      ? super.widgetsOf(request)
      : [
          {
            'key': 'upcoming',
            'data': {'occurrences': isHome(request) ? _comingUp : <Object>[], 'count': isHome(request) ? 6 : 0},
          },
        ];

  List<Map<String, dynamic>> get _comingUp => [
    for (final one in movements.where((one) => one['scheduled_item_id'] != null).take(5))
      scheduled.dayJson(
        (one['record'] as Map)['id'] as String,
        scheduled.itemJson(
          one['scheduled_item_id'] as String,
          one['title'] as String,
          kind: one['kind'] as String,
          amount: (one['amount'] as Map)['amount'] as int,
        ),
        one['on'] as String,
      ),
  ];

  static http.Response _data(Object? data, [int status = 200]) => FakeApi.jsonResponse({'data': data}, status);
  static int _months(http.Request request) => int.parse(request.url.queryParameters['months'] ?? '3');

  /// The day it is in the workspace.
  String day = today;
  int inAccounts = 4625000;
  List<String> missing = const [];
  late Map<String, dynamic> settings;
  late List<Map<String, dynamic>> scenarios;
  List<Map<String, dynamic>> feeds = [];

  /// What repeats, as the form chooses from it.
  List<Map<String, dynamic>> items = [
    {'id': 'power', 'title': 'الكهرباء', 'amount': money(135000)},
    {'id': 'rent', 'title': 'الإيجار', 'amount': money(900000)},
    {'id': 'cloud', 'title': 'خادم', 'amount': money(2000, 'USD')},
  ];

  List<Map<String, dynamic>> movements = [
    ...repeating('power', 'الكهرباء', -135000, day: 25, group: 'bills', kind: 'variable_bill', estimate: true),
    ...repeating('rent', 'الإيجار', -900000, day: 28, group: 'bills', kind: 'recurring_expense'),
    ...repeating('circle', 'الجمعية', -200000, day: 26, group: 'gameya', kind: 'gameya'),
    ...repeating('pay', 'الراتب', 2200000, day: 5, group: 'income', kind: 'salary'),
    movementJson(
      '2027-01-02',
      -690000,
      group: 'card',
      kind: 'card_statement',
      title: 'بطاقة المشتريات',
      record: ('credit_card', 'visa'),
    ),
    movementJson(
      '2027-03-10',
      -1800000,
      group: 'bills',
      kind: 'recurring_expense',
      title: 'المدرسة',
      record: ('scheduled_occurrence', 'school-1'),
      item: 'school',
    ),
  ]..sort((a, b) => (a['on'] as String).compareTo(b['on'] as String));

  List<Map<String, dynamic>> recorded = [
    recordedJson('e2', 'راتب ديسمبر', '2026-12-05', 2200000),
    recordedJson('e1', 'بنزين', '2026-12-20', -63000),
  ];

  static int _worth(Map<String, dynamic> one) {
    if (one['counts'] != true || one['worth'] == null) return 0;
    final amount = (one['worth'] as Map)['amount'] as int;
    return one['direction'] == 'in' ? amount : -amount;
  }

  String _to(int months) {
    final to = DateTime.parse('${day}T00:00:00Z');
    return DateTime.utc(to.year, to.month + months, to.day).toIso8601String().substring(0, 10);
  }

  Map<String, dynamic>? _nextIncome(List<Map<String, dynamic>> all, String after, String to) {
    final found = all.where(
      (one) =>
          one['group'] == 'income' &&
          (one['on'] as String).compareTo(after) > 0 &&
          (one['on'] as String).compareTo(to) <= 0,
    );
    return found.isEmpty ? null : {'on': found.first['on'], 'title': found.first['title']};
  }

  Map<String, dynamic> safe(bool isHome) {
    final all = isHome ? movements : const <Map<String, dynamic>>[];
    final income = _nextIncome(all, day, _to(12));
    final now = DateTime.parse('${day}T00:00:00Z');
    final until = income == null
        ? DateTime.utc(now.year, now.month + 1, 0).toIso8601String().substring(0, 10)
        : income['on'] as String;
    final out = [
      ...all.where(
        (one) => one['direction'] == 'out' && one['counts'] == true && (one['on'] as String).compareTo(until) <= 0,
      ),
    ];
    int sum(Iterable<Map<String, dynamic>> list) => list.fold(0, (sum, one) => sum - _worth(one));
    final amount = (isHome ? inAccounts : 0) - sum(out);
    return {
      'amount': money(amount),
      'in_accounts': money(isHome ? inAccounts : 0),
      'goes_out': money(sum(out)),
      'groups': [
        for (final group in {for (final one in out) one['group']})
          {
            'group': group,
            'amount': money(sum(out.where((one) => one['group'] == group))),
            'count': out.where((one) => one['group'] == group).length,
          },
      ],
      'until': {'on': until, 'reason': income == null ? 'month_end' : 'income', 'title': income?['title']},
      'days': daysBetween(day, until) + (income == null ? 1 : 0),
      'per_day': money(0),
      'waiting_income': [
        ...all.where((one) => one['group'] == 'income' && (one['planned_on'] as String).compareTo(day) <= 0),
      ],
      'coming_up': all.take(5).toList(),
      'missing_currencies': missing,
    };
  }

  List<(String, int)> _balances(List<Map<String, dynamic>> all, String to) {
    var balance = inAccounts;
    final points = <(String, int)>[];
    for (var on = day; on.compareTo(to) <= 0; on = addDays(on, 1)) {
      balance += all.where((one) => one['on'] == on).fold(0, (sum, one) => sum + _worth(one));
      points.add((on, balance));
    }
    return points;
  }

  Map<String, dynamic> _lowest(List<(String, int)> points, List<Map<String, dynamic>> all, String to) {
    final least = points.reduce((low, point) => point.$2 < low.$2 ? point : low);
    return {'on': least.$1, 'balance': money(least.$2), 'next_income': _nextIncome(all, least.$1, to)};
  }

  Map<String, dynamic> forecast(int months, bool isHome) {
    final all = isHome ? movements : const <Map<String, dynamic>>[];
    final to = _to(months);
    final points = _balances(all, to);
    return {
      'from': day,
      'to': to,
      'in_accounts': money(inAccounts),
      'points': [
        for (final (on, balance) in points) {'on': on, 'balance': money(balance)},
      ],
      'lowest': _lowest(points, all, to),
      'months': [
        for (final month in {for (final (on, _) in points) monthOf(on)})
          {
            'month': month,
            'money_in': money(_moved(all, month, to, isIn: true)),
            'money_out': money(_moved(all, month, to, isIn: false)),
            'everyday': money(0),
            'balance': money(points.lastWhere((point) => monthOf(point.$1) == month).$2),
          },
      ],
      'everyday': null,
      'missing_currencies': missing,
    };
  }

  int _moved(List<Map<String, dynamic>> all, String month, String to, {required bool isIn}) => all
      .where(
        (one) =>
            monthOf(one['on'] as String) == month &&
            (one['on'] as String).compareTo(to) <= 0 &&
            (one['direction'] == 'in') == isIn,
      )
      .fold(0, (sum, one) => sum + _worth(one).abs());

  // What is tried ---------------------------------------------------------------------------------------------------------

  Map<String, dynamic> scenarioView(List<dynamic> adjustments, int months) {
    final to = _to(months);
    final ignored = <Map<String, dynamic>>[];
    var changed = [...movements];
    Map<String, dynamic> extra(String on, Map<String, dynamic> amount, {bool isIn = false}) => movementJson(
      on,
      (amount['amount'] as int) * (isIn ? 1 : -1),
      group: 'other',
      kind: 'expense',
      record: ('transaction', 'try'),
    );
    for (final (index, one) in adjustments.cast<Map<String, dynamic>>().indexed) {
      bool isOf(Map<String, dynamic> movement) => movement['scheduled_item_id'] == one['item_id'];
      switch (one['type']) {
        case 'purchase' when (one['on'] as String).compareTo(day) < 0:
          ignored.add({'index': index, 'reason': 'day_passed'});
        case 'purchase':
          changed.add(extra(one['on'] as String, one['amount'] as Map<String, dynamic>));
        case 'monthly':
          final from = DateTime.parse('${one['on']}T00:00:00Z');
          for (var count = 0; count < 13; count++) {
            changed.add(
              extra(
                DateTime.utc(from.year, from.month + count, from.day).toIso8601String().substring(0, 10),
                one['amount'] as Map<String, dynamic>,
                isIn: one['direction'] == 'in',
              ),
            );
          }
        case _ when !changed.any(isOf):
          ignored.add({'index': index, 'reason': 'item_missing'});
        case 'leave_out':
          changed = [...changed.where((movement) => !isOf(movement))];
        default:
          changed = [
            for (final movement in changed)
              isOf(movement) && monthOf(movement['on'] as String).compareTo(one['from'] as String) >= 0
                  ? {...movement, 'worth': one['amount']}
                  : movement,
          ];
      }
    }
    final (before, after) = (_balances(movements, to), _balances(changed, to));
    final (lowest, lowestAfter) = (_lowest(before, movements, to), _lowest(after, changed, to));
    int amount(Map<String, dynamic> lowest) => (lowest['balance'] as Map)['amount'] as int;
    return {
      'from': day,
      'to': to,
      'points': [
        for (final (index, (on, balance)) in before.indexed)
          {'on': on, 'balance': money(balance), 'with_changes': money(after[index].$2)},
      ],
      'lowest': lowest,
      'lowest_with_changes': lowestAfter,
      'difference': {
        'lowest': money(amount(lowestAfter) - amount(lowest)),
        'end': money(after.last.$2 - before.last.$2),
      },
      'everyday': null,
      'ignored': ignored,
      'missing_currencies': missing,
    };
  }

  Map<String, dynamic> _scenario(Map<String, dynamic> scenario) => {
    'outcome': null,
    'items': [
      for (final one in (scenario['adjustments'] as List).cast<Map<String, dynamic>>())
        for (final item in items)
          if (item['id'] == one['item_id']) {'id': item['id'], 'title': item['title']},
    ],
    'created_at': '2026-12-20T08:00:00Z',
    ...scenario,
  };

  Map<String, dynamic> listed(Map<String, dynamic> scenario, http.Request request) {
    final view = scenarioView(scenario['adjustments'] as List, _months(request));
    return {
      ..._scenario(scenario),
      'outcome': {'lowest': view['lowest_with_changes'], 'difference': view['difference'], 'ignored': view['ignored']},
    };
  }

  final _scenarioKeys = <String, String>{};

  /// What `POST` on [route] asks for is done, and nobody hears of it.
  void losesTheAnswer(String route) => api.on(route, (request) {
    _makers[route]!(request);
    return FakeApi.error(504, 'server_error', 'No.');
  });

  void answersAgain(String route) => api.on(route, _makers[route]!);

  late final _makers = {'POST /scenarios': _createScenario, 'POST /calendar-feeds': makeFeed};

  /// How many were really made.
  int get triesMade => _scenarioKeys.length;

  http.Response _createScenario(http.Request request) {
    final id = _scenarioKeys.putIfAbsent(request.headers['Idempotency-Key']!, () {
      final id = 'try${_scenarioKeys.length + 1}';
      scenarios = [
        {
          ...jsonDecode(request.body) as Map<String, dynamic>,
          'id': id,
          'can': {'update': true, 'delete': true},
        },
        ...scenarios,
      ];
      knowsScenario(id);
      return id;
    });
    return _data(_scenario(scenarios.firstWhere((one) => one['id'] == id)), 201);
  }

  void knowsScenario(String id) {
    http.Response one(http.Response Function(Map<String, dynamic> scenario) answer) {
      final found = scenarios.where((scenario) => scenario['id'] == id).firstOrNull;
      return found == null ? FakeApi.error(404, 'not_found', 'Not found.') : answer(found);
    }

    api
      ..on(
        'GET /scenarios/$id/forecast',
        (request) => one((scenario) => _data(scenarioView(scenario['adjustments'] as List, _months(request)))),
      )
      ..on(
        'PATCH /scenarios/$id',
        (request) => one((scenario) {
          final now = {...scenario, ...jsonDecode(request.body) as Map<String, dynamic>};
          scenarios = [for (final other in scenarios) other['id'] == id ? now : other];
          return _data(_scenario(now));
        }),
      )
      ..on(
        'DELETE /scenarios/$id',
        (_) => one((scenario) {
          scenarios = [...scenarios.where((other) => other['id'] != id)];
          return http.Response('', 204);
        }),
      );
  }

  // The calendar ----------------------------------------------------------------------------------------------------------

  Map<String, dynamic> calendar(String from, String to, bool isHome) {
    final all = [
      if (isHome) ...recorded,
      if (isHome)
        for (final one in movements) {'is_done': false, ...one},
    ].where((one) => (one['on'] as String).compareTo(from) >= 0 && (one['on'] as String).compareTo(to) <= 0);
    Map<String, dynamic> still(bool isIn) => money(
      all
          .where((one) => one['is_done'] != true && (one['direction'] == 'in') == isIn)
          .fold(0, (sum, one) => sum + _worth(one).abs()),
    );
    return {
      'from': from,
      'to': to,
      'today': day,
      'still_in': still(true),
      'still_out': still(false),
      'days': [
        for (final on in {for (final one in all) one['on'] as String}.toList()..sort())
          {
            'on': on,
            'entries': all.where((one) => one['on'] == on).take(5).toList(),
            'more': (all.where((one) => one['on'] == on).length - 5).clamp(0, 99),
          },
      ],
      'missing_currencies': missing,
    };
  }

  /// The secret part of the address of every feed.
  static const feedSecret = 's3cret-feed';

  http.Response makeFeed(http.Request request) {
    final id = 'feed${feeds.length + 1}';
    feeds = [feedJson(id, jsonDecode(request.body) as Map<String, dynamic>), ...feeds];
    knowsFeed(id);
    return FakeApi.jsonResponse({
      'data': feeds.first,
      'meta': {'url': 'https://api.example.com/calendar/$id-$feedSecret.ics'},
    }, 201);
  }

  static Map<String, dynamic> feedJson(String id, [Map<String, dynamic> fields = const {}]) => {
    'id': id,
    'name': 'هاتفي',
    'include': ['in', 'out', 'dues'],
    'shows_amounts': false,
    'can': {'update': true, 'delete': true},
    'created_at': '2026-12-01T08:00:00Z',
    ...fields,
  };

  void knowsFeed(String id) => api.on('DELETE /calendar-feeds/$id', (_) {
    if (!feeds.any((feed) => feed['id'] == id)) return FakeApi.error(404, 'not_found', 'Not found.');
    feeds = [...feeds.where((feed) => feed['id'] != id)];
    return http.Response('', 204);
  });
}
