import 'dart:convert';

import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:malyaty/features/shared_expenses/domain/division.dart';
import 'package:material_ui/material_ui.dart' show RichText, SizedBox;

import '../../support/fakes.dart';
import '../contacts/support.dart' show dueJson, inBaseJson, totalsJson;
import '../transactions/support.dart';

export '../../support/fakes.dart' show FakeApi;
export '../../support/harness.dart' show background, foreground, goBack, scrollTo, tapVisible, type;
export '../contacts/support.dart' show dueJson;
export '../transactions/support.dart'
    show EntriesHarness, accountJson, byKey, entryJson, fill, inside, money, search, t, tapKey, tapText, today;

const peopleRights = [
  'people_ledger.view',
  'people_ledger.create',
  'people_ledger.delete',
  'shared_expenses.view',
  'shared_expenses.create',
  'shared_expenses.update',
  'shared_expenses.delete',
  'dues.view',
  'dues.create',
  'dues.update',
  'dues.delete',
  'tenancy.view',
  ...allRights,
];

/// Whoever only looks.
const lookingRights = [
  'people_ledger.view',
  'shared_expenses.view',
  'dues.view',
  'transactions.view',
  'accounts.view',
  'categories.view',
  'contacts.view',
  'tenancy.view',
];

final names = {'mona': 'منى السيد', 'nour': 'شركة النور', 'omar': 'عمر خالد'};

/// What the phone may never lose: who, how much and where the money went.
typedef Body = Map<String, dynamic>;

Body loanJson(
  String id, {
  String contact = 'mona',
  String direction = 'lent',
  int amount = 200000,
  int settled = 0,
  int waiting = 0,
  String currency = 'EGP',
  String status = 'open',
  String? on,
  bool overdue = false,
  String? notes,

  /// Null for an old loan that moved nothing here.
  String? transaction = 'e1',
  bool hidden = false,
  List<Body> payments = const [],
  bool can = true,
}) {
  final open = status == 'open' || status == 'partial';
  final untouched = settled == 0 && waiting == 0;
  final due = dueJson(
    id,
    contact: contact,
    name: names[contact]!,
    direction: direction == 'lent' ? 'receivable' : 'payable',
    kind: 'loan',
    title: direction == 'lent' ? 'سلفة' : 'استلفت',
    amount: amount,
    settled: settled,
    waiting: waiting,
    payments: payments,
    currency: currency,
    status: status,
    on: on,
    overdue: overdue,
    notes: notes,
    update: can && open,
    settle: can && open && amount > settled + waiting,
    cancel: can && open && untouched && transaction == null,
    delete: can && open && untouched && transaction == null,
  );
  return {
    'id': id,
    'direction': direction,
    'due': due,
    'transaction': transaction == null
        ? null
        : {
            'is_hidden': hidden,
            'transaction_id': hidden ? null : transaction,
            'account': hidden ? null : {'id': 'cash', 'name': 'نقدية البيت', 'type': 'cash'},
            'amount': hidden ? null : money(amount, currency),
            'occurred_on': hidden ? null : '2026-12-10',
            'status': hidden ? null : 'posted',
          },
    'can': {'cancel': can && status != 'cancelled' && untouched && !hidden},
  };
}

typedef Part = ({String? contact, int amount, String? percent, int settled, int waiting, bool overdue});

Part part(String? contact, int amount, {String? percent, int settled = 0, int waiting = 0, bool overdue = false}) =>
    (contact: contact, amount: amount, percent: percent, settled: settled, waiting: waiting, overdue: overdue);

const eatingOut = {'id': 'food', 'name': 'الطعام', 'icon': 'utensils', 'color': '#C2410C'};

/// A shared cost as the API gives it. What it allows follows from what is paid of it and from [can], as there.
Body splitJson(
  String id, {
  String title = 'عشاء على النيل',
  String method = 'equal',
  List<Part>? parts,
  String currency = 'EGP',
  String? group,
  String? on,
  Body? category = eatingOut,
  String day = '2026-12-20',
  String transaction = 'e1',
  String account = 'cash',
  bool can = true,
}) {
  final all = parts ?? [part(null, 45000), part('mona', 45000), part('nour', 45000)];
  final others = all.where((one) => one.contact != null);
  final total = all.fold(0, (sum, one) => sum + one.amount);
  final back = others.fold(0, (sum, one) => sum + one.amount);
  final left = others.fold(0, (sum, one) => sum + one.amount - one.settled);
  final untouched = all.every((one) => one.settled + one.waiting == 0);
  return {
    'id': id,
    'title': title,
    'group_label': group,
    'split_method': method,
    'category': category,
    'due_on': on,
    'total': money(total, currency),
    'own_part': money(total - back, currency),
    'others_part': money(back, currency),
    'still_owed': money(left, currency),
    'status': left == 0 ? 'settled' : 'open',
    'transaction': {
      'id': transaction,
      'account': {'id': account, 'name': 'نقدية البيت', 'type': 'cash'},
      'occurred_on': day,
      'description': title,
    },
    'shares': [
      for (final one in all)
        {
          'contact': one.contact == null ? null : {'id': one.contact, 'name': names[one.contact]},
          'amount': money(one.amount, currency),
          'percent': one.percent,
          'due': one.contact == null
              ? null
              : {
                  'id': '$id-${one.contact}',
                  'status': one.settled == 0
                      ? 'open'
                      : one.settled == one.amount
                      ? 'settled'
                      : 'partial',
                  'settled': money(one.settled, currency),
                  'waiting': money(one.waiting, currency),
                  'remaining': money(one.amount - one.settled, currency),
                  'is_overdue': one.overdue,
                },
        },
    ],
    'created_at': '2026-12-20T10:00:00Z',
    'can': {'update': can, 'delete': can && untouched, 'cancel_transaction': can && untouched},
  };
}

/// The harness of transactions with an API that also keeps loans and shared costs. Who owes whom follows from both, as
/// there, so a list that is not loaded again shows what was.
class PeopleHarness extends EntriesHarness {
  PeopleHarness({super.language, super.permissions = peopleRights}) {
    final can = permissions.contains('dues.update');
    loans = [
      loanJson('l1', on: '2026-12-15', overdue: true, can: can),
      loanJson(
        'l2',
        contact: 'nour',
        direction: 'borrowed',
        amount: 90000,
        settled: 30000,
        status: 'partial',
        can: can,
      ),
    ];
    splits = [
      splitJson('s1', can: can),
      splitJson(
        's2',
        title: 'شاليه الساحل',
        method: 'percent',
        parts: [
          part(null, 50000, percent: '50'),
          part('omar', 50000, percent: '50', settled: 50000),
        ],
        group: 'الساحل',
        day: '2026-12-01',
        transaction: 'e5',
        can: can,
      ),
    ];
    api
      ..on('GET /people-balances', (r) => FakeApi.jsonResponse(isHome(r) ? balances() : empty()))
      ..on('GET /dashboard', (r) {
        final shown = balances();
        return FakeApi.jsonResponse({
          'widgets': [
            {
              'key': 'people_balances',
              'data': isHome(r) && permissions.contains('dues.view')
                  ? shown
                  : permissions.contains('dues.view')
                  ? empty()
                  : null,
            },
          ],
        });
      })
      ..on('GET /loans', (r) {
        final who = r.url.queryParameters['filter[contact_id]'];
        return FakeApi.jsonResponse(
          _page([
            for (final loan in loans)
              if (who == null || _idOf((loan['due'] as Body)['contact']) == who) loan,
          ]),
        );
      })
      ..on('POST /loans', lend)
      ..on('GET /dues', (r) {
        final query = r.url.queryParameters;
        final statuses = query['filter[status]']?.split(',');
        final found = [
          for (final due in dues)
            if ((query['filter[contact_id]'] ?? _idOf(due['contact'])) == _idOf(due['contact']) &&
                (statuses == null || statuses.contains(due['status'])))
              due,
        ];
        return FakeApi.jsonResponse({
          ..._page(isHome(r) ? found : const []),
          'meta': {'next_cursor': null, 'totals': totalsJson()},
        });
      })
      ..on('GET /shared-expenses', (r) {
        final query = r.url.queryParameters;
        return FakeApi.jsonResponse(
          _page([
            if (isHome(r))
              for (final split in splits)
                if ((query['filter[status]'] ?? split['status']) == split['status'] &&
                    (query['filter[transaction_id]'] ?? _idOf(split['transaction'])) == _idOf(split['transaction']))
                  split,
          ]),
        );
      })
      ..on('POST /shared-expenses', split)
      ..on('GET /contacts', (r) {
        final search = r.url.queryParameters['filter[search]'] ?? '';
        return FakeApi.jsonResponse(
          _page([
            if (isHome(r))
              for (final MapEntry(key: id, value: name) in names.entries)
                if (name.contains(search)) EntriesHarness.contactJson(id, name),
          ]),
        );
      });
    for (final loan in loans) {
      knowsLoan(loan['id'] as String);
    }
    for (final split in splits) {
      knowsSplit(split['id'] as String);
    }
    for (final MapEntry(key: id, value: name) in names.entries) {
      api
        ..json('GET /contacts/$id', {'data': EntriesHarness.contactJson(id, name)})
        ..on('GET /contacts/$id/balance', (_) {
          List<Body> left(String way) => [
            for (final due in open)
              if (due.contact == id && due.way == way) money(due.amount - due.settled, due.currency),
          ];
          int sum(String way) => left(way).fold(0, (sum, one) => sum + (one['amount'] as int));
          return FakeApi.jsonResponse(
            inBaseJson(
              id,
              {'receivable': left('receivable'), 'payable': left('payable')},
              receivable: sum('receivable'),
              payable: sum('payable'),
            ),
          );
        });
    }
  }

  late List<Body> loans;
  late List<Body> splits;
  bool withWidget = false;

  /// How many people the workspace has.
  int members = 1;

  static bool isHome(http.Request r) => r.headers['X-Workspace-Id'] == '01WSHOME';
  static Object? _idOf(Object? named) => (named as Map?)?['id'];
  static Body _page(List<Body> data) => {
    'data': data,
    'meta': {'next_cursor': null},
  };

  @override
  Map<String, dynamic> capabilities(String workspace) {
    final all = super.capabilities(workspace);
    return {
      ...all,
      'nav': [
        ...all['nav'] as List,
        if (permissions.contains('people_ledger.view')) {'key': 'people', 'route': '/app/people', 'icon': 'handshake'},
        if (permissions.contains('shared_expenses.view'))
          {'key': 'shared_expenses', 'route': '/app/shared-expenses', 'icon': 'split'},
      ],
      'widgets': [
        if (withWidget) {'key': 'people_balances', 'size': 'md'},
      ],
      'quick_actions': ['loan.create', 'shared_expense.create'],
      'limits': {
        'members': {'used': members, 'limit': null, 'period': null},
      },
    };
  }

  // Who owes whom ------------------------------------------------------------------------------------------------------

  static Body empty() => {
    'data': <Object>[],
    'meta': {'next_cursor': null, 'totals': totalsJson()},
  };

  /// What somebody owes, or is owed, of everything that is open.
  Iterable<
    ({
      String contact,
      String way,
      String id,
      String kind,
      String title,
      int amount,
      int settled,
      String? on,
      bool late,
      String currency,
    })
  >
  get open sync* {
    for (final loan in loans) {
      final due = loan['due'] as Body;
      if (due['status'] != 'open' && due['status'] != 'partial') continue;
      yield (
        contact: _idOf(due['contact'])! as String,
        way: due['direction'] as String,
        id: due['id'] as String,
        kind: 'loan',
        title: due['title'] as String,
        amount: (due['amount'] as Map)['amount'] as int,
        settled: (due['settled'] as Map)['amount'] as int,
        on: due['due_on'] as String?,
        late: due['is_overdue'] as bool,
        currency: (due['amount'] as Map)['currency'] as String,
      );
    }
    for (final split in splits) {
      for (final share in split['shares'] as List) {
        final due = (share as Map)['due'] as Map?;
        if (due == null || due['status'] == 'settled') continue;
        yield (
          contact: _idOf(share['contact'])! as String,
          way: 'receivable',
          id: due['id'] as String,
          kind: 'shared_expense',
          title: split['title'] as String,
          amount: (share['amount'] as Map)['amount'] as int,
          settled: (due['settled'] as Map)['amount'] as int,
          on: split['due_on'] as String?,
          late: due['is_overdue'] as bool,
          currency: (share['amount'] as Map)['currency'] as String,
        );
      }
    }
  }

  /// Every due, of loans and of parts of shared costs.
  List<Body> get dues => [
    for (final loan in loans) loan['due'] as Body,
    for (final split in splits)
      for (final share in (split['shares'] as List).cast<Body>())
        if (share['due'] case final Map<String, dynamic> due)
          {
            ...dueJson(
              due['id'] as String,
              contact: _idOf(share['contact'])! as String,
              name: names[_idOf(share['contact'])]!,
              kind: 'shared_expense',
              title: split['title'] as String,
              amount: (share['amount'] as Map)['amount'] as int,
              settled: (due['settled'] as Map)['amount'] as int,
              status: due['status'] as String,
              on: split['due_on'] as String?,
            ),
            'origin': {'type': 'shared_expense', 'id': split['id']},
          },
  ];

  Body balances() {
    final all = open.toList();
    Body? side(String contact, String way) {
      final dues = [
        for (final due in all)
          if (due.contact == contact && due.way == way) due,
      ];
      if (dues.isEmpty) return null;
      final currencies = {for (final due in dues) due.currency};
      int sum(String currency, int Function(({int amount, int settled}) due) of) => dues
          .where((due) => due.currency == currency)
          .fold(0, (sum, due) => sum + of((amount: due.amount, settled: due.settled)));
      return {
        'remaining_in_base': money(sum('EGP', (due) => due.amount - due.settled)),
        'is_converted': false,
        'unconverted_currencies': [...currencies.where((code) => code != 'EGP')],
        'amounts': [
          for (final code in currencies)
            {
              'amount': money(sum(code, (due) => due.amount), code),
              'settled': money(sum(code, (due) => due.settled), code),
              'remaining': money(sum(code, (due) => due.amount - due.settled), code),
            },
        ],
        'due_on': ([for (final due in dues) ?due.on]..sort()).firstOrNull,
        'is_overdue': dues.any((due) => due.late),
        'count': dues.length,
        'dues': [
          for (final due in dues.take(5))
            {
              'id': due.id,
              'kind': due.kind,
              'title': due.title,
              'amount': money(due.amount, due.currency),
              'settled': money(due.settled, due.currency),
            },
        ],
      };
    }

    int total(String way) => all.where((due) => due.way == way).fold(0, (sum, due) => sum + due.amount - due.settled);
    return {
      'data': [
        for (final id in {for (final due in all) due.contact})
          {
            'contact': {'id': id, 'name': names[id]},
            'receivable': side(id, 'receivable'),
            'payable': side(id, 'payable'),
          },
      ],
      'meta': {'next_cursor': null, 'totals': totalsJson(receivable: total('receivable'), payable: total('payable'))},
    };
  }

  // Loans --------------------------------------------------------------------------------------------------------------

  final _made = <String, String>{};

  /// How many loans and splits were really recorded.
  int get recorded => _made.length;

  Body? loanOf(String id) => loans.where((one) => one['id'] == id).firstOrNull;
  void putLoan(Body loan) => loans = [
    for (final one in loans) one['id'] == loan['id'] ? loan : one,
    if (loanOf(loan['id'] as String) == null) loan,
  ];

  /// Like the API it answers the same key with the same loan.
  http.Response lend(http.Request r) {
    final id = _made.putIfAbsent(r.headers['Idempotency-Key']!, () {
      final body = jsonDecode(r.body) as Body;
      final amount = body['amount'] as Map;
      final id = 'new${_made.length + 1}';
      putLoan(
        loanJson(
          id,
          contact: body['contact_id'] as String,
          direction: body['direction'] as String,
          amount: amount['amount'] as int,
          currency: amount['currency'] as String,
          on: body['due_on'] as String?,
          notes: body['notes'] as String?,
          transaction: body['account_id'] == null ? null : 'e1',
        ),
      );
      knowsLoan(id);
      return id;
    });
    return FakeApi.jsonResponse({'data': loanOf(id)}, 201);
  }

  void knowsLoan(String id) {
    http.Response answer() => switch (loanOf(id)) {
      final loan? => FakeApi.jsonResponse({'data': loan}),
      null => FakeApi.error(404, 'not_found', 'Not found.'),
    };
    http.Response answerDue() => FakeApi.jsonResponse({'data': loanOf(id)!['due']});
    api
      ..on('GET /loans/$id', (_) => answer())
      ..on('GET /dues/$id', (_) => answerDue())
      ..on('POST /loans/$id/cancel', (_) {
        final now = loanOf(id)!;
        putLoan({
          ...now,
          'due': {
            ...now['due'] as Body,
            'status': 'cancelled',
            'remaining': money(0),
            'can': {'update': false, 'cancel': false, 'delete': false, 'settle': false},
          },
          'can': {'cancel': false},
        });
        return answer();
      })
      ..on('PATCH /dues/$id', (r) {
        final now = loanOf(id)!;
        putLoan({
          ...now,
          'due': {...now['due'] as Body, ...jsonDecode(r.body) as Body},
        });
        return answerDue();
      })
      ..on('POST /dues/$id/settle', (r) {
        final paid = ((jsonDecode(r.body) as Body)['amount'] as Map)['amount'] as int;
        final now = loanOf(id)!;
        final due = now['due'] as Body;
        final amount = (due['amount'] as Map)['amount'] as int;
        final settled = (due['settled'] as Map)['amount'] as int;
        putLoan(
          loanJson(
            id,
            contact: _idOf(due['contact'])! as String,
            direction: now['direction'] as String,
            amount: amount,
            settled: settled + paid,
            status: settled + paid == amount ? 'settled' : 'partial',
            payments: [_payment('p1', paid)],
          ),
        );
        return FakeApi.jsonResponse({
          'data': loanOf(id)!['due'],
          'meta': {'payment_id': 'p1'},
        }, 201);
      })
      ..on('DELETE /dues/$id/payments/p1', (_) {
        putLoan(loanJson(id));
        return http.Response('', 204);
      });
  }

  static Body _payment(String id, int amount) => {
    'id': id,
    'amount': money(amount),
    'occurred_on': today,
    'status': 'posted',
    'transaction_id': 'e2',
    'can': {'remove': true},
    'created_by': {'id': '01USER', 'name': 'Sara Adel'},
    'created_at': '2026-12-22T10:00:00Z',
  };

  // Shared costs -------------------------------------------------------------------------------------------------------

  Body? splitOf(String id) => splits.where((one) => one['id'] == id).firstOrNull;
  void putSplit(Body split) => splits = [
    if (splitOf(split['id'] as String) == null) split,
    for (final one in splits) one['id'] == split['id'] ? split : one,
  ];

  List<Part> _partsOf(Body body, int total) {
    final shares = (body['shares'] as List).cast<Body>();
    final amounts = switch (body['split_method']) {
      'exact' => [for (final one in shares) (one['amount'] as Map)['amount'] as int],
      'percent' => divideAmount(total, [for (final one in shares) readPercent(one['percent'] as String)!]),
      _ => divideAmount(total, [for (final _ in shares) 1]),
    };
    return [
      for (final (at, one) in shares.indexed)
        part(one['contact_id'] as String?, amounts[at], percent: one['percent'] as String?),
    ];
  }

  http.Response split(http.Request r) {
    final id = _made.putIfAbsent(r.headers['Idempotency-Key']!, () {
      final body = jsonDecode(r.body) as Body;
      final id = 'cut${_made.length + 1}';
      final of = (body['amount'] ?? entryOf(body['transaction_id'] as String)!['amount']) as Map;
      putSplit(
        splitJson(
          id,
          title: body['title'] as String,
          method: body['split_method'] as String,
          parts: _partsOf(body, of['amount'] as int),
          currency: of['currency'] as String,
          transaction: body['transaction_id'] as String? ?? 'e1',
          category: body['category_id'] == null ? null : eatingOut,
          day: body['occurred_on'] as String? ?? today,
        ),
      );
      knowsSplit(id);
      return id;
    });
    return FakeApi.jsonResponse({'data': splitOf(id)}, 201);
  }

  void knowsSplit(String id) {
    http.Response answer() => switch (splitOf(id)) {
      final split? => FakeApi.jsonResponse({'data': split}),
      null => FakeApi.error(404, 'not_found', 'Not found.'),
    };
    api
      ..on('GET /shared-expenses/$id', (_) => answer())
      ..on('PATCH /shared-expenses/$id', (r) {
        final body = jsonDecode(r.body) as Body;
        final now = splitOf(id)!;
        putSplit({
          ...now,
          if (body.containsKey('shares'))
            ...splitJson(
              id,
              method: body['split_method'] as String,
              parts: _partsOf(body, (now['total'] as Map)['amount'] as int),
            ),
          'title': body['title'] ?? now['title'],
          if (body.containsKey('category_id')) 'category': body['category_id'] == null ? null : eatingOut,
        });
        return answer();
      })
      ..on('DELETE /shared-expenses/$id', (_) {
        splits = [...splits.where((one) => one['id'] != id)];
        return http.Response('', 204);
      });
    for (final share in (splitOf(id)!['shares'] as List).cast<Map<String, dynamic>>()) {
      final due = share['due'] as Map?;
      if (due == null) continue;
      api.on('POST /dues/${due['id']}/settle', (r) {
        final paid = ((jsonDecode(r.body) as Body)['amount'] as Map)['amount'] as int;
        final who = _idOf(share['contact']);
        final now = splitOf(id)!;
        putSplit(
          splitJson(
            id,
            title: now['title'] as String,
            parts: [
              for (final one in (now['shares'] as List).cast<Body>())
                part(
                  _idOf(one['contact']) as String?,
                  (one['amount'] as Map)['amount'] as int,
                  settled: _idOf(one['contact']) == who ? paid : 0,
                ),
            ],
          ),
        );
        return FakeApi.jsonResponse({
          'data': {
            ...dueJson(
              due['id'] as String,
              contact: who! as String,
              name: names[who]!,
              kind: 'shared_expense',
              title: now['title'] as String,
              amount: (share['amount'] as Map)['amount'] as int,
              settled: paid,
              status: 'settled',
              payments: [_payment('p1', paid)],
            ),
            'origin': {'type': 'shared_expense', 'id': id},
          },
          'meta': {'payment_id': 'p1'},
        }, 201);
      });
    }
  }

  /// The next answer to [route] is lost after the API did what was asked.
  void losesAnswer(String route, http.Response Function(http.Request r) does) => api.on(route, (r) {
    does(r);
    api.on(route, does);
    throw http.ClientException('lost');
  });
}

/// Everything that is written in what has [key], without the marks that keep names and numbers in their direction.
String words(String key) => find
    .descendant(of: byKey(key), matching: find.byType(RichText), matchRoot: true)
    .evaluate()
    .map((element) => (element.widget as RichText).text.toPlainText())
    .join('\n')
    .replaceAll(RegExp('[\u2066-\u2069]'), '')
    .replaceAll('\u00A0', ' ');

/// The app goes away and comes back later.
Future<void> leave(WidgetTester tester) => tester.pumpWidget(const SizedBox());
