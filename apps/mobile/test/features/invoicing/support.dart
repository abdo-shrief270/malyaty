import 'dart:convert';
import 'dart:typed_data';

import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:malyaty/app/feature.dart';
import 'package:malyaty/core/api/api_client.dart';
import 'package:malyaty/core/lock/pin_hasher.dart';
import 'package:malyaty/core/session/session_providers.dart';
import 'package:malyaty/core/storage/storage_providers.dart';
import 'package:malyaty/features/attachments/attachments_feature.dart';
import 'package:malyaty/features/invoicing/data/logo_picture.dart';
import 'package:material_ui/material_ui.dart' show TextField;

import '../../support/fakes.dart';
import '../transactions/support.dart';

export '../../support/fakes.dart' show FakeApi;
export '../../support/harness.dart' show background, foreground, goBack, scrollTo, tapVisible, type;
export '../transactions/support.dart'
    show FakeAttachmentSource, byKey, inside, money, phoneFile, search, t, tapKey, today;

const invoiceRights = [
  'invoicing.view',
  'invoicing.create',
  'invoicing.update',
  'invoicing.delete',
  'invoicing.manage',
];
const workRights = [
  ...invoiceRights,
  'projects.view',
  'projects.create',
  'projects.update',
  'time_tracking.view',
  'time_tracking.create',
  'dues.view',
  'dues.create',
  'tenancy.view',
  ...allRights,
];
const seeingRights = [
  'invoicing.view',
  'projects.view',
  'contacts.view',
  'transactions.view',
  'dues.view',
  'tenancy.view',
];

Map<String, dynamic> itemJson(
  String description,
  int unit, {
  String quantity = '1',
  int? amount,
  String currency = 'EGP',
  String? stage,
  List<String> time = const [],
}) => {
  'description': description,
  'quantity': quantity,
  'unit_amount': money(unit, currency),
  'amount': money(amount ?? unit, currency),
  'milestone_id': stage,
  'time_entry_ids': time,
};

Map<String, dynamic> paymentJson(
  String id,
  int amount, {
  String day = today,
  String status = 'posted',
  String? transaction = 'e2',
  String by = '01USER',
}) => {
  'id': id,
  'amount': money(amount),
  'occurred_on': day,
  'status': status,
  'transaction_id': transaction,
  'created_by': {'id': by, 'name': 'Sara Adel'},
  'created_at': '2026-12-20T10:00:00Z',
};

const secretEmail = 'accounts@nour.example';
const secretBank = 'EG380019000500000000263180002';

/// One invoice as the API gives it. What it allows follows from its status and from [can], as there.
Map<String, dynamic> invoiceJson(
  String id, {
  String? number,
  String status = 'sent',
  bool overdue = false,
  ({String id, String name}) client = (id: 'nour', name: 'شركة النور'),
  ({String id, String name})? project,
  String currency = 'EGP',
  List<Map<String, dynamic>>? items,
  int discount = 0,
  List<Map<String, dynamic>> payments = const [],
  String? issuedOn = '2026-12-10',
  String? dueOn = '2026-12-31',
  String language = 'ar',
  String? sentAt = '2026-12-10T09:30:00Z',
  String? sentTo = secretEmail,
  int sentCount = 1,
  String? notes,
  bool can = true,
  bool canStage = true,
}) {
  final lines = items ?? [itemJson('تصميم الهوية', 500000, currency: currency)];
  final subtotal = lines.fold(0, (sum, line) => sum + ((line['amount'] as Map)['amount'] as int));
  int paidAs(String status) => payments
      .where((payment) => payment['status'] == status)
      .fold(0, (sum, payment) => sum + ((payment['amount'] as Map)['amount'] as int));
  final (total, paid, waiting) = (subtotal - discount, paidAs('posted'), paidAs('pending'));
  final isDraft = status == 'draft';
  final isOwed = status == 'sent' || status == 'partial';
  final stage = !canStage && lines.any((line) => line['milestone_id'] != null);
  return {
    'id': id,
    'number': number,
    'status': status,
    'is_overdue': overdue,
    'contact': {'id': client.id, 'name': client.name},
    'project': project == null ? null : {'id': project.id, 'name': project.name},
    'currency': currency,
    'subtotal': money(subtotal, currency),
    'discount': money(discount, currency),
    'total': money(total, currency),
    'paid': money(paid, currency),
    'waiting': money(waiting, currency),
    'remaining': money(isOwed ? total - paid : 0, currency),
    'issued_on': isDraft && issuedOn == '2026-12-10' ? null : issuedOn,
    'due_on': isDraft && dueOn == '2026-12-31' ? null : dueOn,
    'language': language,
    'last_sent_at': isDraft ? null : sentAt,
    'can': {
      'update': can && isDraft,
      'delete': can && isDraft,
      'issue': can && isDraft && !stage,
      'send': can && status != 'void' && !stage,
      'pay': can && isOwed && total - paid - waiting > 0,
      'void': can && isOwed && paid + waiting == 0,
    },
    'created_at': '2026-12-09T10:00:00Z',
    'notes': notes,
    'items': lines,
    'from': {
      'name': 'سارة عادل للتصميم',
      'tagline': 'تصميم وهوية بصرية',
      'address': 'القاهرة\n+20 100 555 0101',
      'payment_details': secretBank,
    },
    'to': {'name': client.name, 'email': secretEmail, 'phone': '+20 2 5555 0101'},
    'payments': payments,
    'due_id': isDraft ? null : 'd-$id',
    'issued_at': isDraft ? null : '2026-12-10T09:00:00Z',
    'last_sent_to': isDraft || sentAt == null ? null : sentTo,
    'sent_count': isDraft || sentAt == null ? 0 : sentCount,
    'created_by': {'id': '01USER', 'name': 'Sara Adel'},
  };
}

Map<String, dynamic> settingsJson({
  String? name = 'سارة عادل للتصميم',
  String? pay = secretBank,
  int number = 13,
  bool logo = false,
  bool can = true,
}) => {
  'business_name': name,
  'tagline': 'تصميم وهوية بصرية',
  'address': null,
  'payment_details': pay,
  'default_notes': null,
  'default_language': 'ar',
  'due_days': 14,
  'prefix': 'INV-',
  'next_number': number,
  'digits': 4,
  'next_number_text': 'INV-${'$number'.padLeft(4, '0')}',
  'logo': logo ? logoJson('logo1') : null,
  'can': {'update': can},
};

Map<String, dynamic> logoJson(String id) => {
  'id': id,
  'attachable_type': 'invoice_settings',
  'attachable_id': 's1',
  'kind': 'other',
  'original_name': 'logo.png',
  'mime': 'image/png',
  'size': 4000,
  'expires_on': null,
  'uploaded_by': '01USER',
  'created_at': '2026-12-20T10:00:00Z',
  'download_url': 'https://files.example.com/$id?signature=s3cret',
  'download_url_expires_at': '2026-12-22T12:05:00Z',
};

Map<String, dynamic> stageJson(
  String id,
  String title,
  int amount, {
  String status = 'planned',
  int paid = 0,
  Map<String, dynamic>? invoice,
  String currency = 'EGP',
}) => {
  'id': id,
  'title': title,
  'amount': money(amount, currency),
  'status': status,
  'paid': money(paid, currency),
  'due_on': '2027-01-05',
  'is_overdue': false,
  'due_id': status == 'due' ? 'due-$id' : null,
  'invoice': invoice,
  'can': {'update': true, 'delete': true, 'mark_due': status == 'planned', 'undo': status == 'due'},
};

Map<String, dynamic> projectJson(
  String id,
  String name, {
  ({String id, String name}) client = (id: 'nour', name: 'شركة النور'),
  String currency = 'EGP',
  int? rate = 40000,
  List<Map<String, dynamic>> stages = const [],
  bool can = true,
}) => {
  'id': id,
  'name': name,
  'contact': {'id': client.id, 'name': client.name},
  'status': 'active',
  'billing_type': 'fixed',
  'currency': currency,
  'contract_amount': money(1200000, currency),
  'hourly_rate': rate == null ? null : money(rate, currency),
  'budget': null,
  'starts_on': null,
  'ends_on': null,
  'notes': null,
  'amounts': {
    for (final key in ['billed', 'paid', 'open', 'overdue', 'planned']) key: money(0, currency),
  },
  'milestone_counts': {'total': stages.length, 'paid': 0},
  'minutes': {'worked': 600, 'billable': 600},
  'is_billed': false,
  'milestones': stages,
  'can': {'update': can, 'delete': can},
};

Map<String, dynamic> timeJson(
  String id,
  String day,
  int minutes, {
  String project = 'site',
  String? note,
  String? invoice,
  String user = '01USER',
}) => {
  'id': id,
  'project': {'id': project, 'name': 'موقع شركة النور'},
  'user': {'id': user, 'name': user == '01USER' ? 'Sara Adel' : 'خلود مصطفى'},
  'worked_on': day,
  'minutes': minutes,
  'note': note,
  'billable': true,
  'is_invoiced': invoice != null,
  'invoice': invoice == null ? null : {'id': invoice, 'status': 'draft', 'number': null, 'due_on': null},
  'can': {'update': true, 'delete': true},
};

/// What was handed to another app of the phone.
class FakeOpener implements AttachmentOpener {
  final opened = <({String name, String mime, int size})>[];
  bool finds = true;

  @override
  Future<bool> open(Uint8List bytes, {required String name, required String mime}) async {
    if (finds) opened.add((name: name, mime: mime, size: bytes.length));
    return finds;
  }
}

/// The harness of transactions with an API that also keeps invoices, a project with stages and hours, and the settings.
class InvoicesHarness extends EntriesHarness {
  InvoicesHarness({super.language, super.permissions = workRights, super.source}) {
    final can = permissions.contains('invoicing.update');
    invoices = [
      invoiceJson('i1', number: 'INV-0012', can: can),
      invoiceJson(
        'i2',
        number: 'INV-0011',
        status: 'partial',
        overdue: true,
        client: (id: 'mona', name: 'منى السيد'),
        dueOn: '2026-12-19',
        items: [itemJson('استشارة', 300000)],
        payments: [paymentJson('p1', 100000)],
        can: can,
      ),
      invoiceJson('i3', status: 'draft', project: site, items: [itemJson('صيانة', 80000)], can: can),
      invoiceJson(
        'i4',
        number: 'INV-0010',
        status: 'paid',
        items: [itemJson('شعار', 200000)],
        payments: [paymentJson('p2', 200000)],
        can: can,
      ),
      invoiceJson('i5', number: 'INV-0009', status: 'void', can: can),
    ];
    settings = settingsJson(can: permissions.contains('invoicing.manage'));
    api
      ..on('GET /invoices', (r) => FakeApi.jsonResponse(_isHome(r) ? _page(r) : _pageOf(const [])))
      ..on('POST /invoices', make)
      ..on(
        'GET /invoice-settings',
        (r) => FakeApi.jsonResponse({'data': _isHome(r) ? settings : settingsJson(name: null)}),
      )
      ..on('PATCH /invoice-settings', (r) {
        final body = jsonDecode(r.body) as Map<String, dynamic>;
        settings = {...settings, ...body};
        settings['next_number_text'] =
            '${settings['prefix']}${'${settings['next_number']}'.padLeft(settings['digits'] as int, '0')}';
        return FakeApi.jsonResponse({'data': settings});
      })
      ..on('PUT /invoice-settings/logo', (_) {
        settings = {...settings, 'logo': logoJson('logo2')};
        return FakeApi.jsonResponse({'data': settings});
      })
      ..on('DELETE /invoice-settings/logo', (_) {
        settings = {...settings, 'logo': null};
        return http.Response('', 204);
      })
      ..on(
        'GET /projects',
        (_) => FakeApi.jsonResponse({
          'data': projects,
          'meta': {'next_cursor': null},
        }),
      )
      ..on('GET /time-entries', (r) {
        final wanted = r.url.queryParameters['filter[invoiced]'] == 'true';
        return FakeApi.jsonResponse({
          'data': [
            for (final entry in time.reversed)
              if (entry['is_invoiced'] == wanted) entry,
          ],
          'meta': {'next_cursor': null},
        });
      })
      ..on(
        'GET /dashboard',
        (r) => FakeApi.jsonResponse({
          'widgets': [
            {
              'key': 'invoices_unpaid',
              'data': _pageOf([
                for (final one in invoices)
                  if (const {'sent', 'partial'}.contains(one['status'])) one,
              ]),
            },
          ],
        }),
      );
    for (final project in projects) {
      api.json('GET /projects/${project['id']}/profitability', {
        'data': {
          'income': money(0),
          'expenses': money(0),
          'profit': money(0),
          'minutes': null,
          'effective_hourly_rate': null,
          'open': money(0),
          'is_converted': false,
          'unconverted_currencies': <Object>[],
        },
      });
      api.on(
        'GET /projects/${project['id']}',
        (_) => FakeApi.jsonResponse({'data': projects.firstWhere((one) => one['id'] == project['id'])}),
      );
    }
    for (final invoice in invoices) {
      knowsInvoice(invoice['id'] as String);
    }
  }

  static const site = (id: 'site', name: 'موقع شركة النور');

  late List<Map<String, dynamic>> invoices;
  late Map<String, dynamic> settings;
  Map<String, dynamic>? totals;
  int invoicePageSize = 25;
  late List<Map<String, dynamic>> projects = [
    projectJson(
      'site',
      'موقع شركة النور',
      stages: [
        stageJson('s1', 'التصميم', 400000),
        stageJson('s2', 'البرمجة', 600000, status: 'due'),
        stageJson(
          's3',
          'التسليم',
          200000,
          status: 'invoiced',
          invoice: {'id': 'i1', 'status': 'sent', 'number': 'INV-0012'},
        ),
        stageJson('s4', 'دفعة مقدمة', 100000, status: 'due', paid: 50000),
      ],
      can: permissions.contains('projects.update'),
    ),
    projectJson('shop', 'متجر منى', client: (id: 'mona', name: 'منى السيد'), currency: 'USD', rate: null),
  ];
  List<Map<String, dynamic>> time = [
    timeJson('t1', '2026-12-14', 90, note: 'الصفحة الرئيسية'),
    timeJson('t2', '2026-12-15', 50),
    timeJson('t3', '2026-12-16', 70, note: 'اجتماع', user: 'Um2'),
  ];
  final opener = FakeOpener();
  bool canOpen = true;

  /// What the phone makes of a picked picture: a test has no engine to read one with.
  Future<UploadFile> Function(PhoneFile file) makeLogo = (file) async => file.upload;

  bool _isHome(http.Request request) => request.headers['X-Workspace-Id'] == '01WSHOME';

  @override
  Map<String, dynamic> capabilities(String workspace) {
    final base = super.capabilities(workspace);
    final sees = permissions.contains('invoicing.view');
    return {
      ...base,
      'nav': [
        ...base['nav'] as List,
        if (sees) {'key': 'invoices', 'route': '/app/invoices', 'icon': 'file-text'},
      ],
      'widgets': [
        if (sees && withWidget) {'key': 'invoices_unpaid', 'size': 'md'},
      ],
      'quick_actions': [if (permissions.contains('invoicing.create')) 'invoice.create'],
    };
  }

  bool withWidget = false;

  Map<String, dynamic> _pageOf(List<Map<String, dynamic>> data, {String? next}) {
    int sum(Iterable<Map<String, dynamic>> of, String key) =>
        of.fold(0, (sum, one) => sum + ((one[key] as Map)['amount'] as int));
    return {
      'data': [
        for (final one in data)
          {
            for (final MapEntry(:key, :value) in one.entries)
              if (!const {'items', 'from', 'to', 'payments', 'notes', 'due_id'}.contains(key)) key: value,
          },
      ],
      'meta': {
        'next_cursor': next,
        'totals':
            totals ??
            {
              'open': money(data.isEmpty ? 0 : sum(invoices, 'remaining')),
              'overdue': money(data.isEmpty ? 0 : sum(invoices.where((one) => one['is_overdue'] == true), 'remaining')),
              'paid_this_month': money(data.isEmpty ? 0 : 300000),
              'is_converted': false,
              'unconverted_currencies': <String>[],
            },
      },
    };
  }

  Map<String, dynamic> _page(http.Request request) {
    final query = request.url.queryParameters;
    final status = query['filter[status]'];
    final found = [
      for (final one in invoices)
        if (switch (status) {
              null => true,
              'unpaid' => const {'sent', 'partial'}.contains(one['status']),
              'overdue' => one['is_overdue'] == true,
              _ => one['status'] == status,
            } &&
            (query['filter[project_id]'] ?? (one['project'] as Map?)?['id']) == (one['project'] as Map?)?['id'] &&
            '${one['number']} ${(one['contact'] as Map)['name']}'.contains(query['filter[search]'] ?? ''))
          one,
    ];
    final from = int.parse(query['cursor'] ?? '0');
    return _pageOf([
      ...found.skip(from).take(invoicePageSize),
    ], next: found.length > from + invoicePageSize ? '${from + invoicePageSize}' : null);
  }

  Map<String, dynamic>? invoiceOf(String id) => invoices.where((one) => one['id'] == id).firstOrNull;

  /// Puts [next] in the place of the invoice with its id.
  void put(Map<String, dynamic> next) => invoices = [for (final one in invoices) one['id'] == next['id'] ? next : one];

  http.Response answer(String id, [Map<String, dynamic>? meta, int status = 200]) => switch (invoiceOf(id)) {
    final one? => FakeApi.jsonResponse({'data': one, 'meta': ?meta}, status),
    null => FakeApi.error(404, 'not_found', 'Not found.'),
  };

  /// What a body of the form comes to, as the API works it out.
  Map<String, dynamic> _made(String id, Map<String, dynamic> body, Map<String, dynamic>? before) {
    final projectId = body.containsKey('project_id') ? body['project_id'] : (before?['project'] as Map?)?['id'];
    final project = projects.where((one) => one['id'] == projectId).firstOrNull;
    final currency = (project?['currency'] ?? body['currency'] ?? before?['currency'] ?? 'EGP') as String;
    final contactId = (project?['contact'] as Map?)?['id'] ?? body['contact_id'] ?? (before?['contact'] as Map?)?['id'];
    final items = [
      for (final item in body['items'] as List? ?? const [])
        () {
          final line = item as Map<String, dynamic>;
          final ids = [...(line['time_entry_ids'] as List? ?? const []).cast<String>()];
          final minutes = time
              .where((entry) => ids.contains(entry['id']))
              .fold(0, (sum, entry) => sum + (entry['minutes'] as int));
          final hundredths = ids.isEmpty
              ? (double.parse(line['quantity'] as String) * 100).round()
              : (minutes * 100 / 60).round();
          final unit = (line['unit_amount'] as Map)['amount'] as int;
          return itemJson(
            line['description'] as String,
            unit,
            quantity: hundredths % 100 == 0 ? '${hundredths ~/ 100}' : (hundredths / 100).toStringAsFixed(2),
            amount: (hundredths * unit + 50) ~/ 100,
            currency: currency,
            stage: line['milestone_id'] as String?,
            time: ids,
          );
        }(),
    ];
    return invoiceJson(
      id,
      status: 'draft',
      client: (id: contactId as String, name: EntriesHarness.people.firstWhere((one) => one.$1 == contactId).$2),
      project: project == null ? null : (id: project['id'] as String, name: project['name'] as String),
      currency: currency,
      items: body.containsKey('items') ? items : [...(before!['items'] as List).cast<Map<String, dynamic>>()],
      discount: _amountOf(body.containsKey('discount') ? body['discount'] : before?['discount']),
      issuedOn: body.containsKey('issued_on') ? body['issued_on'] as String? : before?['issued_on'] as String?,
      dueOn: body.containsKey('due_on') ? body['due_on'] as String? : before?['due_on'] as String?,
      language: (body['language'] ?? before?['language'] ?? 'ar') as String,
      notes: (body.containsKey('notes') ? body['notes'] : before?['notes']) as String?,
    );
  }

  static int _amountOf(Object? money) => money == null ? 0 : (money as Map)['amount'] as int;

  final _created = <String, String>{};

  /// How many were really made.
  int get madeInvoices => _created.length;

  /// Like the real API it answers the same key with the same invoice.
  http.Response make(http.Request request) {
    final id = _created.putIfAbsent(request.headers['Idempotency-Key']!, () {
      final id = 'new${_created.length + 1}';
      invoices = [_made(id, jsonDecode(request.body) as Map<String, dynamic>, null), ...invoices];
      knowsInvoice(id);
      return id;
    });
    return answer(id, null, 201);
  }

  /// Changes the draft [id] as a request asks.
  http.Response save(String id, http.Request request) {
    put(_made(id, jsonDecode(request.body) as Map<String, dynamic>, invoiceOf(id)));
    return answer(id);
  }

  Map<String, dynamic> _again(
    String id, {
    String? status,
    String? number,
    List<Map<String, dynamic>>? payments,
    String? sentAt,
    String? sentTo,
    int sentCount = 0,
  }) {
    final now = invoiceOf(id)!;
    final project = now['project'] as Map?;
    final contact = now['contact'] as Map;
    return invoiceJson(
      id,
      number: number ?? now['number'] as String?,
      status: status ?? now['status'] as String,
      client: (id: contact['id'] as String, name: contact['name'] as String),
      project: project == null ? null : (id: project['id'] as String, name: project['name'] as String),
      currency: now['currency'] as String,
      items: (now['items'] as List).cast(),
      discount: (now['discount'] as Map)['amount'] as int,
      payments: payments ?? (now['payments'] as List).cast(),
      issuedOn: now['issued_on'] as String? ?? today,
      dueOn: now['due_on'] as String? ?? '2027-01-05',
      language: now['language'] as String,
      sentAt: sentAt,
      sentTo: sentTo,
      sentCount: sentCount,
      notes: now['notes'] as String?,
    );
  }

  final _paid = <String, Map<String, dynamic>>{};
  int get madePayments => _paid.length;

  /// Records the payment a request asks for.
  http.Response pay(String id, http.Request request) {
    final payment = _paid.putIfAbsent(request.headers['Idempotency-Key']!, () {
      final body = jsonDecode(request.body) as Map<String, dynamic>;
      final made = paymentJson(
        'paid${_paid.length + 1}',
        (body['amount'] as Map)['amount'] as int,
        day: body['occurred_on'] as String? ?? today,
        status: body['status'] as String,
      );
      final now = invoiceOf(id)!;
      final payments = [made, ...(now['payments'] as List).cast<Map<String, dynamic>>()];
      final paid = payments
          .where((one) => one['status'] == 'posted')
          .fold(0, (sum, one) => sum + ((one['amount'] as Map)['amount'] as int));
      put(
        _again(
          id,
          payments: payments,
          status: paid >= ((now['total'] as Map)['amount'] as int)
              ? 'paid'
              : paid > 0
              ? 'partial'
              : 'sent',
          sentAt: '2026-12-10T09:30:00Z',
          sentTo: secretEmail,
          sentCount: 1,
        ),
      );
      return made;
    });
    return answer(id, {'payment_id': payment['id']}, 201);
  }

  /// Sends the invoice a request asks for: a draft gets its number first.
  http.Response send(String id, http.Request request) {
    final body = jsonDecode(request.body) as Map<String, dynamic>;
    final now = invoiceOf(id)!;
    put(
      _again(
        id,
        status: now['status'] == 'draft' ? 'sent' : null,
        number: now['number'] as String? ?? 'INV-0013',
        sentAt: '2026-12-22T12:00:00Z',
        sentTo: body['to'] as String,
        sentCount: (now['sent_count'] as int) + 1,
      ),
    );
    return answer(id);
  }

  http.Response issue(String id) {
    put(_again(id, status: 'sent', number: 'INV-0013'));
    return answer(id);
  }

  /// Lets the API answer for the invoice [id].
  void knowsInvoice(String id) => api
    ..on('GET /invoices/$id', (_) => answer(id))
    ..on('PATCH /invoices/$id', (request) => save(id, request))
    ..on('DELETE /invoices/$id', (_) {
      invoices = [...invoices.where((one) => one['id'] != id)];
      return http.Response('', 204);
    })
    ..on('POST /invoices/$id/issue', (_) => issue(id))
    ..on('POST /invoices/$id/send', (request) => send(id, request))
    ..on('POST /invoices/$id/pay', (request) => pay(id, request))
    ..on('POST /invoices/$id/void', (_) {
      put(_again(id, status: 'void'));
      return answer(id);
    })
    ..on(
      'GET /invoices/$id/pdf',
      (_) => http.Response.bytes(utf8.encode('%PDF-1.7 $id'), 200, headers: {'content-type': 'application/pdf'}),
    );

  /// Runs [act] at the API and loses the answer.
  void losesAnswer(String route, http.Response Function(http.Request request)? act) => api.on(route, (request) {
    act?.call(request);
    throw http.ClientException('connection lost');
  });

  @override
  ProviderContainer get container => _container;

  late final _container = ProviderContainer(
    retry: noRetry,
    overrides: [
      secureStoreProvider.overrideWithValue(secure),
      keyValueStoreProvider.overrideWithValue(prefs),
      httpClientProvider.overrideWithValue(api.client),
      deviceIdentityProvider.overrideWithValue(const FakeDeviceIdentity()),
      biometricAuthenticatorProvider.overrideWithValue(biometrics),
      pinHasherProvider.overrideWithValue(PinHasher(iterations: 2)),
      clockProvider.overrideWithValue(() => now),
      bootClockProvider.overrideWithValue(bootClock),
      deviceTimezoneProvider.overrideWithValue(timezone),
      featuresProvider.overrideWithValue(FeatureIndex(features)),
      attachmentSourceProvider.overrideWithValue(source),
      attachmentOpenerProvider.overrideWith((ref) => canOpen ? opener : null),
      logoMakerProvider.overrideWith(
        (ref) =>
            (file) => makeLogo(file),
      ),
    ],
  );

  /// Starts the app and opens the list of invoices.
  Future<void> openInvoiceList(WidgetTester tester, {bool small = true}) async {
    await pump(tester, small: small);
    await tester.tap(byKey('nav-invoices'));
    await tester.pumpAndSettle();
  }
}

/// Types into a field anywhere on the page or the sheet in front.
Future<void> fill(WidgetTester tester, String key, String value) async {
  await tester.ensureVisible(byKey(key));
  await tester.pumpAndSettle();
  await type(tester, key, value);
  await tester.pumpAndSettle();
}

Future<void> type(WidgetTester tester, String key, String value) =>
    tester.enterText(find.descendant(of: byKey(key), matching: find.byType(TextField)), value);
