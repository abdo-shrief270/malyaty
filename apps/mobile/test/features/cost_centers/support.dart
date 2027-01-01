import 'dart:convert';

import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:material_ui/material_ui.dart';

import '../holdings/support.dart';

export '../goals/support.dart' show chooseDay;
export '../holdings/support.dart';

const assetRights = [
  ...ownerRights,
  'cost_centers.view',
  'cost_centers.create',
  'cost_centers.update',
  'cost_centers.delete',
];
const assetViewerRights = [...ownerViewerRights, 'cost_centers.view'];
const assetFields = {'transaction.project', 'transaction.cost_center'};

Map<String, dynamic> assetJson(
  String id,
  String name, {
  String type = 'vehicle',
  String? model,
  String? plate,
  int? odometer,
  String readOn = '2026-12-10',
  bool archived = false,
  bool can = true,
}) => {
  'id': id,
  'type': type,
  'name': name,
  'plate': plate,
  'model': model,
  'odometer': odometer == null ? null : {'value': odometer, 'logged_on': readOn},
  'is_archived': archived,
  'can': {'update': can, 'delete': can},
  'created_at': '2026-01-10T08:00:00Z',
};

Map<String, dynamic> logJson(
  String id, {
  String day = '2026-12-10',
  int? odometer,
  String? litres,
  bool full = true,
  String? note,
  int? paid,
  int? total,
  String status = 'posted',
  bool can = true,
  bool? cancels,
}) => {
  'id': id,
  'logged_on': day,
  'odometer': odometer,
  'fuel_liters': litres,
  'is_full_tank': litres != null && full,
  'note': note,
  'expense': paid == null
      ? null
      : {'transaction_id': 'coffee', 'amount': money(paid), 'total': money(total ?? paid), 'status': status},
  'can': {'update': can, 'delete': can, 'cancel_transaction': cancels ?? (can && paid != null)},
  'created_at': '${day}T08:00:00Z',
};

Map<String, dynamic> reminderJson(
  String id,
  String title, {
  String asset = 'car',
  String name = 'سيارة العائلة',
  String state = 'coming',
  String? day,
  int? daysLeft,
  int? odometer,
  int? distanceLeft,
  int? months,
  int? distance,
  int? amount,
  Map<String, dynamic>? plan,
  String? lastDay,
  int? lastOdometer,
  String? until,
  bool can = true,
}) => {
  'id': id,
  'cost_center': {'id': asset, 'name': name, 'type': 'vehicle'},
  'title': title,
  'state': state,
  'due_on': day,
  'days_left': daysLeft,
  'due_odometer': odometer,
  'distance_left': distanceLeft,
  'repeat_months': months,
  'repeat_distance': distance,
  'amount': amount == null ? null : money(amount),
  'scheduled_item': plan,
  'last_done_on': lastDay,
  'last_done_odometer': lastOdometer,
  'snoozed_until': until,
  'can': {'update': can, 'delete': can, 'complete': can},
  'created_at': '2026-01-10T08:00:00Z',
};

/// Pulls the page in front down, so that it is asked for again.
Future<void> pullDown(WidgetTester tester) async {
  final list = find.byType(ListView).hitTestable().last;
  await tester.fling(list, const Offset(0, 400), 1000);
  await tester.pumpAndSettle();
}

/// An API that remembers a car and a home. The other workspace has neither.
class AssetHarness extends OwnedHarness {
  AssetHarness({super.language, super.permissions = assetRights, super.fields = assetFields, bool isOnly = false}) {
    final may = can('cost_centers.update');
    assets = [
      assetJson('car', 'سيارة العائلة', model: 'هيونداي إلنترا 2020', plate: 'س ص ع 123', odometer: 90750, can: may),
      if (!isOnly) assetJson('flat', 'شقة مدينة نصر', type: 'property', can: may),
      assetJson('old', 'سيارة قديمة', archived: true, can: may),
    ];
    logs = {
      'car': [
        logJson('l1', litres: '42', odometer: 90750, paid: 63000, can: may),
        logJson('l2', day: '2026-11-28', litres: '40.50', odometer: 90250, paid: 60000, total: 75000, can: may),
        logJson('l3', day: '2026-11-20', odometer: 90000, note: 'قبل السفر', can: may),
      ],
    };
    reminders = {
      'car': [
        reminderJson(
          'oil',
          'تغيير زيت',
          odometer: 92000,
          distanceLeft: 1250,
          distance: 10000,
          lastDay: '2026-03-01',
          lastOdometer: 82000,
          can: may,
        ),
        reminderJson('licence', 'تجديد الرخصة', day: '2027-02-10', daysLeft: 50, months: 12, can: may),
        reminderJson(
          'insurance',
          'تأمين',
          day: '2027-03-10',
          daysLeft: 78,
          amount: 1800000,
          plan: {'id': 'plan1', 'title': 'قسط التأمين', 'amount': money(1800000), 'next_on': '2027-03-10'},
          can: may,
        ),
        reminderJson('tyres', 'إطارات', state: 'done', day: '2026-05-01', lastDay: '2026-05-02', can: may),
      ],
    };
    nav = [
      ...nav,
      if (can('cost_centers.view')) {'key': 'cost_centers', 'route': '/app/assets', 'icon': 'car'},
    ];
    widgets = [
      if (can('cost_centers.view')) {'key': 'asset_reminders', 'size': 'md'},
    ];
    quickActions = [if (can('cost_centers.create')) 'asset_log.create'];
    api
      ..on('GET /cost-centers', (request) => FakeApi.jsonResponse(assetPage(request)))
      ..on('POST /cost-centers', (request) {
        final body = jsonDecode(request.body) as Map<String, dynamic>;
        final id = 'made${assets.length}';
        assets = [
          ...assets,
          assetJson(
            id,
            body['name'] as String,
            type: body['type'] as String,
            model: body['model'] as String?,
            plate: body['plate'] as String?,
          ),
        ];
        knowsAsset(id);
        return one(id, 201);
      });
    for (final asset in assets) {
      knowsAsset(asset['id'] as String);
    }
  }

  late List<Map<String, dynamic>> assets;
  late Map<String, List<Map<String, dynamic>>> logs;
  late Map<String, List<Map<String, dynamic>>> reminders;

  /// Reasons instead of figures about fuel.
  String? noFuel;
  String? noFuelMoney;
  int cost = 3140000;
  int? perMonth = 261712;
  List<Map<String, dynamic>> categories = [
    {'category': costCategory('fuel', 'بنزين'), 'amount': money(1510000)},
    {'category': costCategory('repairs', 'صيانة'), 'amount': money(980000)},
    {'category': null, 'amount': money(650000)},
  ];

  static Map<String, dynamic> costCategory(String id, String name) => {
    'id': id,
    'name': name,
    'icon': null,
    'color': null,
  };

  Map<String, dynamic>? assetOf(String id) => assets.where((asset) => asset['id'] == id).firstOrNull;

  void changeAsset(String id, Map<String, dynamic> changes) => assets = [
    for (final asset in assets) asset['id'] == id ? {...asset, ...changes} : asset,
  ];

  void removeAsset(String id) => assets = [...assets.where((asset) => asset['id'] != id)];

  Map<String, dynamic> assetPage(http.Request request) {
    final query = request.url.queryParameters;
    return {
      'data': [
        if (isHome(request))
          for (final asset in assets)
            if ('${asset['is_archived']}' == (query['filter[is_archived]'] ?? 'false') &&
                (query['filter[type]'] ?? asset['type']) == asset['type'])
              asset,
      ],
      'meta': {'next_cursor': null},
    };
  }

  static http.Response get _gone => FakeApi.error(404, 'not_found', 'Not found.');

  http.Response one(String id, [int status = 200]) => switch (assetOf(id)) {
    final asset? => FakeApi.jsonResponse({'data': asset}, status),
    null => _gone,
  };

  List<Map<String, dynamic>> _waiting(String id) => [
    for (final reminder in reminders[id] ?? const <Map<String, dynamic>>[])
      if (reminder['state'] != 'done') reminder,
  ];

  Map<String, dynamic> summary(String id) => {
    'cost_center': assetOf(id),
    'period': {'from': '2026-01-01', 'to': '2026-12-31'},
    'cost': money(cost),
    'months': perMonth == null ? 0 : 11,
    'average_per_month': perMonth == null ? null : money(perMonth!),
    'categories': cost == 0 ? const <Object>[] : categories,
    'fuel': {
      'distance': noFuel == null ? 9000 : 0,
      'per_100_km': noFuel == null ? '8.4' : null,
      'per_100_km_missing': noFuel,
      'cost_per_km': (noFuelMoney ?? noFuel) == null ? money(126) : null,
      'cost_per_km_missing': noFuelMoney ?? noFuel,
    },
    'reminders': _waiting(id),
    'fuel_logs': [
      for (final log in logs[id] ?? const <Map<String, dynamic>>[])
        if (log['fuel_liters'] != null) log,
    ],
  };

  @override
  List<Map<String, dynamic>> widgetsOf(http.Request request) {
    if (request.url.queryParameters['keys'] != 'asset_reminders') return super.widgetsOf(request);
    final all = isHome(request) ? _waiting('car') : const <Map<String, dynamic>>[];
    return [
      {
        'key': 'asset_reminders',
        'data': {'reminders': all.take(2).toList(), 'count': all.length},
      },
    ];
  }

  final _once = <String, Map<String, dynamic>>{};

  /// How many logs were really written down.
  int get loggedOnce => _once.length;

  /// Whether what is paid waits for an approval.
  bool needsApproval = false;

  http.Response log(String id, http.Request request) {
    final body = jsonDecode(request.body) as Map<String, dynamic>;
    final made = _once.putIfAbsent(request.headers['Idempotency-Key']!, () {
      final log = logJson(
        'made${_once.length + 1}',
        day: body['logged_on'] as String? ?? today,
        odometer: body['odometer'] as int?,
        litres: body['fuel_liters'] as String?,
        full: body['is_full_tank'] as bool? ?? false,
        note: body['note'] as String?,
        paid: (body['amount'] as Map?)?['amount'] as int?,
        status: needsApproval ? 'pending' : 'posted',
      );
      logs[id] = [log, ...?logs[id]];
      if (body['odometer'] case final int odometer) {
        changeAsset(id, {
          'odometer': {'value': odometer, 'logged_on': log['logged_on']},
        });
      }
      knowsLog(id, log['id'] as String);
      return log;
    });
    return FakeApi.jsonResponse({'data': made}, 201);
  }

  void knowsAsset(String id) {
    final path = '/cost-centers/$id';
    http.Response known(http.Request request, Object? Function() answer, [int status = 200]) =>
        isHome(request) && assetOf(id) != null ? FakeApi.jsonResponse(answer(), status) : _gone;
    api
      ..on('GET $path', (request) => known(request, () => {'data': assetOf(id)}))
      ..on('PATCH $path', (request) {
        changeAsset(id, jsonDecode(request.body) as Map<String, dynamic>);
        return one(id);
      })
      ..on('DELETE $path', (_) {
        removeAsset(id);
        return http.Response('', 204);
      })
      ..on('GET $path/summary', (request) => known(request, () => {'data': summary(id)}))
      ..on('GET $path/logs', (request) {
        return known(
          request,
          () => {
            'data': logs[id] ?? const <Object>[],
            'meta': {'next_cursor': null},
          },
        );
      })
      ..on('POST $path/logs', (request) => log(id, request))
      ..on('GET $path/reminders', (request) => known(request, () => {'data': reminders[id] ?? const <Object>[]}))
      ..on('POST $path/reminders', (request) {
        final body = jsonDecode(request.body) as Map<String, dynamic>;
        final made = reminderJson(
          'new${reminders[id]?.length ?? 0}',
          body['title'] as String,
          asset: id,
          day: body['due_on'] as String?,
          odometer: body['due_odometer'] as int?,
          amount: (body['amount'] as Map?)?['amount'] as int?,
        );
        reminders[id] = [...?reminders[id], made];
        return FakeApi.jsonResponse({'data': made}, 201);
      });
    for (final log in logs[id] ?? const <Map<String, dynamic>>[]) {
      knowsLog(id, log['id'] as String);
    }
    for (final reminder in reminders[id] ?? const <Map<String, dynamic>>[]) {
      knowsReminder(id, reminder['id'] as String);
    }
  }

  void knowsLog(String id, String log) => api
    ..on('PATCH /cost-centers/$id/logs/$log', (request) {
      final changes = jsonDecode(request.body) as Map<String, dynamic>;
      logs[id] = [
        for (final one in logs[id]!) one['id'] == log ? {...one, ...changes} : one,
      ];
      return FakeApi.jsonResponse({'data': logs[id]!.firstWhere((one) => one['id'] == log)});
    })
    ..on('DELETE /cost-centers/$id/logs/$log', (_) {
      logs[id] = [...logs[id]!.where((one) => one['id'] != log)];
      return http.Response('', 204);
    });

  void changeReminder(String id, String reminder, Map<String, dynamic> changes) => reminders[id] = [
    for (final one in reminders[id]!) one['id'] == reminder ? {...one, ...changes} : one,
  ];

  void knowsReminder(String id, String reminder) {
    final path = '/cost-centers/$id/reminders/$reminder';
    http.Response changed(Map<String, dynamic> changes) {
      changeReminder(id, reminder, changes);
      return FakeApi.jsonResponse({'data': reminders[id]!.firstWhere((one) => one['id'] == reminder)});
    }

    api
      ..on('PATCH $path', (request) => changed(jsonDecode(request.body) as Map<String, dynamic>))
      ..on('DELETE $path', (_) {
        reminders[id] = [...reminders[id]!.where((one) => one['id'] != reminder)];
        return http.Response('', 204);
      })
      ..on('POST $path/snooze', (request) {
        return changed({'state': 'snoozed', 'snoozed_until': (jsonDecode(request.body) as Map)['until']});
      })
      ..on('POST $path/done', (request) {
        final now = reminders[id]!.firstWhere((one) => one['id'] == reminder);
        final repeats = now['repeat_distance'] != null || now['repeat_months'] != null;
        return changed(
          repeats
              ? {'due_odometer': 100750, 'distance_left': 10000, 'last_done_on': today, 'last_done_odometer': 90750}
              : {'state': 'done', 'last_done_on': today},
        );
      });
  }
}
