import 'dart:convert';

import 'package:http/http.dart' as http;

import '../holdings/support.dart';

export '../holdings/support.dart';

const zakatRights = [...ownerRights, 'zakat.view', 'zakat.create'];
const zakatViewerRights = [...ownerViewerRights, 'zakat.view'];

const ramadan = {'year': 1448, 'month': 9, 'day': 1, 'text': '1 رمضان 1448'};

Map<String, dynamic> groupJson(String kind, int amount, {int count = 1, String? grams}) => {
  'kind': kind,
  'count': count,
  'amount': money(amount),
  'items': [
    if (grams != null)
      {
        'type': 'holding',
        'id': 'gold',
        'name': 'ذهب زينب',
        'person': null,
        'due_on': null,
        'grams': grams,
        'karat': 21,
        'amount': money(amount),
      },
  ],
};

Map<String, dynamic> paymentJson(
  String id,
  int amount, {
  String day = '2026-12-10',
  bool counts = true,
  String currency = 'EGP',
  String? transaction = 'tx1',
}) => {
  'id': id,
  'amount': money(amount, currency),
  'base': money(amount),
  'paid_on': day,
  'counts': counts,
  'account': {'id': 'cash', 'name': 'محفظة'},
  'transaction_id': transaction,
};

Map<String, dynamic> calculationJson(
  String id, {
  int due = 1461875,
  List<Map<String, dynamic>> payments = const [],
  String dueOn = '2027-02-08',
  Map<String, dynamic> hijri = ramadan,
  String calendar = 'hijri',
}) {
  int sum(bool counts) => [
    for (final payment in payments)
      if (payment['counts'] == counts) (payment['base'] as Map)['amount'] as int,
  ].fold(0, (sum, amount) => sum + amount);
  final paid = sum(true);
  return {
    'id': id,
    'is_estimate': true,
    'calculated_on': '2026-12-10',
    'due_on': dueOn,
    'calendar': calendar,
    'due_on_hijri': hijri,
    'nisab_basis': 'gold',
    'nisab': money(52700000),
    'zakatable': money(58475000),
    'due': money(due),
    'paid': money(paid),
    'waiting': money(sum(false)),
    'left': money(due > paid ? due - paid : 0),
    'is_paid': paid >= due,
    'counted': [groupJson('accounts', 59000000, count: 3)..remove('items')],
    'deducted': [groupJson('owed_accounts', 525000)..remove('items')],
    'payments': payments,
    'created_at': '2026-12-10T08:00:00Z',
  };
}

Map<String, dynamic> choiceJson(
  String type,
  String id,
  String name, {
  int? amount = 10000000,
  bool isDeducted = false,
  bool counts = true,
  bool? usual,
}) => {
  'type': type,
  'id': id,
  'name': name,
  'kind': type,
  'amount': amount == null ? null : money(amount),
  'is_deducted': isDeducted,
  'counts': counts,
  'by_default': usual ?? counts,
};

/// An API that works out zakat. The other workspace has none.
class ZakatHarness extends OwnedHarness {
  ZakatHarness({super.language, super.permissions = zakatRights, super.members}) {
    nav = [
      ...nav,
      {'key': 'zakat', 'route': '/app/zakat', 'icon': 'heart-handshake'},
    ];
    api
      ..on('GET /zakat', (request) => FakeApi.jsonResponse({'data': estimate(request)}))
      ..on('GET /zakat/profile', (_) => FakeApi.jsonResponse({'data': profile}))
      ..on('PUT /zakat/profile', (request) {
        final body = jsonDecode(request.body) as Map<String, dynamic>;
        profile = {
          ...profile,
          'is_saved': true,
          for (final key in ['nisab_basis', 'calendar', 'hawl_starts_on']) key: body[key] ?? profile[key],
        };
        return FakeApi.jsonResponse({'data': profile});
      })
      ..on('GET /zakat/calculations', (request) {
        return FakeApi.jsonResponse({
          'data': isHome(request) ? [?calculation, ...before] : const <Object>[],
          'meta': {'next_cursor': null},
        });
      })
      ..on('POST /zakat/calculate', (_) {
        calculation = calculationJson('now', due: keptDue ?? due!);
        knowsYear('now');
        return FakeApi.jsonResponse({'data': calculation}, 201);
      });
  }

  /// What today's zakat is, or null while the price of gold is not known.
  int? due = 1461875;

  /// What it comes to when it is kept, when that is something else.
  int? keptDue;
  bool isMore = true;
  String? dueOn = '2027-02-08';
  Map<String, dynamic>? calculation;
  List<Map<String, dynamic>> before = [
    calculationJson(
      'y1447',
      due: 1290000,
      dueOn: '2026-02-18',
      hijri: {'year': 1447, 'month': 9, 'day': 1, 'text': '1 رمضان 1447'},
      payments: [paymentJson('p1', 1290000, day: '2026-02-20', transaction: 'coffee')],
    ),
  ];
  Map<String, dynamic> profile = {
    'is_saved': true,
    'nisab_basis': 'gold',
    'calendar': 'hijri',
    'hawl_starts_on': '2026-02-18',
    'hawl_starts_on_hijri': {'year': 1447, 'month': 9, 'day': 1, 'text': '1 رمضان 1447'},
    'choices': [
      choiceJson('account', 'cash', 'محفظة'),
      choiceJson('holding', 'gold', 'ذهب زينب', amount: null),
      choiceJson('holding', 'car', 'السيارة', counts: false),
      choiceJson('scheduled_item', 'loan', 'قسط الثلاجة', isDeducted: true),
    ],
  };

  Map<String, dynamic> estimate(http.Request request) {
    final known = due != null;
    final mine = isHome(request);
    return {
      'is_estimate': true,
      'has_profile': mine && profile['is_saved'] == true,
      'calculated_on': today,
      'counted': [
        groupJson('accounts', mine ? 4625000 : 0, count: 3),
        if (mine) ...[
          groupJson('gold', 24800000, grams: '40.0000'),
          groupJson('certificate', 30000000),
          groupJson('receivables', 390000, count: 2),
        ],
      ],
      'deducted': [
        if (mine) ...[groupJson('owed_accounts', 800000), groupJson('payables', 540000)],
      ],
      'zakatable': money(mine ? 58475000 : 0),
      'nisab': known
          ? {
              'basis': 'gold',
              'grams': 85,
              'karat': 21,
              'price_per_gram': money(gramPrice),
              'price_on': today,
              'amount': money(52700000),
            }
          : null,
      'is_due': known ? mine && isMore : null,
      'rate_percent': '2.5',
      'due': known ? money(mine && isMore ? due! : 0) : null,
      'calendar': profile['calendar'],
      'due_on': mine ? dueOn : null,
      'due_on_hijri': mine && dueOn != null ? ramadan : null,
      'calculation': mine ? calculation : null,
      'missing_currencies': mine ? missingCurrencies : const <String>[],
      'without_price': mine ? withoutPrice : const <Object>[],
    };
  }

  final _paidOnce = <String>{};

  /// How many payments were really recorded.
  int get paidOnce => _paidOnce.length;

  /// Whether a payment waits for an approval.
  bool needsApproval = false;

  /// Records a payment, once for each key.
  http.Response pay(String id, http.Request request) {
    final body = jsonDecode(request.body) as Map<String, dynamic>;
    final isNow = calculation?['id'] == id;
    final old = isNow ? calculation! : before.firstWhere((one) => one['id'] == id);
    if (!_paidOnce.add(request.headers['Idempotency-Key']!)) return FakeApi.jsonResponse({'data': old}, 201);
    final amount = body['amount'] as Map?;
    final foreign = amount != null && amount['currency'] != 'EGP';
    final left = ((old['left'] as Map)['amount'] as int) - ((old['waiting'] as Map)['amount'] as int);
    final now = calculationJson(
      id,
      due: (old['due'] as Map)['amount'] as int,
      dueOn: old['due_on'] as String,
      hijri: old['due_on_hijri'] as Map<String, dynamic>,
      payments: [
        ...(old['payments'] as List).cast<Map<String, dynamic>>(),
        {
          ...paymentJson(
            'paid${_paidOnce.length}',
            amount?['amount'] as int? ?? left,
            currency: amount?['currency'] as String? ?? 'EGP',
            day: body['occurred_on'] as String? ?? today,
            counts: !needsApproval,
          ),
          if (foreign) 'base': money(left),
        },
      ],
    );
    if (isNow) {
      calculation = now;
    } else {
      before = [for (final one in before) one['id'] == id ? now : one];
    }
    return FakeApi.jsonResponse({'data': now}, 201);
  }

  String payRoute(String id) => 'POST /zakat/calculations/$id/pay';

  /// Lets the API take payments of the zakat [id].
  void knowsYear(String id) => api.on(payRoute(id), (request) => pay(id, request));
}
