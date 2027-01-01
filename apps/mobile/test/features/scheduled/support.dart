import 'dart:convert';

import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:malyaty/features/scheduled/scheduled_feature.dart';

import '../../support/fakes.dart';
import '../transactions/support.dart';

export '../../support/fakes.dart' show FakeApi;
export '../../support/harness.dart' show goBack, scrollTo, tapVisible, type;
export '../transactions/support.dart'
    show allRights, byKey, fill, inside, money, t, tapKey, tapText, today, viewerRights, waitForMessage;

const scheduledRights = ['scheduled.view', 'scheduled.create', 'scheduled.update', 'scheduled.delete'];
const everyRight = [...scheduledRights, ...allRights];

/// Sample answers of `packages/contracts/openapi/scheduled.yaml`.
Map<String, dynamic> itemJson(
  String id,
  String title, {
  String kind = 'recurring_expense',
  String? direction,
  int amount = 800000,
  String currency = 'EGP',
  Map<String, dynamic>? account,
  Map<String, dynamic>? category,
  Map<String, dynamic>? contact,
  Map<String, dynamic> schedule = const {},
  String? nextOn = '2027-01-01',
  String mode = 'confirm',
  String status = 'active',
  bool private = false,
  bool can = true,
}) => {
  'id': id,
  'kind': kind,
  'direction': direction ?? (kind == 'salary' || kind == 'recurring_income' ? 'inflow' : 'outflow'),
  'title': title,
  'amount': money(amount, currency),
  'amount_is_estimate': kind == 'variable_bill',
  'account': account ?? {'id': 'salary', 'name': 'حساب الراتب', 'type': 'bank'},
  'category': category,
  'contact': contact,
  'schedule': {
    'frequency': 'monthly',
    'interval': 1,
    'starts_on': '2026-10-01',
    'ends_on': null,
    'total_occurrences': null,
    'last_on': null,
    'continues_on': '2027-01-01',
    ...schedule,
  },
  'next_on': nextOn,
  'posting_mode': mode,
  'status': status,
  'visibility': private ? 'private' : 'workspace',
  'can': {'update': can, 'pause': can && status == 'active', 'resume': can && status == 'paused', 'delete': can},
  'created_at': '2026-10-01T08:00:00Z',
};

/// One day of [item]. Its status follows from the day, unless it is given.
Map<String, dynamic> dayJson(
  String id,
  Map<String, dynamic> item,
  String dueOn, {
  String? status,
  String? problem,
  Map<String, dynamic>? transaction,
  bool hidden = false,
  bool can = true,
}) {
  final now =
      status ??
      (dueOn.compareTo(today) < 0
          ? 'overdue'
          : dueOn == today
          ? 'due'
          : 'upcoming');
  final isOpen = now != 'posted' && now != 'skipped';
  return {
    'id': id,
    'item': {
      for (final key in ['id', 'kind', 'direction', 'title', 'posting_mode', 'amount_is_estimate', 'account'])
        key: item[key],
    },
    'due_on': dueOn,
    'amount': item['amount'],
    'status': now,
    'problem': problem,
    'transaction': transaction,
    'transaction_is_hidden': hidden,
    'can': {'confirm': can && isOpen && !hidden, 'skip': can && isOpen, 'reopen': can && now == 'skipped'},
  };
}

Map<String, dynamic> dayEntry(String id, {int amount = 810000, String status = 'posted', String day = '2026-11-02'}) =>
    {'id': id, 'status': status, 'account_id': 'salary', 'amount': money(amount), 'occurred_on': day};

/// The harness with an API that remembers what repeats and its days.
class ScheduledHarness extends EntriesHarness {
  ScheduledHarness({super.language, super.permissions = everyRight, this.members}) {
    final can = permissions.contains('scheduled.update');
    final rent = itemJson('rent', 'الإيجار', category: home, can: can);
    final power = itemJson(
      'power',
      'الكهرباء',
      kind: 'variable_bill',
      amount: 65000,
      account: cash,
      nextOn: today,
      schedule: {'starts_on': '2026-11-22', 'continues_on': today},
      can: can,
    );
    final internet = itemJson(
      'internet',
      'الإنترنت',
      kind: 'subscription',
      amount: 45000,
      mode: 'auto',
      nextOn: '2027-01-05',
      schedule: {
        'frequency': 'custom',
        'interval': 30,
        'starts_on': '2027-01-05',
        'total_occurrences': 12,
        'last_on': '2027-12-01',
        'continues_on': '2027-01-05',
      },
      can: can,
    );
    final gym = itemJson(
      'gym',
      'النادي',
      status: 'paused',
      private: true,
      account: {'id': 'wallet', 'name': 'محفظة الهاتف', 'type': 'wallet'},
      can: can,
    );
    final salary = itemJson(
      'pay',
      'الراتب',
      kind: 'salary',
      amount: 2500000,
      mode: 'auto',
      nextOn: '2026-12-27',
      schedule: {'starts_on': '2026-10-27', 'continues_on': '2026-12-27'},
      can: can,
    );
    items = [rent, power, internet, gym, salary];
    days = [
      dayJson('rent-oct', rent, '2026-10-01', status: 'skipped', can: can),
      dayJson('rent-nov', rent, '2026-11-01', status: 'posted', transaction: dayEntry('e1'), can: can),
      dayJson('rent-dec', rent, '2026-12-01', can: can),
      dayJson('power-dec', power, today, can: can),
      dayJson('pay-dec', salary, '2026-12-27', can: can),
      dayJson('rent-jan', rent, '2027-01-01', can: can),
      dayJson('gym-jan', gym, '2027-01-01', can: can),
      dayJson('rent-feb', rent, '2027-02-01', can: can),
    ];
    _serve();
  }

  /// How many members the workspace has. Null when the capabilities do not say.
  final int? members;

  late List<Map<String, dynamic>> items;
  late List<Map<String, dynamic>> days;

  /// What the preview answers.
  Map<String, dynamic> preview = {
    'days': ['2027-01-01', '2027-02-01', '2027-03-01', '2027-04-01'],
    'count': null,
    'last_on': null,
  };

  bool _isHere(http.Request request) => request.headers['X-Workspace-Id'] == '01WSHOME';

  @override
  Map<String, dynamic> capabilities(String workspace) {
    final base = super.capabilities(workspace);
    return {
      ...base,
      'nav': [
        ...base['nav'] as List,
        {'key': 'scheduled', 'route': '/app/scheduled', 'icon': 'calendar-clock'},
      ],
      'widgets': [
        {'key': 'upcoming', 'size': 'md'},
      ],
      'limits': members == null
          ? <String, dynamic>{}
          : {
              'members': {'used': members, 'limit': 5},
            },
    };
  }

  Map<String, dynamic> itemOf(String id) => items.firstWhere((item) => item['id'] == id);
  Map<String, dynamic> dayOf(String id) => days.firstWhere((day) => day['id'] == id);

  void changeItem(String id, Map<String, dynamic> changes) => items = [
    for (final item in items) item['id'] == id ? {...item, ...changes} : item,
  ];

  void changeDay(String id, Map<String, dynamic> changes) => days = [
    for (final day in days) day['id'] == id ? {...day, ...changes} : day,
  ];

  static http.Response _one(Map<String, dynamic> data, [int status = 200]) =>
      FakeApi.jsonResponse({'data': data}, status);

  /// [found] from the cursor, as many as were asked for.
  static http.Response _page(http.Request request, List<Map<String, dynamic>> found) {
    final query = request.url.queryParameters;
    final from = int.parse(query['cursor'] ?? '0');
    final limit = int.parse(query['limit'] ?? '50');
    final more = found.length > from + limit;
    return FakeApi.jsonResponse({
      'data': [...found.skip(from).take(limit)],
      'meta': {'next_cursor': more ? '${from + limit}' : null},
    });
  }

  void _serve() {
    api
      ..on('GET /scheduled-items', (request) {
        final direction = request.url.queryParameters['filter[direction]'];
        return _page(request, [
          if (_isHere(request))
            for (final item in items)
              if (item['direction'] == (direction ?? item['direction'])) item,
        ]);
      })
      ..on('POST /scheduled-items/preview', (_) => _one(preview))
      ..on('GET /scheduled-occurrences', (request) {
        final query = request.url.queryParameters;
        final statuses = query['filter[status]']!.replaceFirst('open', 'upcoming,due,overdue').split(',');
        final found = [
          if (_isHere(request))
            for (final day in days)
              if (statuses.contains(day['status']) &&
                  (query['filter[scheduled_item_id]'] ?? (day['item'] as Map)['id']) == (day['item'] as Map)['id'] &&
                  (day['due_on'] as String).compareTo(query['filter[due_on][to]'] ?? '9999') <= 0)
                day,
        ]..sort((a, b) => (a['due_on'] as String).compareTo(b['due_on'] as String));
        return _page(request, query['sort'] == '-due_on' ? found.reversed.toList() : found);
      })
      ..on('GET /dashboard', (request) {
        final open = [
          if (_isHere(request))
            for (final day in days)
              if (const ['upcoming', 'due', 'overdue'].contains(day['status']) &&
                  (day['due_on'] as String).compareTo('2027-01-22') <= 0)
                day,
        ];
        return FakeApi.jsonResponse({
          'widgets': [
            {
              'key': 'upcoming',
              'data': {'occurrences': open.take(5).toList(), 'count': open.length},
            },
          ],
        });
      });
    for (final item in items) {
      knowsItem(item['id'] as String);
    }
    for (final day in days) {
      _knowsDay(day['id'] as String);
    }
    final made = <String, String>{};
    api.on('POST /scheduled-items', (request) {
      final id = made.putIfAbsent(request.headers['Idempotency-Key']!, () {
        final id = 'new${made.length + 1}';
        items = [...items, _made(id, jsonDecode(request.body) as Map<String, dynamic>)];
        knowsItem(id);
        return id;
      });
      return _one(itemOf(id), 201);
    });
    _items = made;
  }

  late final Map<String, String> _items;

  /// How many items were really added.
  int get added => _items.length;

  Map<String, dynamic> _made(String id, Map<String, dynamic> body) {
    final amount = body['amount'] as Map<String, dynamic>;
    final place = places.firstWhere((place) => place['id'] == body['account_id']);
    return itemJson(
      id,
      body['title'] as String,
      kind: body['kind'] as String,
      amount: amount['amount'] as int,
      currency: amount['currency'] as String,
      account: {
        for (final key in ['id', 'name', 'type']) key: place[key],
      },
      mode: body['posting_mode'] as String,
      schedule: body['schedule'] as Map<String, dynamic>,
      nextOn: (body['schedule'] as Map)['starts_on'] as String,
      private: place['visibility'] == 'private',
    );
  }

  /// Lets the API answer for the item [id].
  void knowsItem(String id) {
    http.Response move(String status) {
      final fresh = itemJson(id, '', status: status);
      changeItem(id, {'status': status, 'can': fresh['can']});
      return _one(itemOf(id));
    }

    api
      ..on(
        'GET /scheduled-items/$id',
        (request) => _isHere(request) && items.any((item) => item['id'] == id)
            ? _one(itemOf(id))
            : FakeApi.error(404, 'not_found', 'Not found.'),
      )
      ..on('POST /scheduled-items/$id/pause', (_) => move('paused'))
      ..on('POST /scheduled-items/$id/resume', (_) => move('active'))
      ..on('PATCH /scheduled-items/$id', (request) {
        apply(id, jsonDecode(request.body) as Map<String, dynamic>);
        return _one(itemOf(id));
      })
      ..on('DELETE /scheduled-items/$id', (_) {
        remove(id);
        return http.Response('', 204);
      });
  }

  void remove(String id) {
    items = [...items.where((item) => item['id'] != id)];
    days = [...days.where((day) => (day['item'] as Map)['id'] != id)];
  }

  /// What a change of the item [id] does.
  void apply(String id, Map<String, dynamic> body) => changeItem(id, {
    for (final key in ['title', 'kind', 'amount', 'posting_mode'])
      if (body.containsKey(key)) key: body[key],
    if (body['schedule'] case final Map<String, dynamic> schedule)
      'schedule': {...itemOf(id)['schedule'] as Map<String, dynamic>, ...schedule},
  });

  /// What answering "it was paid" does to the day [id].
  void pay(String id, Map<String, dynamic> body) {
    final day = dayOf(id);
    final due = day['due_on'] as String;
    changeDay(id, {
      'status': 'posted',
      'transaction': {
        ...dayEntry('e1', day: body['occurred_on'] as String? ?? (due.compareTo(today) > 0 ? today : due)),
        'amount': body['amount'] ?? day['amount'],
        'account_id': body['account_id'] ?? ((day['item'] as Map)['account'] as Map)['id'],
      },
      'can': {'confirm': false, 'skip': false, 'reopen': false},
    });
  }

  void _knowsDay(String id) => api
    ..on('POST /scheduled-occurrences/$id/confirm', (request) {
      pay(id, request.body.isEmpty ? const {} : jsonDecode(request.body) as Map<String, dynamic>);
      return _one(dayOf(id));
    })
    ..on('POST /scheduled-occurrences/$id/skip', (_) {
      changeDay(id, {
        'status': 'skipped',
        'can': {'confirm': false, 'skip': false, 'reopen': true},
      });
      return _one(dayOf(id));
    })
    ..on('POST /scheduled-occurrences/$id/reopen', (_) {
      changeDay(id, {
        'status': 'upcoming',
        'can': {'confirm': true, 'skip': true, 'reopen': false},
      });
      return _one(dayOf(id));
    });

  /// Starts the app and opens what repeats.
  Future<void> openRepeating(WidgetTester tester, {bool small = false}) async {
    await pump(tester, small: small);
    await tester.tap(byKey('nav-scheduled'));
    await tester.pumpAndSettle();
  }

  /// Starts the app and opens the item [id].
  Future<void> openItem(WidgetTester tester, String id, {bool small = false}) =>
      start(tester, (context) => openScheduledItem(context, id), small: small);
}
