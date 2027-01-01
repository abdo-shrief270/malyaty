import 'dart:convert';

import 'package:http/http.dart' as http;

import '../projects/support.dart';

export '../projects/support.dart';

const holdingRights = ['holdings.view', 'holdings.create', 'holdings.update', 'holdings.delete', 'holdings.manage'];
const ownerRights = [...workRights, ...holdingRights, 'scheduled.view', 'scheduled.create', 'multi_currency.manage'];
const ownerViewerRights = [...workViewerRights, 'holdings.view'];

const gramPrice = 620000;

/// One holding as the API gives it. What it is worth follows from its type, as there.
Map<String, dynamic> holdingJson(
  String id,
  String type,
  String name, {
  int? worth = 120000000,
  String currency = 'EGP',
  String? basis,
  String? day = '2026-10-04',
  String? grams,
  int? karat,
  int? paid,
  String? since,
  String? rate,
  String? until,
  Map<String, dynamic>? payout,
  bool private = false,
  bool forZakat = false,
  String? ended,
  bool can = true,
}) => {
  'id': id,
  'type': type,
  'name': name,
  'visibility': private ? 'private' : 'workspace',
  'currency': currency,
  'worth': {
    'amount': worth == null ? null : money(worth, currency),
    'base': worth == null ? null : money(currency == 'EGP' ? worth : worth * 50),
    'basis': basis ?? (type == 'gold' ? 'price' : 'estimate'),
    'on': type == 'gold' && worth != null ? today : day,
    'price_per_gram': type == 'gold' && worth != null ? money(gramPrice) : null,
  },
  'grams': grams,
  'karat': karat,
  'purchase_amount': paid == null ? null : money(paid, currency),
  'purchased_on': since,
  'return_rate': rate,
  'matures_on': until,
  'payout': payout,
  'is_zakatable': forZakat,
  'is_archived': ended != null,
  'ended_on': ended,
  'can': {'update': can, 'delete': can, 'change_visibility': can},
  'created_at': '2026-01-10T08:00:00Z',
};

Map<String, dynamic> payoutJson({
  String frequency = 'monthly',
  int? amount = 225000,
  bool typed = false,
  String? next = '2027-01-10',
  Map<String, dynamic>? account = const {'id': 'salary', 'name': 'حساب الراتب'},
  String status = 'planned',
  String? plan = 'plan1',
}) => {
  'frequency': frequency,
  'amount': amount == null ? null : money(amount),
  'is_typed': typed,
  'next_on': next,
  'account': account,
  'status': status,
  'scheduled_item_id': plan,
};

Map<String, dynamic> owedJson(
  String kind,
  int amount, {
  String? id,
  String? name,
  String? person,
  String? account,
  String? day,
  int? left,
  int count = 1,
}) => {
  'kind': kind,
  'id': id,
  'name': name,
  'person': person,
  'account_type': account,
  'due_on': day,
  'payments_left': left,
  'count': count,
  'amount': money(amount),
};

Map<String, dynamic> priceJson(String metal, int karat, int? price, {bool own = false, String day = today}) => {
  'metal': metal,
  'karat': karat,
  'price_per_gram': price == null ? null : money(price),
  'price_on': price == null ? null : day,
  'source': price == null
      ? null
      : own
      ? 'own'
      : 'feed',
  'worth': null,
};

/// An API that remembers what somebody owns. The other workspace has nothing.
class OwnedHarness extends WorkHarness {
  OwnedHarness({super.language, super.permissions = ownerRights, super.fields, this.members = 1}) {
    final may = can('holdings.update');
    holdings = [
      holdingJson(
        'gold',
        'gold',
        'ذهب زينب',
        worth: 24800000,
        grams: '40.0000',
        karat: 21,
        paid: 20000000,
        since: '2024-03-10',
        forZakat: true,
        can: may,
      ),
      holdingJson(
        'cert',
        'certificate',
        'شهادة ادخار',
        worth: 15000000,
        basis: 'purchase',
        paid: 15000000,
        since: '2025-01-10',
        until: '2028-01-10',
        rate: '18',
        payout: payoutJson(),
        forZakat: true,
        can: may,
      ),
      holdingJson('car', 'vehicle', 'السيارة', worth: 47000000, can: may),
      holdingJson('sold', 'other', 'كاميرا قديمة', worth: 500000, ended: '2026-05-01', can: may),
    ];
    nav = [
      ...nav,
      if (can('holdings.view')) {'key': 'holdings', 'route': '/app/worth', 'icon': 'gem'},
    ];
    widgets = [
      if (can('holdings.view')) {'key': 'net_worth', 'size': 'md'},
    ];
    api
      ..on('GET /net-worth', (request) => FakeApi.jsonResponse({'data': netWorth(request)}))
      ..on('GET /net-worth/history', (request) => FakeApi.jsonResponse(worthHistory(request)))
      ..on('GET /metal-prices', (_) => FakeApi.jsonResponse({'data': prices}))
      ..on('PUT /metal-prices/override', _override)
      ..on('GET /holdings', (request) => FakeApi.jsonResponse(holdingPage(request)))
      ..on('POST /holdings', create);
    for (final holding in holdings) {
      knowsHolding(holding['id'] as String);
    }
  }

  /// How many people are in the workspace.
  final int members;

  late List<Map<String, dynamic>> holdings;

  List<Map<String, dynamic>> owes = [
    owedJson('scheduled', 2265000, id: 'loan', name: 'قسط الثلاجة', left: 7),
    owedJson('account', 475000, id: 'visa', name: 'بطاقة المشتريات', account: 'credit_card'),
    owedJson('due', 400000, id: 'due1', name: 'شركة النور', day: '2027-01-31'),
    owedJson('more', 100000, count: 3),
  ];
  Map<String, dynamic>? gained = {'amount': money(3120000), 'since': '2025-12-22'};
  List<String> missingCurrencies = [];
  List<Map<String, dynamic>> withoutPrice = [];
  List<String> leavesOut = [];
  List<Map<String, dynamic>> prices = [
    for (final (karat, price) in [(18, 531000), (21, gramPrice), (22, 649000), (24, 708000)])
      priceJson('gold', karat, price),
    priceJson('silver', 24, 8000),
  ];
  Map<String, List<Map<String, dynamic>>> valuations = {
    'car': [
      {'id': 'v1', 'valued_on': '2026-10-04', 'amount': money(47000000), 'created_at': '2026-10-04T08:00:00Z'},
      {'id': 'v2', 'valued_on': '2026-04-01', 'amount': money(50000000), 'created_at': '2026-04-01T08:00:00Z'},
    ],
  };

  @override
  Map<String, dynamic> capabilities(String workspace) => {
    ...super.capabilities(workspace),
    'limits': {
      'members': {'used': members, 'limit': null},
    },
  };

  Map<String, dynamic>? holdingOf(String id) => holdings.where((holding) => holding['id'] == id).firstOrNull;

  void changeHolding(String id, Map<String, dynamic> changes) => holdings = [
    for (final holding in holdings) holding['id'] == id ? {...holding, ...changes} : holding,
  ];

  int _base(Map<String, dynamic> holding) => ((holding['worth'] as Map)['base'] as Map?)?['amount'] as int? ?? 0;

  Map<String, dynamic> netWorth(http.Request request) {
    final mine = isHome(request);
    final now = [
      if (mine)
        for (final holding in holdings)
          if (holding['is_archived'] == false && (holding['worth'] as Map)['amount'] != null) holding,
    ]..sort((a, b) => _base(b) - _base(a));
    final lines = [
      if (mine) {'kind': 'accounts', 'count': 3, 'amount': money(10625000), 'holding': null},
      for (final holding in now)
        {'kind': holding['type'], 'count': 1, 'amount': money(_base(holding)), 'holding': holding},
    ];
    int sum(List<Map<String, dynamic>> lines) =>
        lines.fold(0, (sum, line) => sum + ((line['amount'] as Map)['amount'] as int));
    final debts = mine ? owes : const <Map<String, dynamic>>[];
    return {
      'on': today,
      'net': money(sum(lines) - sum(debts)),
      'assets': money(sum(lines)),
      'liabilities': money(sum(debts)),
      'change': mine ? gained : null,
      'owns': lines,
      'owes': debts,
      'missing_currencies': mine ? missingCurrencies : const <String>[],
      'without_price': mine ? withoutPrice : const <Object>[],
      'leaves_out': mine ? leavesOut : const <String>[],
    };
  }

  /// Thirteen months, up to today.
  List<int> nets = [
    911, 905, 902, 908, 900, 909, 913, 918, 915, 922, 930, 925, 943, //
  ];

  List<Map<String, dynamic>> get points => [
    for (final (at, net) in nets.indexed)
      {
        'on': '${2025 + (11 + at) ~/ 12}-${((11 + at) % 12 + 1).toString().padLeft(2, '0')}-22',
        'net': money(net * 100000),
        'assets': money((net + 31) * 100000),
        'liabilities': money(3100000),
      },
  ];

  Map<String, dynamic> worthHistory(http.Request request) => {
    'data': isHome(request) ? points : const <Object>[],
    'meta': {'currency': 'EGP', 'missing_currencies': missingCurrencies, 'without_price': withoutPrice},
  };

  Map<String, dynamic> holdingPage(http.Request request) {
    final query = request.url.queryParameters;
    return {
      'data': [
        if (isHome(request))
          for (final holding in holdings)
            if ('${holding['is_archived']}' == (query['filter[is_archived]'] ?? 'false') &&
                (query['filter[type]'] ?? holding['type']) == holding['type'])
              holding,
      ],
      'meta': {'next_cursor': null},
    };
  }

  @override
  List<Map<String, dynamic>> widgetsOf(http.Request request) {
    if (request.url.queryParameters['keys'] != 'net_worth') return super.widgetsOf(request);
    final now = netWorth(request);
    return [
      {
        'key': 'net_worth',
        'data': {
          for (final key in ['net', 'assets', 'liabilities', 'change', 'missing_currencies', 'without_price'])
            key: now[key],
          'points': isHome(request) ? points : const <Object>[],
        },
      },
    ];
  }

  http.Response oneHolding(String id, [int status = 200]) => switch (holdingOf(id)) {
    final holding? => FakeApi.jsonResponse({'data': holding}, status),
    null => FakeApi.error(404, 'not_found', 'Not found.'),
  };

  final _once = <String, String>{};

  /// How many holdings and estimates were really made.
  int get addedOnce => _once.length;

  /// Adds a holding, once for each key.
  http.Response create(http.Request request) {
    final body = jsonDecode(request.body) as Map<String, dynamic>;
    final id = _once.putIfAbsent(request.headers['Idempotency-Key']!, () {
      final id = 'made${_once.length + 1}';
      int? minor(String key) => (body[key] as Map?)?['amount'] as int?;
      final type = body['type'] as String;
      holdings = [
        ...holdings,
        holdingJson(
          id,
          type,
          body['name'] as String,
          worth: type == 'gold' ? 100 : minor('worth') ?? minor('purchase_amount'),
          currency: ((body['worth'] ?? body['purchase_amount']) as Map?)?['currency'] as String? ?? 'EGP',
          grams: body['grams'] as String?,
          karat: body['karat'] as int?,
          paid: minor('purchase_amount'),
          private: body['visibility'] == 'private',
        ),
      ];
      knowsHolding(id);
      return id;
    });
    return oneHolding(id, 201);
  }

  http.Response _override(http.Request request) {
    final body = jsonDecode(request.body) as Map<String, dynamic>;
    final price = body['price_per_gram'] as Map?;
    final now = priceJson(
      body['metal'] as String,
      body['karat'] as int,
      price?['amount'] as int? ?? gramPrice,
      own: price != null,
    );
    prices = [
      for (final known in prices) known['metal'] == now['metal'] && known['karat'] == now['karat'] ? now : known,
    ];
    withoutPrice = [];
    return FakeApi.jsonResponse({'data': now});
  }

  /// Notes an estimate, once for each key.
  http.Response value(String id, http.Request request) {
    final body = jsonDecode(request.body) as Map<String, dynamic>;
    _once.putIfAbsent(request.headers['Idempotency-Key']!, () {
      final day = body['valued_on'] as String? ?? today;
      valuations[id] = [
        {'id': 'v${_once.length + 9}', 'valued_on': day, 'amount': body['amount'], 'created_at': '${day}T08:00:00Z'},
        ...valuations[id] ?? const [],
      ];
      changeHolding(id, {
        'worth': {...holdingOf(id)!['worth'] as Map, 'amount': body['amount'], 'base': body['amount'], 'on': day},
      });
      return id;
    });
    return FakeApi.jsonResponse({
      'data': valuations[id]!.first,
      'meta': {'holding': holdingOf(id)},
    }, 201);
  }

  /// Lets the API answer for the holding [id].
  void knowsHolding(String id) => api
    ..on(
      'GET /holdings/$id',
      (request) => isHome(request) ? oneHolding(id) : FakeApi.error(404, 'not_found', 'Not found.'),
    )
    ..on('PATCH /holdings/$id', (request) {
      final body = jsonDecode(request.body) as Map<String, dynamic>;
      final ends = body['is_archived'];
      final payout = holdingOf(id)!['payout'] as Map<String, dynamic>?;
      changeHolding(id, {
        for (final MapEntry(:key, :value) in body.entries)
          if (!key.startsWith('payout_') && key != 'plan_payouts') key: value,
        if (ends == true) 'ended_on': body['ended_on'] ?? today,
        if (ends == false) 'ended_on': null,
        if (body['plan_payouts'] == true) 'payout': {...payout!, 'status': 'planned', 'scheduled_item_id': 'plan1'},
      });
      return oneHolding(id);
    })
    ..on('DELETE /holdings/$id', (_) {
      holdings = [...holdings.where((holding) => holding['id'] != id)];
      return http.Response('', 204);
    })
    ..on(
      'GET /holdings/$id/valuations',
      (_) => FakeApi.jsonResponse({
        'data': valuations[id] ?? const <Object>[],
        'meta': {'next_cursor': null},
      }),
    )
    ..on('POST /holdings/$id/valuations', (request) => value(id, request));
}
