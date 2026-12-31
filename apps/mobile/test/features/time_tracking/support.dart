import 'dart:convert';

import 'package:http/http.dart' as http;

import '../projects/support.dart';

export '../projects/support.dart';

const timeRights = [
  'time_tracking.view',
  'time_tracking.create',
  'time_tracking.update',
  'time_tracking.delete',
  'time_tracking.manage',
];
const invoiceRights = ['invoicing.view', 'invoicing.create'];
const allTimeRights = [...workRights, ...timeRights, ...invoiceRights];
const timeViewerRights = [...workViewerRights, 'time_tracking.view'];

/// Time worked, as the API gives it. On an invoice it stays as it is.
Map<String, dynamic> timeJson(
  String id,
  int minutes, {
  String day = today,
  String? note,
  String project = 'shop',
  String projectName = 'متجر النور',
  Map<String, dynamic>? user,
  bool billable = true,
  bool invoiced = false,
  Map<String, dynamic>? invoice,
  bool can = true,
}) => {
  'id': id,
  'project': {'id': project, 'name': projectName},
  'user': user ?? {'id': '01USER', 'name': 'Sara Adel'},
  'worked_on': day,
  'minutes': minutes,
  'note': note,
  'billable': billable,
  'is_invoiced': invoiced || invoice != null,
  'invoice': invoice,
  'can': {'update': can && !invoiced && invoice == null, 'delete': can && !invoiced && invoice == null},
  'created_at': '${day}T15:00:00Z',
};

/// The harness of projects with an API that remembers time. The week it is started on Saturday the 19th.
class TimeHarness extends WorkHarness {
  TimeHarness({super.language, super.permissions = allTimeRights}) {
    final mayChange = can('time_tracking.update');
    times = [
      timeJson('t1', 180, note: 'صفحة الدفع', can: mayChange),
      timeJson(
        't2',
        45,
        note: 'مكالمة',
        project: 'talks',
        projectName: 'استشارات منى',
        billable: false,
        can: mayChange,
      ),
      timeJson('t3', 210, day: '2026-12-21', can: mayChange, user: const {'id': 'karim', 'name': 'كريم فؤاد'}),
      timeJson(
        't4',
        240,
        day: '2026-12-20',
        invoice: workInvoiceJson('i7', number: 'INV-0012'),
      ),
      timeJson('t5', 60, day: '2026-12-18', note: 'الأسبوع الماضي', can: mayChange),
      timeJson('t6', 120, day: '2026-12-02', project: 'talks', projectName: 'استشارات منى', can: mayChange),
    ];
    api
      ..on(
        'GET /time-entries',
        (request) => FakeApi.jsonResponse(isHome(request) ? timePage(request) : _pageOf(const [])),
      )
      ..on('POST /time-entries', _add);
    for (final time in times) {
      knowsTime(time['id'] as String);
    }
    nav.addAll([
      if (can('time_tracking.view')) {'key': 'time', 'route': '/app/time', 'icon': 'clock'},
      if (can('invoicing.view')) {'key': 'invoices', 'route': '/app/invoices', 'icon': 'file-text'},
    ]);
    widgets = [
      if (can('time_tracking.view')) {'key': 'time_week', 'size': 'sm'},
    ];
    quickActions = [if (can('time_tracking.create')) 'time.create'];
  }

  late List<Map<String, dynamic>> times;

  /// How many entries come at once.
  int timesAtOnce = 50;

  /// What an hour is worth, in minor units.
  static const _hour = 40000;

  static Map<String, dynamic> _pageOf(List<Map<String, dynamic>> all, {int from = 0, int count = 50}) {
    int sum(bool Function(Map<String, dynamic> time) counts) =>
        all.where(counts).fold(0, (sum, time) => sum + (time['minutes'] as int));
    final open = sum((time) => time['billable'] == true && time['is_invoiced'] == false);
    return {
      'data': [...all.skip(from).take(count)],
      'meta': {
        'next_cursor': all.length > from + count ? '${from + count}' : null,
        'totals': {
          'minutes': sum((_) => true),
          'billable_minutes': sum((time) => time['billable'] == true),
          'not_invoiced_minutes': open,
          'not_invoiced_worth': money(open * _hour ~/ 60),
          'is_converted': false,
          'unconverted_currencies': <String>[],
        },
      },
    };
  }

  Map<String, dynamic> timePage(http.Request request) {
    final query = request.url.queryParameters;
    final (from, to) = (query['filter[worked_on][from]'], query['filter[worked_on][to]']);
    final found = [
      for (final time in times)
        if ((query['filter[project_id]'] ?? (time['project'] as Map)['id']) == (time['project'] as Map)['id'] &&
            (from == null || '${time['worked_on']}'.compareTo(from) >= 0) &&
            (to == null || '${time['worked_on']}'.compareTo(to) <= 0) &&
            (query['filter[billable]'] ?? '${time['billable']}') == '${time['billable']}' &&
            (query['filter[invoiced]'] ?? '${time['is_invoiced']}') == '${time['is_invoiced']}')
          time,
    ]..sort((a, b) => (b['worked_on'] as String).compareTo(a['worked_on'] as String));
    final limit = int.parse(query['limit'] ?? '50');
    return _pageOf(found, from: int.parse(query['cursor'] ?? '0'), count: limit < timesAtOnce ? limit : timesAtOnce);
  }

  @override
  List<Map<String, dynamic>> widgetsOf(http.Request request) {
    if (request.url.queryParameters['keys'] != 'time_week') return super.widgetsOf(request);
    final all = _pageOf(isHome(request) ? times : const [])['meta'] as Map;
    final week =
        _pageOf([
              if (isHome(request))
                for (final time in times)
                  if ('${time['worked_on']}'.compareTo('2026-12-19') >= 0) time,
            ])['meta']
            as Map;
    return [
      {
        'key': 'time_week',
        'data': {
          'from': '2026-12-19',
          'to': today,
          'minutes': (week['totals'] as Map)['minutes'],
          'not_invoiced_minutes': (all['totals'] as Map)['not_invoiced_minutes'],
        },
      },
    ];
  }

  http.Response _add(http.Request request) {
    final body = jsonDecode(request.body) as Map<String, dynamic>;
    final id = 'made${times.length + 1}';
    times = [
      timeJson(
        id,
        body['minutes'] as int,
        day: body['worked_on'] as String? ?? today,
        note: body['note'] as String?,
        project: body['project_id'] as String,
        projectName: projectOf(body['project_id'] as String)!['name'] as String,
        billable: body['billable'] as bool? ?? true,
      ),
      ...times,
    ];
    knowsTime(id);
    return FakeApi.jsonResponse({'data': times.first}, 201);
  }

  /// Lets the API answer for the entry [id].
  void knowsTime(String id) => api
    ..on('PATCH /time-entries/$id', (request) {
      final body = jsonDecode(request.body) as Map<String, dynamic>;
      final project = body.remove('project_id') as String?;
      times = [
        for (final time in times)
          time['id'] != id
              ? time
              : {
                  ...time,
                  ...body,
                  if (project != null) 'project': {'id': project, 'name': projectOf(project)!['name']},
                },
      ];
      return FakeApi.jsonResponse({'data': times.firstWhere((time) => time['id'] == id)});
    })
    ..on('DELETE /time-entries/$id', (_) {
      times = [...times.where((time) => time['id'] != id)];
      return http.Response('', 204);
    });
}
