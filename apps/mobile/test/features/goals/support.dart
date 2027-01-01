import 'dart:convert';

import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:material_ui/material_ui.dart';

import '../../support/fakes.dart';
import '../projects/support.dart';

export '../projects/support.dart';

const goalRights = ['goals.view', 'goals.create', 'goals.update', 'goals.delete', 'goals.manage'];
const savingRights = [...workRights, ...goalRights];
const savingViewerRights = [...workViewerRights, 'goals.view'];

int _monthOf(String day) => int.parse(day.substring(0, 4)) * 12 + int.parse(day.substring(5, 7));

/// One goal as the API gives it: what is missing and what each month takes follow from the rest, as there.
Map<String, dynamic> goalJson(
  String id,
  String name, {
  int target = 2400000,
  int saved = 1500000,
  String currency = 'EGP',
  String? day,
  bool archived = false,
  Map<String, dynamic>? account,
  bool can = true,
}) {
  final missing = saved >= target ? 0 : target - saved;
  final left = day == null ? null : (_monthOf(day) - _monthOf(today)).clamp(0, 9999);
  final passed = day != null && day.compareTo(today) < 0;
  return {
    'id': id,
    'name': name,
    'status': archived
        ? 'archived'
        : missing == 0
        ? 'reached'
        : 'active',
    'target': money(target, currency),
    'saved': money(saved, currency),
    'missing': money(missing, currency),
    'percent': saved * 100 ~/ target,
    'target_on': day,
    'months_left': left,
    'suggested_monthly': left == null ? null : money(passed ? missing : (missing / (left + 1)).ceil(), currency),
    'account': account,
    'can': {'update': can, 'delete': can, 'contribute': can && !archived},
    'created_at': '2026-11-01T08:00:00Z',
  };
}

Map<String, dynamic> putInJson(
  String id,
  int amount,
  String day, {
  String currency = 'EGP',
  String? note,
  String? transaction,
  bool counts = true,
  String? by = 'عمر',
  bool can = true,
}) => {
  'id': id,
  'amount': money(amount, currency),
  'contributed_on': day,
  'note': note,
  'transaction_id': transaction,
  'counts': counts,
  'created_by': by == null ? null : {'id': '01USER', 'name': by},
  'can': {'delete': can},
  'created_at': '${day}T08:00:00Z',
};

/// Chooses the day of the month in the calendar that is open.
Future<void> chooseDay(WidgetTester tester, String day) async {
  await tapText(tester, day);
  await tapText(tester, MaterialLocalizations.of(tester.element(find.byType(DatePickerDialog))).okButtonLabel);
}

/// An API that remembers goals and what was put in them. The other workspace has none.
class GoalHarness extends WorkHarness {
  GoalHarness({super.language, super.permissions = savingRights, super.fields}) {
    final may = can('goals.update');
    goals = [
      goalJson('aswan', 'رحلة أسوان', day: '2027-05-31', account: {'id': 'salary', 'name': 'حساب الراتب'}, can: may),
      goalJson('laptop', 'لابتوب جديد', target: 4000000, saved: 1000000, day: '2027-11-30', can: may),
      goalJson('hard', 'لأيام الشدة', target: 6000000, saved: 6000000, can: may),
      goalJson('bike', 'دراجة قديمة', target: 500000, saved: 100000, archived: true, can: may),
    ];
    putIn = {
      'aswan': [
        putInJson('p1', 200000, '2026-12-05', can: may),
        putInJson('p2', 150000, '2025-11-28', by: 'منى', can: may),
        putInJson('p3', 350000, '2026-11-02', note: 'عيدية', transaction: 'e2', can: may),
        putInJson('p4', 800000, '2026-10-01', note: 'البداية', counts: false, can: may),
      ],
    };
    nav = [
      ...nav,
      if (can('goals.view')) {'key': 'goals', 'route': '/app/goals', 'icon': 'target'},
    ];
    widgets = [
      if (can('goals.view')) {'key': 'goals', 'size': 'md'},
    ];
    quickActions = [if (can('goals.create')) 'goal.contribution'];
    api
      ..on(
        'GET /goals',
        (request) => FakeApi.jsonResponse(
          isHome(request)
              ? goalPage(request)
              : {
                  'data': <Object>[],
                  'meta': {'next_cursor': null},
                },
        ),
      )
      ..on('POST /goals', create);
    for (final goal in goals) {
      knowsGoal(goal['id'] as String);
    }
  }

  late List<Map<String, dynamic>> goals;
  late Map<String, List<Map<String, dynamic>>> putIn;

  /// How many goals come at once.
  int goalsAtOnce = 50;

  Map<String, dynamic>? goalOf(String id) => goals.where((goal) => goal['id'] == id).firstOrNull;

  void changeGoal(String id, Map<String, dynamic> changes) => goals = [
    for (final goal in goals) goal['id'] == id ? {...goal, ...changes} : goal,
  ];

  Map<String, dynamic> goalPage(http.Request request) {
    final query = request.url.queryParameters;
    final found = [
      for (final goal in goals)
        if (query['filter[status]']!.split(',').contains(goal['status'])) goal,
    ];
    final from = int.parse(query['cursor'] ?? '0');
    return {
      'data': [...found.skip(from).take(goalsAtOnce)],
      'meta': {'next_cursor': found.length > from + goalsAtOnce ? '${from + goalsAtOnce}' : null},
    };
  }

  @override
  List<Map<String, dynamic>> widgetsOf(http.Request request) {
    if (request.url.queryParameters['keys'] != 'goals') return super.widgetsOf(request);
    final active = isHome(request) ? [...goals.where((goal) => goal['status'] == 'active')] : const <Object>[];
    return [
      {
        'key': 'goals',
        'data': {'goals': active.take(4).toList(), 'count': active.length},
      },
    ];
  }

  int _sum(String id) => (putIn[id] ?? const [])
      .where((one) => one['counts'] == true)
      .fold(0, (sum, one) => sum + ((one['amount'] as Map)['amount'] as int));

  /// The goal [id] with other fields, and what follows from them.
  void _set(String id, {Map<String, dynamic> fields = const {}, int? saved}) {
    final now = {...goalOf(id)!, ...fields};
    final target = now['target'] as Map;
    changeGoal(
      id,
      goalJson(
        id,
        now['name'] as String,
        target: target['amount'] as int,
        saved: saved ?? (now['saved'] as Map)['amount'] as int,
        currency: target['currency'] as String,
        day: now['target_on'] as String?,
        archived: fields['is_archived'] as bool? ?? now['status'] == 'archived',
        account: now['account'] as Map<String, dynamic>?,
      ),
    );
  }

  http.Response _one(String id, [int status = 200]) => switch (goalOf(id)) {
    final goal? => FakeApi.jsonResponse({'data': goal}, status),
    null => FakeApi.error(404, 'not_found', 'Not found.'),
  };

  final _once = <String, String>{};

  /// How many goals and contributions were really made.
  int get made => _once.length;

  /// Adds a goal, once for each key.
  http.Response create(http.Request request) {
    final body = jsonDecode(request.body) as Map<String, dynamic>;
    final id = _once.putIfAbsent(request.headers['Idempotency-Key']!, () {
      final id = 'made${_once.length + 1}';
      final target = body['target'] as Map;
      goals = [
        ...goals,
        goalJson(
          id,
          body['name'] as String,
          target: target['amount'] as int,
          currency: target['currency'] as String,
          saved: 0,
          day: body['target_on'] as String?,
          account: body['account_id'] == null ? null : {'id': body['account_id'], 'name': 'حساب الراتب'},
        ),
      ];
      knowsGoal(id);
      return id;
    });
    return _one(id, 201);
  }

  http.Response contribute(String goal, http.Request request) {
    final body = jsonDecode(request.body) as Map<String, dynamic>;
    final id = _once.putIfAbsent(request.headers['Idempotency-Key']!, () {
      final id = 'put${_once.length + 1}';
      final amount = body['amount'] as Map;
      putIn[goal] = [
        putInJson(
          id,
          amount['amount'] as int,
          body['contributed_on'] as String,
          currency: amount['currency'] as String,
          note: body['note'] as String?,
          transaction: body['transaction_id'] as String?,
        ),
        ...?putIn[goal],
      ];
      _knowsPutIn(goal, id);
      _set(goal, saved: ((goalOf(goal)!['saved'] as Map)['amount'] as int) + (amount['amount'] as int));
      return id;
    });
    return FakeApi.jsonResponse({
      'data': putIn[goal]!.firstWhere((one) => one['id'] == id),
      'meta': {'goal': goalOf(goal)},
    }, 201);
  }

  void _knowsPutIn(String goal, String id) => api.on('DELETE /goals/$goal/contributions/$id', (_) {
    final one = putIn[goal]!.where((one) => one['id'] == id).firstOrNull;
    if (one == null) return FakeApi.error(404, 'not_found', 'Not found.');
    putIn[goal] = [...putIn[goal]!.where((other) => other['id'] != id)];
    if (one['counts'] == true) {
      _set(goal, saved: ((goalOf(goal)!['saved'] as Map)['amount'] as int) - ((one['amount'] as Map)['amount'] as int));
    }
    return http.Response('', 204);
  });

  /// Lets the API answer for the goal [id] and what was put in it.
  void knowsGoal(String id) {
    api
      ..on('GET /goals/$id', (request) => isHome(request) ? _one(id) : FakeApi.error(404, 'not_found', 'Not found.'))
      ..on(
        'GET /goals/$id/contributions',
        (request) => FakeApi.jsonResponse({
          'data': putIn[id] ?? const <Object>[],
          'meta': {'next_cursor': null},
        }),
      )
      ..on('PATCH /goals/$id', (request) {
        _set(id, fields: jsonDecode(request.body) as Map<String, dynamic>);
        return _one(id);
      })
      ..on('DELETE /goals/$id', (_) {
        goals = [...goals.where((goal) => goal['id'] != id)];
        return http.Response('', 204);
      })
      ..on('POST /goals/$id/contributions', (request) => contribute(id, request));
    for (final one in putIn[id] ?? const <Map<String, dynamic>>[]) {
      _knowsPutIn(id, one['id'] as String);
    }
    assert(_sum(id) >= 0);
  }
}
