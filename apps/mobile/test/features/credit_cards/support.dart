import 'dart:convert';

import 'package:http/http.dart' as http;
import 'package:malyaty/features/scheduled/scheduled_feature.dart' show scheduledChangesProvider;

import '../scheduled/support.dart';
import '../transactions/support.dart' show EntriesHarness, accountRef, entryJson;

export '../scheduled/support.dart';
export '../transactions/support.dart' show accountJson, accountRef, entryJson;

const cardRights = ['credit_cards.view', 'credit_cards.manage', ...everyRight];
const cardViewerRights = ['credit_cards.view', 'scheduled.view', ...viewerRights];

final visaRef = accountRef('visa', 'بطاقة المشتريات', type: 'credit_card');

/// Sample answers of `packages/contracts/openapi/credit_cards.yaml`.
Map<String, dynamic> settingsJson({
  int limit = 5000000,
  int statementDay = 12,
  int dueDay = 25,
  String least = '5',
  String interest = '3.25',
  int annualFee = 60000,
  int? annualMonth = 3,
  int lateFee = 15000,
  String cashFee = '3',
  String reward = 'cashback',
  String rewardRate = '1.5',
}) => {
  'limit': money(limit),
  'statement_day': statementDay,
  'due_day': dueDay,
  'min_payment_percent': least,
  'monthly_interest_rate': interest,
  'annual_fee': money(annualFee),
  'annual_fee_month': annualMonth,
  'late_fee': money(lateFee),
  'cash_advance_fee_percent': cashFee,
  'reward_type': reward,
  'reward_rate': rewardRate,
};

Map<String, dynamic> cardJson(
  String id,
  String name, {
  String currency = 'EGP',
  String? bank = 'بنك النيل',
  String? digits = '4417',
  bool private = false,
  bool archived = false,
  Map<String, dynamic>? settings,
  bool plain = false,
  int used = 840000,
  int kept = 1800000,
  int? available,
  (int, int, String, int)? toPay = (690000, 34500, '2026-12-25', 3),
  int? overdue,
  int? cashback = 2250,
  bool can = true,
}) {
  final agreed = plain ? null : settings ?? settingsJson();
  return {
    'account': {
      'id': id,
      'name': name,
      'institution': bank,
      'last_four': digits,
      'currency': currency,
      'visibility': private ? 'private' : 'workspace',
      'is_archived': archived,
    },
    'settings': agreed,
    'used': money(used, currency),
    'kept': money(kept, currency),
    'available': agreed == null
        ? null
        : money(available ?? ((agreed['limit'] as Map)['amount'] as int) - used - kept, currency),
    'to_pay': toPay == null || plain
        ? null
        : {
            'statement_id': 'st-dec',
            'amount': money(toPay.$1, currency),
            'minimum': money(toPay.$2, currency),
            'due_on': toPay.$3,
            'days_left': toPay.$4,
          },
    'overdue': overdue == null ? null : money(overdue, currency),
    'open_period': plain
        ? null
        : {
            'from': '2026-12-13',
            'closes_on': '2027-01-12',
            'spent': money(150000, currency),
            'estimated_cashback': cashback == null ? null : money(cashback, currency),
          },
    'can': {'update': can, 'pay': can && !archived, 'buy': can && !archived, 'record_fee': can && !archived},
  };
}

Map<String, dynamic> statementJson(
  String id,
  String endsOn,
  String dueOn,
  int balance, {
  String status = 'paid',
  int? left,
  String? paidOn,
}) => {
  'id': id,
  'period_start_on': '2026-01-13',
  'period_end_on': endsOn,
  'due_on': dueOn,
  'balance': money(balance),
  'minimum': money(balance < 0 ? 0 : balance ~/ 20),
  'paid': money(status == 'paid' ? balance : 0),
  'left': money(left ?? (status == 'paid' ? 0 : balance)),
  'status': status,
  'paid_on': paidOn,
};

Map<String, dynamic> suggestionJson(String kind, int amount, {String? statement = 'st-dec'}) => {
  'kind': kind,
  'statement_id': kind == 'annual_fee' ? null : statement,
  'amount': money(amount),
};

Map<String, dynamic> rewardJson(String id, int value, String day, {String kind = 'cashback', String? note}) => {
  'id': id,
  'kind': kind,
  'value': value,
  'earned_on': day,
  'note': note,
};

/// An API that remembers credit cards and what stands on them. The other workspace has none.
class CardHarness extends ScheduledHarness {
  CardHarness({super.language, super.permissions = cardRights}) {
    cards = [cardJson('visa', 'بطاقة المشتريات', can: can('credit_cards.manage'))];
    items = [
      itemJson(
        'tv',
        'تلفاز',
        kind: 'card_installment',
        amount: 200000,
        account: visaRef,
        plan: planJson(total: 2400000, left: 1800000, settle: 1800000),
        schedule: {'total_occurrences': 9, 'last_on': '2027-09-12'},
        can: can('scheduled.update'),
      ),
      ...items,
    ];
    statements = [
      statementJson('st-dec', '2026-12-12', '2026-12-25', 690000, status: 'open'),
      statementJson('st-nov', '2026-11-12', '2026-11-25', 525000, paidOn: '2026-11-22'),
      statementJson('st-oct', '2026-10-12', '2026-10-25', 710000, paidOn: '2026-10-24'),
    ];
    rewards = [rewardJson('r1', 5000, '2026-12-14', note: 'عن نوفمبر')];
    entries = [
      entryJson('market', account: visaRef, amount: 87000, description: 'سوبر ماركت', day: '2026-12-20'),
      ...entries,
    ];
    _serve();
  }

  /// The string for [key] in the language of the app.
  String s(String key) => t(key, language: prefs.values['app.locale']!);

  bool can(String permission) => permissions.contains(permission);

  late List<Map<String, dynamic>> cards;
  late List<Map<String, dynamic>> statements;
  List<Map<String, dynamic>> suggestions = [];
  late List<Map<String, dynamic>> rewards;

  /// What went off the card since the last statement.
  List<Map<String, dynamic>> get spent => [
    for (final entry in entries)
      if ((entry['account'] as Map)['id'] == 'visa') entry,
  ];

  bool _isHome(http.Request request) => request.headers['X-Workspace-Id'] == '01WSHOME';

  Map<String, dynamic>? cardOf(String id) => cards.where((card) => (card['account'] as Map)['id'] == id).firstOrNull;

  void changeCard(Map<String, dynamic> changes, {String id = 'visa'}) => cards = [
    for (final card in cards) (card['account'] as Map)['id'] == id ? {...card, ...changes} : card,
  ];

  @override
  Map<String, dynamic> capabilities(String workspace) {
    final base = super.capabilities(workspace);
    return {
      ...base,
      'nav': [
        (base['nav'] as List).first,
        if (can('credit_cards.view')) {'key': 'cards', 'route': '/app/cards', 'icon': 'credit-card'},
        ...(base['nav'] as List).skip(1),
      ],
      'widgets': [
        if (can('credit_cards.view')) {'key': 'card_due', 'size': 'md'},
      ],
    };
  }

  static http.Response _page(http.Request request, List<Object> found) {
    final query = request.url.queryParameters;
    final (from, limit) = (int.parse(query['cursor'] ?? '0'), int.parse(query['limit'] ?? '50'));
    return FakeApi.jsonResponse({
      'data': [...found.skip(from).take(limit)],
      'meta': {'next_cursor': found.length > from + limit ? '${from + limit}' : null},
    });
  }

  static final _gone = FakeApi.error(404, 'not_found', 'Not found.');
  final _once = <String, String>{};

  /// How many fees and rewards were really recorded.
  int get addedOnce => _once.length;

  void _serve() {
    api
      ..on('GET /cards', (request) {
        return FakeApi.jsonResponse({
          'data': [
            if (_isHome(request))
              for (final card in cards)
                if (!((card['account'] as Map)['is_archived'] as bool)) card,
          ],
        });
      })
      ..on('GET /transactions', (request) {
        final isOfCard = request.url.queryParameters['filter[direction]'] == 'out';
        if (isOfCard) return _page(request, spent);
        return FakeApi.jsonResponse(_isHome(request) ? page(request) : EntriesHarness.pageOf(const []));
      })
      ..on('GET /scheduled-items', (request) {
        final query = request.url.queryParameters;
        bool fits(String filter, Object? value) =>
            query['filter[$filter]'] == null || query['filter[$filter]'] == value;
        return _page(request, [
          for (final item in items)
            if (fits('kind', item['kind']) &&
                fits('direction', item['direction']) &&
                fits('account_id', (item['account'] as Map)['id']))
              item,
        ]);
      })
      ..on('GET /dashboard', (request) {
        final due = [
          if (_isHome(request))
            for (final card in cards)
              if (card['to_pay'] != null) card,
        ];
        return FakeApi.jsonResponse({
          'widgets': [
            {
              'key': request.url.queryParameters['keys'],
              'data': {'cards': due.take(3).toList(), 'count': due.length},
            },
          ],
        });
      });
    knowsItem('tv');
    for (final id in ['visa', 'gold', 'plain', 'old']) {
      api
        ..on('GET /accounts/$id/card', (request) {
          final card = _isHome(request) ? cardOf(id) : null;
          return card == null ? _gone : FakeApi.jsonResponse({'data': card});
        })
        ..on('PUT /accounts/$id/card', (request) => save(id, request))
        ..on('GET /accounts/$id/statements', (request) => _page(request, id == 'visa' ? statements : const []))
        ..on('GET /accounts/$id/card/suggestions', (_) => FakeApi.jsonResponse({'data': suggestions}))
        ..on('POST /accounts/$id/card/suggestions', recordFee)
        ..on('GET /accounts/$id/rewards', (request) => _page(request, rewards))
        ..on('POST /accounts/$id/rewards', addReward);
    }
    for (final reward in rewards) {
      _knowsReward(reward['id'] as String);
    }
  }

  http.Response save(String id, http.Request request) {
    final settings = jsonDecode(request.body) as Map<String, dynamic>;
    final now = cardOf(id)!;
    changeCard({...cardJson(id, 'x', settings: settings, toPay: null), 'account': now['account']}, id: id);
    return FakeApi.jsonResponse({'data': cardOf(id)});
  }

  /// Records a fee, once for each key.
  http.Response recordFee(http.Request request) {
    final body = jsonDecode(request.body) as Map<String, dynamic>;
    final id = _once.putIfAbsent(request.headers['Idempotency-Key']!, () {
      suggestions = [...suggestions.where((one) => one['kind'] != body['kind'])];
      return 'fee${_once.length + 1}';
    });
    return FakeApi.jsonResponse({
      'data': {'transaction_id': id, 'status': 'posted'},
    }, 201);
  }

  http.Response addReward(http.Request request) {
    final body = jsonDecode(request.body) as Map<String, dynamic>;
    final id = _once.putIfAbsent(request.headers['Idempotency-Key']!, () {
      final id = 'new${_once.length + 1}';
      rewards = [
        rewardJson(
          id,
          body['value'] as int,
          body['earned_on'] as String? ?? today,
          kind: body['kind'] as String,
          note: body['note'] as String?,
        ),
        ...rewards,
      ];
      _knowsReward(id);
      return id;
    });
    return FakeApi.jsonResponse({'data': rewards.firstWhere((one) => one['id'] == id)}, 201);
  }

  void _knowsReward(String id) => api.on('DELETE /accounts/visa/rewards/$id', (_) {
    if (!rewards.any((one) => one['id'] == id)) return _gone;
    rewards = [...rewards.where((one) => one['id'] != id)];
    return http.Response('', 204);
  });

  void reloadScheduled() => container.read(scheduledChangesProvider.notifier).reload();
}
