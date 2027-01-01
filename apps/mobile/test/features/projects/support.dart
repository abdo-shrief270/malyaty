import 'dart:convert';

import 'package:http/http.dart' as http;
import 'package:malyaty/app/app_strings.dart';
import 'package:malyaty/app/feature.dart';
import 'package:malyaty/app/feature_registry.dart';
import 'package:material_ui/material_ui.dart' show Locale;

import '../../support/fakes.dart';
import '../../support/fixtures.dart';
import '../transactions/support.dart';

export '../../support/fakes.dart' show FakeApi;
export '../../support/harness.dart' show goBack, scrollTo, tapVisible, type;
export '../transactions/support.dart';

const projectRights = ['projects.view', 'projects.create', 'projects.update', 'projects.delete', 'projects.manage'];
const workRights = [...allRights, ...projectRights, 'dues.view', 'entitlements.manage'];
const workViewerRights = [...viewerRights, 'projects.view', 'dues.view'];

const nour = {'id': 'nour', 'name': 'شركة النور'};
const mona = {'id': 'mona', 'name': 'منى السيد'};

/// One stage as the API gives it. What it allows follows from its status, as there.
Map<String, dynamic> stageJson(
  String id,
  String title,
  int amount, {
  String status = 'planned',
  String? day,
  bool overdue = false,
  int paid = 0,
  Map<String, dynamic>? invoice,
  String currency = 'EGP',
  bool can = true,
}) => {
  'id': id,
  'title': title,
  'amount': money(amount, currency),
  'due_on': day,
  'status': status,
  'is_overdue': overdue,
  'paid': money(paid, currency),
  'due_id': status == 'due' || (status == 'paid' && invoice == null) ? 'due-$id' : null,
  'invoice': invoice,
  'can': {
    'update': can && (status == 'planned' || status == 'due'),
    'delete': can && status == 'planned' && invoice == null,
    'mark_due': can && status == 'planned' && invoice == null,
    'undo': can && status == 'due' && paid == 0,
  },
  'created_at': '2026-12-01T10:00:00Z',
};

Map<String, dynamic> workInvoiceJson(String id, {String? number, String status = 'sent', String? day}) => {
  'id': id,
  'number': number,
  'status': status,
  'due_on': day,
};

int _sum(Iterable<Map<String, dynamic>> stages, String amount) =>
    stages.fold(0, (sum, stage) => sum + ((stage[amount] as Map)['amount'] as int));

/// What the client was asked for by [stages].
Map<String, dynamic> amountsJson(List<Map<String, dynamic>> stages, String currency) {
  Iterable<Map<String, dynamic>> having(String status) => stages.where((stage) => stage['status'] == status);
  final paid = _sum(having('paid'), 'amount') + _sum(having('due'), 'paid');
  final open = _sum(having('due'), 'amount') - _sum(having('due'), 'paid') + _sum(having('invoiced'), 'amount');
  final late = having('due').where((stage) => stage['is_overdue'] == true);
  return {
    'billed': money(paid + open, currency),
    'paid': money(paid, currency),
    'open': money(open, currency),
    'overdue': money(_sum(late, 'amount') - _sum(late, 'paid'), currency),
    'planned': money(_sum(having('planned'), 'amount'), currency),
  };
}

/// One project as the API gives it alone. In a list it has neither its stages nor `is_billed`.
Map<String, dynamic> projectJson(
  String id,
  String name, {
  Map<String, dynamic> contact = nour,
  String status = 'active',
  String billing = 'fixed',
  String currency = 'EGP',
  int? price,
  int? rate,
  int? budget,
  String? from,
  String? to,
  String? notes,
  List<Map<String, dynamic>> stages = const [],
  ({int worked, int billable})? minutes = (worked: 0, billable: 0),
  bool billed = false,
  bool can = true,
  Map<String, dynamic>? amounts,
}) => {
  'id': id,
  'name': name,
  'contact': contact,
  'status': status,
  'billing_type': billing,
  'currency': currency,
  'contract_amount': price == null ? null : money(price, currency),
  'hourly_rate': rate == null ? null : money(rate, currency),
  'budget': budget == null ? null : money(budget, currency),
  'starts_on': from,
  'ends_on': to,
  'notes': notes,
  'amounts': amounts ?? amountsJson(stages, currency),
  'milestone_counts': {'total': stages.length, 'paid': stages.where((stage) => stage['status'] == 'paid').length},
  'minutes': minutes == null ? null : {'worked': minutes.worked, 'billable': minutes.billable},
  'is_billed': billed || stages.any((stage) => stage['status'] != 'planned'),
  'milestones': stages,
  'can': {'update': can, 'delete': can},
  'created_at': '2026-12-01T10:00:00Z',
};

Map<String, dynamic> earnedJson({
  int income = 1000000,
  int expenses = 150000,
  ({int worked, int billable})? minutes = (worked: 2280, billable: 2280),
  int? perHour = 22368,
  bool converted = false,
  List<String> unconverted = const [],
}) => {
  'data': {
    'income': money(income),
    'expenses': money(expenses),
    'profit': money(income - expenses),
    'minutes': minutes == null ? null : {'worked': minutes.worked, 'billable': minutes.billable},
    'effective_hourly_rate': perHour == null ? null : money(perHour),
    'open': money(0),
    'is_converted': converted,
    'unconverted_currencies': unconverted,
  },
};

/// The harness of transactions with an API that remembers projects and their stages. The other workspace has none.
class WorkHarness extends EntriesHarness {
  WorkHarness({
    super.language,
    super.permissions = workRights,
    super.fields = const {'transaction.project'},
    super.source,
  }) {
    final can = permissions.contains('projects.update');
    projects = [
      projectJson(
        'shop',
        'متجر النور',
        price: 5000000,
        budget: 400000,
        notes: 'التسليم على ثلاث مراحل',
        minutes: (worked: 2280, billable: 2100),
        can: can,
        stages: [
          stageJson('s1', 'التصميم', 1000000, status: 'paid', can: can),
          stageJson('s2', 'الواجهة', 1500000, status: 'due', day: '2026-12-10', overdue: true, paid: 500000, can: can),
          stageJson('s3', 'الإطلاق', 1500000, day: '2027-01-15', can: can),
          stageJson(
            's4',
            'التدريب',
            1000000,
            invoice: workInvoiceJson('i1', status: 'draft'),
            can: can,
          ),
        ],
      ),
      projectJson('talks', 'استشارات منى', contact: mona, billing: 'hourly', rate: 50000, can: can),
      projectJson('idea', 'هوية بصرية', status: 'lead', can: can),
      projectJson('old', 'موقع قديم', status: 'done', price: 200000, can: can),
      projectJson('never', 'مشروع ملغى', status: 'cancelled', can: can),
    ];
    api
      ..on('GET /projects', (request) => FakeApi.jsonResponse(isHome(request) ? projectPage(request) : _none))
      ..on('GET /dashboard', (request) => FakeApi.jsonResponse({'widgets': widgetsOf(request)}))
      ..on('POST /projects', _create);
    for (final project in projects) {
      knowsProject(project['id'] as String);
    }
  }

  static const _none = {
    'data': <Object>[],
    'meta': {'next_cursor': null},
  };

  late List<Map<String, dynamic>> projects;

  /// What `POST` and `PATCH /projects` say they switched on.
  List<String> switchesOn = const [];

  /// How many projects come at once.
  int projectsAtOnce = 50;

  bool can(String permission) => permissions.contains(permission);
  bool isHome(http.Request request) => request.headers['X-Workspace-Id'] == '01WSHOME';

  @override
  Map<String, dynamic> capabilities(String workspace) => {
    ...capabilitiesJson(
      workspaceId: workspace,
      permissions: permissions,
      nav: [
        {'key': 'dashboard', 'route': '/app', 'icon': 'home'},
        {'key': 'transactions', 'route': '/app/transactions', 'icon': 'arrow-left-right'},
        ...nav,
      ],
      widgets: widgets,
      quickActions: quickActions,
    ),
    'fields': {for (final field in fields) field: true},
  };

  /// The entries of the navigation about work.
  late List<Map<String, dynamic>> nav = [
    if (can('projects.view')) {'key': 'projects', 'route': '/app/projects', 'icon': 'briefcase'},
  ];
  late List<Map<String, dynamic>> widgets = [
    if (can('projects.view')) {'key': 'projects_active', 'size': 'md'},
  ];
  List<String> quickActions = const [];

  /// What the home page asks for, by the key of the widget.
  List<Map<String, dynamic>> widgetsOf(http.Request request) => [
    if (request.url.queryParameters['keys'] == 'projects_active')
      {
        'key': 'projects_active',
        'data': {
          'data': isHome(request)
              ? _listed(projects.where((project) => project['status'] == 'active'))
              : const <Object>[],
          'meta': {'next_cursor': null},
        },
      },
  ];

  @override
  Map<String, dynamic> page(http.Request request) {
    final project = request.url.queryParameters['filter[project_id]'];
    if (project == null) return super.page(request);
    final all = entries;
    entries = [
      for (final entry in all)
        if ((entry['lines'] as List).any((line) => (line as Map)['project_id'] == project)) entry,
    ];
    try {
      return super.page(request);
    } finally {
      entries = all;
    }
  }

  static List<Map<String, dynamic>> _listed(Iterable<Map<String, dynamic>> projects) => [
    for (final project in projects) {...project}..removeWhere((key, _) => key == 'is_billed' || key == 'milestones'),
  ];

  Map<String, dynamic> projectPage(http.Request request) {
    final query = request.url.queryParameters;
    final statuses = query['filter[status]']?.split(',');
    final found = [
      for (final project in projects)
        if ((statuses?.contains(project['status']) ?? true) &&
            (query['filter[contact_id]'] ?? idOf(project['contact'])) == idOf(project['contact']) &&
            '${project['name']}'.contains(query['filter[search]'] ?? ''))
          project,
    ];
    final from = int.parse(query['cursor'] ?? '0');
    return {
      'data': _listed(found.skip(from).take(projectsAtOnce)),
      'meta': {'next_cursor': found.length > from + projectsAtOnce ? '${from + projectsAtOnce}' : null},
    };
  }

  static Object? idOf(Object? named) => EntriesHarness.idOf(named);

  Map<String, dynamic>? projectOf(String id) => projects.where((project) => project['id'] == id).firstOrNull;

  void changeProject(String id, Map<String, dynamic> changes) => projects = [
    for (final project in projects) project['id'] == id ? {...project, ...changes} : project,
  ];

  List<Map<String, dynamic>> stagesOf(String id) => (projectOf(id)!['milestones'] as List).cast();

  void setStages(String id, List<Map<String, dynamic>> stages) => changeProject(id, {
    'milestones': stages,
    'amounts': amountsJson(stages, projectOf(id)!['currency'] as String),
    'milestone_counts': {'total': stages.length, 'paid': stages.where((stage) => stage['status'] == 'paid').length},
    'is_billed': stages.any((stage) => stage['status'] != 'planned'),
  });

  http.Response _one(String id, {Map<String, dynamic>? meta, int status = 200}) => switch (projectOf(id)) {
    final project? => FakeApi.jsonResponse({'data': project, 'meta': ?meta}, status),
    null => FakeApi.error(404, 'not_found', 'Not found.'),
  };

  http.Response _create(http.Request request) {
    final body = jsonDecode(request.body) as Map<String, dynamic>;
    final id = 'new${projects.length}';
    int? minor(String key) => (body[key] as Map?)?['amount'] as int?;
    projects = [
      projectJson(
        id,
        body['name'] as String,
        contact: body['contact_id'] == 'mona' ? mona : nour,
        status: body['status'] as String? ?? 'active',
        billing: body['billing_type'] as String,
        currency: body['currency'] as String? ?? 'EGP',
        price: minor('contract_amount'),
        rate: minor('hourly_rate'),
        budget: minor('budget'),
        notes: body['notes'] as String?,
      ),
      ...projects,
    ];
    knowsProject(id);
    return _one(id, status: 201, meta: {'modules_enabled': switchesOn});
  }

  /// Lets the API answer for the project [id] and its stages.
  void knowsProject(String id) {
    api
      ..on('GET /projects/$id', (request) => isHome(request) ? _one(id) : FakeApi.error(404, 'not_found', 'Not found.'))
      ..json('GET /projects/$id/profitability', earnedJson())
      ..on('PATCH /projects/$id', (request) {
        final body = jsonDecode(request.body) as Map<String, dynamic>;
        changeProject(id, {...body..remove('contact_id')});
        return _one(id, meta: {'modules_enabled': switchesOn});
      })
      ..on('DELETE /projects/$id', (_) {
        projects = [...projects.where((project) => project['id'] != id)];
        return http.Response('', 204);
      })
      ..on('POST /projects/$id/milestones', (request) {
        final body = jsonDecode(request.body) as Map<String, dynamic>;
        final stage = stageJson(
          'made${stagesOf(id).length + 1}',
          body['title'] as String,
          (body['amount'] as Map)['amount'] as int,
          currency: (body['amount'] as Map)['currency'] as String,
          day: body['due_on'] as String?,
        );
        setStages(id, [...stagesOf(id), stage]);
        _knowsStage(id, stage['id'] as String);
        return FakeApi.jsonResponse({'data': stage}, 201);
      });
    for (final stage in stagesOf(id)) {
      _knowsStage(id, stage['id'] as String);
    }
  }

  void _knowsStage(String project, String id) {
    final route = '/projects/$project/milestones/$id';
    Map<String, dynamic> now() => stagesOf(project).firstWhere((stage) => stage['id'] == id);
    http.Response become(Map<String, dynamic> stage) {
      setStages(project, [for (final other in stagesOf(project)) other['id'] == id ? stage : other]);
      return FakeApi.jsonResponse({'data': stage});
    }

    http.Response move(String status) => become(
      stageJson(
        id,
        now()['title'] as String,
        (now()['amount'] as Map)['amount'] as int,
        status: status,
        day: now()['due_on'] as String?,
      ),
    );
    api
      ..on('POST $route/due', (_) => move('due'))
      ..on('POST $route/undo', (_) => move('planned'))
      ..on('PATCH $route', (request) => become({...now(), ...jsonDecode(request.body) as Map<String, dynamic>}))
      ..on('DELETE $route', (_) {
        setStages(project, [...stagesOf(project).where((stage) => stage['id'] != id)]);
        return http.Response('', 204);
      });
  }

  AppStrings get strings => AppStrings(Locale(language), FeatureIndex(featureRegistry).strings);
  String s(String key, [Map<String, Object?> params = const {}]) => t(key, language: language, params: params);
}
