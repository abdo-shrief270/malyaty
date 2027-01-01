import 'dart:async';
import 'dart:convert';

import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:malyaty/app/app_strings.dart';
import 'package:malyaty/app/feature.dart';
import 'package:malyaty/app/feature_registry.dart';
import 'package:malyaty/core/lock/pin_hasher.dart';
import 'package:malyaty/core/session/session_providers.dart';
import 'package:malyaty/core/storage/storage_providers.dart';
import 'package:malyaty/features/attachments/attachments_feature.dart';
import 'package:material_ui/material_ui.dart';

import '../../support/fakes.dart';
import '../../support/fixtures.dart';
import '../../support/harness.dart';
import '../accounts/support.dart' as accounts;
import '../categories/support.dart' as categories;
import '../contacts/support.dart' show FakeAttachmentSource;
import '../currency/support.dart' as currency;

export '../accounts/support.dart' show accountJson;
export '../contacts/support.dart' show FakeAttachmentSource, phoneFile, search;
export '../currency/support.dart' show rateJson;

const entryRights = [
  'transactions.view',
  'transactions.create',
  'transactions.update',
  'transactions.delete',
  'transactions.manage',
];
const otherRights = [
  ...accounts.allAccountRights,
  ...categories.allCategoryRights,
  'contacts.view',
  'contacts.create',
  'attachments.view',
  'attachments.create',
  'attachments.delete',
  'multi_currency.view',
];
const allRights = [...entryRights, ...otherRights];
const viewerRights = [
  'transactions.view',
  'accounts.view',
  'categories.view',
  'contacts.view',
  'attachments.view',
  'tenancy.view',
];

/// The day it is in the harness.
const today = '2026-12-22';

/// The string for [key], the shell's or a feature's.
String t(String key, {String language = 'ar', Map<String, Object?> params = const {}}) =>
    AppStrings(Locale(language), FeatureIndex(featureRegistry).strings).t(key, params);

Map<String, dynamic> money(int amount, [String currency = 'EGP']) => {'amount': amount, 'currency': currency};

const food = {'id': 'food', 'name': 'الطعام', 'icon': 'utensils', 'color': '#C2410C'};
const home = {'id': 'home', 'name': 'البيت', 'icon': 'house', 'color': '#1D55E8'};

Map<String, dynamic> lineJson(
  String id,
  int amount, {
  Map<String, dynamic>? category,
  String? note,
  String? currency,
  String? project,
  String? costCenter,
}) => {
  'id': id,
  'position': 0,
  'category': category,
  'amount': money(amount, currency ?? 'EGP'),
  'base_amount': money(amount),
  'project_id': project,
  'department_id': null,
  'cost_center_id': costCenter,
  'note': note,
};

const linkSecret = 'signature=s3cret';

Map<String, dynamic> fileJson(String id, String name) => {
  'id': id,
  'attachable_type': 'transaction',
  'attachable_id': 'e1',
  'kind': 'receipt',
  'original_name': name,
  'mime': 'application/pdf',
  'size': 84000,
  'expires_on': null,
  'uploaded_by': '01USER',
  'created_at': '2026-12-20T10:00:00Z',
  'download_url': 'https://files.example.com/$id?$linkSecret',
  'download_url_expires_at': '2026-12-22T12:05:00Z',
};

Map<String, dynamic> accountRef(String id, String name, {String type = 'bank'}) => {
  'id': id,
  'name': name,
  'type': type,
};
final cash = accountRef('cash', 'نقدية البيت', type: 'cash');
final salary = accountRef('salary', 'حساب الراتب');
final dollars = accountRef('dollars', 'توفير بالدولار');

/// One transaction as the API gives it. What it allows follows from its status, as there.
Map<String, dynamic> entryJson(
  String id, {
  String type = 'expense',
  String? direction,
  String status = 'posted',
  Map<String, dynamic>? account,
  int amount = 12050,
  String currency = 'EGP',
  String day = today,
  String? description = 'غداء مع الفريق',
  Map<String, dynamic>? contact,
  Map<String, dynamic>? category = food,
  List<Map<String, dynamic>>? lines,
  List<Map<String, dynamic>> tags = const [],
  List<Map<String, dynamic>> files = const [],
  Map<String, dynamic>? counterpart,
  bool private = false,
  String? rate,
  Map<String, dynamic>? typed,
  int? worth,
  String? heldBy,
  String? reason,
  bool can = true,
  Map<String, bool>? allows,
}) => {
  'id': id,
  'type': type,
  'direction': direction ?? (type == 'income' ? 'in' : 'out'),
  'status': status,
  'account': account ?? cash,
  'amount': money(amount, currency),
  'fx_rate': currency == 'EGP' ? '1.00000000' : rate,
  'fx_typed': typed,
  'base_amount': currency == 'EGP'
      ? money(amount)
      : worth == null
      ? null
      : money(worth),
  'occurred_on': day,
  'description': description,
  'contact': contact,
  'branch_id': null,
  'lines': lines ?? [lineJson('$id-l1', amount, category: type == 'expense' ? category : null, currency: currency)],
  'tags': tags,
  'attachments': files,
  'counterpart': counterpart,
  'source': 'manual',
  'visibility': private ? 'private' : 'workspace',
  'owner_user_id': private ? '01USER' : null,
  'created_by': {'id': '01USER', 'name': 'Sara Adel'},
  'voided_at': status == 'void' ? '2026-12-22T09:00:00Z' : null,
  'void_reason': status == 'void' ? reason ?? 'سُجّلت مرتين' : null,
  'in_use_by': heldBy == null ? null : {'module': 'dues', 'message': heldBy},
  'can': {
    'update': can && status != 'void',
    'post': can && (status == 'draft' || status == 'pending'),
    'submit': can && status == 'draft',
    'void': can && (status == 'pending' || status == 'posted'),
    'delete': can && status == 'draft',
    ...?allows,
  },
  'created_at': '2026-12-21T10:00:00Z',
  'updated_at': '2026-12-21T10:00:00Z',
};

/// The two sides of a transfer.
List<Map<String, dynamic>> transferJson({int amount = 100000, bool hidden = false, bool can = true}) => [
  entryJson(
    'm-out',
    type: 'transfer',
    direction: 'out',
    account: salary,
    amount: amount,
    description: null,
    can: can,
    counterpart: hidden
        ? {'is_hidden': true, 'transaction_id': null, 'account': null, 'amount': null}
        : {'is_hidden': false, 'transaction_id': 'm-in', 'account': cash, 'amount': money(amount)},
  ),
  if (!hidden)
    entryJson(
      'm-in',
      type: 'transfer',
      direction: 'in',
      amount: amount,
      description: null,
      can: can,
      counterpart: {'is_hidden': false, 'transaction_id': 'm-out', 'account': salary, 'amount': money(amount)},
    ),
];

Map<String, dynamic> templateJson(
  String id,
  String name, {
  Map<String, dynamic>? payload,
  bool shared = false,
  bool favorite = false,
  bool can = true,
}) => {
  'id': id,
  'name': name,
  'payload': payload ?? {'type': 'expense', 'account_id': 'cash', 'amount': money(5000)},
  'is_shared': shared,
  'is_favorite': favorite,
  'created_by': {'id': '01USER', 'name': 'Sara Adel'},
  'can': {'update': can, 'share': can, 'delete': can},
  'created_at': '2026-12-01T10:00:00Z',
  'updated_at': '2026-12-01T10:00:00Z',
};

/// The shell's harness with every feature, and an API that remembers transactions and templates.
class EntriesHarness extends Harness {
  EntriesHarness({super.language, this.permissions = allRights, this.source, this.fields = const {}})
    : super(features: featureRegistry) {
    final can = _can('transactions.update');
    entries = [
      entryJson('e1', can: can),
      entryJson('e2', type: 'income', account: salary, amount: 900000, description: 'راتب ديسمبر', can: can),
      ...transferJson(can: can),
      entryJson('e3', status: 'pending', amount: 45000, day: '2026-12-25', description: 'فاتورة الكهرباء', can: can),
      entryJson('e4', status: 'draft', amount: 7000, day: '2026-12-21', description: null, category: null, can: can),
      entryJson('e5', status: 'void', amount: 12050, day: '2026-12-20', description: 'غداء مكرر', can: can),
    ];
    api
      ..json('GET /me/workspaces', {
        'data': [workspaceJson(), workspaceJson(id: '01WSSHOP', name: 'The shop')],
      })
      ..on(
        'GET /me/capabilities',
        (request) => FakeApi.jsonResponse(capabilities(request.headers['X-Workspace-Id'] ?? '01WSHOME')),
      )
      ..on('GET /currencies', (_) => FakeApi.jsonResponse(currency.currenciesJson(arabic: language != 'en')))
      ..on(
        'GET /exchange-rates',
        (r) => FakeApi.jsonResponse(currency.ratesJson(on: r.url.queryParameters['on'] ?? today)),
      )
      ..json('GET /categories', categories.categoriesJson())
      ..json(
        'GET /tags',
        categories.tagsJson([categories.tagJson('t1', 'المدرسة'), categories.tagJson('t2', 'الساحل')]),
      )
      ..on('GET /accounts', (request) => accounts.accountsAnswer(request, _isHome(request) ? places : const []))
      ..on('GET /contacts', (request) {
        final search = request.url.queryParameters['filter[search]'] ?? '';
        return FakeApi.jsonResponse({
          'data': [
            for (final (id, name) in people)
              if (name.contains(search)) contactJson(id, name),
          ],
          'meta': {'next_cursor': null},
        });
      })
      ..on('GET /transactions', (request) => FakeApi.jsonResponse(_isHome(request) ? page(request) : pageOf(const [])))
      ..on('GET /templates', (request) => FakeApi.jsonResponse(pageOf(_isHome(request) ? templates : const [])));
    for (final (id, name) in people) {
      api.json('GET /contacts/$id', {'data': contactJson(id, name)});
    }
    for (final entry in entries) {
      knows(entry['id'] as String);
    }
    takes();
  }

  final List<String> permissions;
  final FakeAttachmentSource? source;

  /// The optional form fields that are on.
  final Set<String> fields;

  String get language => prefs.values['app.locale'] ?? 'ar';
  bool _can(String permission) => permissions.contains(permission);
  bool _isHome(http.Request request) => request.headers['X-Workspace-Id'] == '01WSHOME';

  Map<String, dynamic> capabilities(String workspace) => {
    ..._shown(workspace),
    'fields': {for (final field in fields) field: true},
  };

  Map<String, dynamic> _shown(String workspace) => capabilitiesJson(
    workspaceId: workspace,
    permissions: permissions,
    nav: [
      {'key': 'dashboard', 'route': '/app', 'icon': 'home'},
      {'key': 'transactions', 'route': '/app/transactions', 'icon': 'arrow-left-right'},
    ],
    widgets: [
      if (_can('transactions.view')) {'key': 'recent_transactions', 'size': 'md'},
    ],
    quickActions: [
      if (_can('transactions.create')) ...['transaction.expense', 'transaction.income', 'transaction.transfer'],
    ],
  );

  // The API ----------------------------------------------------------------------------------------------------

  List<Map<String, dynamic>> places = accounts.someAccounts();
  static const people = [('mona', 'منى السيد'), ('nour', 'شركة النور')];
  late List<Map<String, dynamic>> entries;
  List<Map<String, dynamic>> templates = [];

  /// How many of the list come at once.
  int pageSize = 50;

  static Map<String, dynamic> contactJson(String id, String name) => {
    'id': id,
    'name': name,
    'phone': null,
    'email': null,
    'notes': null,
    'is_client': false,
    'is_vendor': false,
    'is_employee': false,
    'is_person': true,
    'linked_user_id': null,
    'is_archived': false,
    'balance': null,
    'can': {'update': true, 'delete': true},
    'created_at': '2026-12-01T10:00:00Z',
  };

  static Map<String, dynamic> pageOf(List<Map<String, dynamic>> data, {String? next, Map<String, dynamic>? totals}) => {
    'data': data,
    'meta': {'next_cursor': next, 'totals': ?totals},
  };

  /// What the list answers: a few of the filters, newest day first, with the totals of what is recorded.
  Map<String, dynamic> page(http.Request request) {
    final query = request.url.queryParameters;
    final status = query['filter[status]'];
    final found = [
      for (final entry in entries)
        if ((status == null ? entry['status'] != 'void' : entry['status'] == status) &&
            (query['filter[type]'] ?? entry['type']) == entry['type'] &&
            (query['filter[account_id]'] ?? idOf(entry['account'])) == idOf(entry['account']) &&
            (query['filter[contact_id]'] ?? idOf(entry['contact'])) == idOf(entry['contact']) &&
            '${entry['description']}'.contains(query['filter[search]'] ?? ''))
          entry,
    ]..sort((a, b) => (b['occurred_on'] as String).compareTo(a['occurred_on'] as String));
    int sum(String type) => found
        .where((entry) => entry['type'] == type && entry['status'] == 'posted')
        .fold(0, (sum, entry) => sum + ((entry['base_amount'] as Map)['amount'] as int));
    final from = int.parse(query['cursor'] ?? '0');
    final more = found.length > from + pageSize;
    return pageOf(
      [...found.skip(from).take(pageSize)],
      next: more ? '${from + pageSize}' : null,
      totals: {
        'income': money(sum('income')),
        'expense': money(sum('expense')),
        'net': money(sum('income') - sum('expense')),
      },
    );
  }

  static Object? idOf(Object? named) => named == null ? null : (named as Map)['id'];

  Map<String, dynamic>? entryOf(String id) => entries.where((entry) => entry['id'] == id).firstOrNull;

  http.Response _answer(String id) => switch (entryOf(id)) {
    final entry? => FakeApi.jsonResponse({'data': entry}),
    null => FakeApi.error(404, 'not_found', 'Not found.'),
  };

  void change(String id, Map<String, dynamic> changes) => entries = [
    for (final entry in entries) entry['id'] == id ? {...entry, ...changes} : entry,
  ];

  /// Lets the API answer for the transaction [id].
  void knows(String id) {
    http.Response move(String status) {
      final now = entryOf(id)!;
      final rights = entryJson(id, status: status);
      change(id, {
        for (final key in ['status', 'can', 'voided_at']) key: rights[key],
        'can': {...rights['can'] as Map, if (now['in_use_by'] != null) 'update': false},
      });
      return _answer(id);
    }

    api
      ..on('GET /transactions/$id', (_) => _answer(id))
      ..on('POST /transactions/$id/post', (_) => move('posted'))
      ..on('POST /transactions/$id/submit', (_) => move('pending'))
      ..on('POST /transactions/$id/void', (request) {
        move('void');
        change(id, {'void_reason': (jsonDecode(request.body) as Map)['reason']});
        return _answer(id);
      })
      ..on('PATCH /transactions/$id', (request) {
        final body = jsonDecode(request.body) as Map<String, dynamic>;
        final lines = entryOf(id)!['lines'] as List;
        change(id, {
          for (final key in ['type', 'amount', 'description', 'occurred_on'])
            if (body.containsKey(key)) key: body[key],
          if (body['lines'] case final List<Object?> asked)
            'lines': [
              for (final (at, line) in asked.indexed)
                {
                  ...lines[at] as Map<String, dynamic>,
                  if ((line! as Map).containsKey('project_id')) 'project_id': (line as Map)['project_id'],
                },
            ],
        });
        return _answer(id);
      })
      ..on('DELETE /transactions/$id', (_) {
        entries = [...entries.where((entry) => entry['id'] != id)];
        return http.Response('', 204);
      });
  }

  /// Lets the API record. Like the real one it answers the same key with the same transaction.
  void takes() => api
    ..on('POST /transactions', record)
    ..on('POST /transactions/transfer', record)
    ..on('POST /transactions/bulk', (request) => FakeApi.jsonResponse({'data': <Object>[]}));

  final _recorded = <String, String>{};

  /// How many were really recorded.
  int get made => _recorded.length;

  http.Response record(http.Request request) {
    final id = _recorded.putIfAbsent(request.headers['Idempotency-Key']!, () {
      final body = jsonDecode(request.body) as Map<String, dynamic>;
      final id = 'made${_recorded.length + 1}';
      final amount = body['amount'] as Map<String, dynamic>? ?? money(5000);
      final place = places.firstWhere(
        (place) => place['id'] == (body['account_id'] ?? body['from_account_id'] ?? 'cash'),
      );
      entries = [
        entryJson(
          id,
          type: body['type'] as String? ?? (body.containsKey('from_account_id') ? 'transfer' : 'expense'),
          status: body['status'] as String? ?? 'posted',
          account: accountRef(place['id'] as String, place['name'] as String, type: place['type'] as String),
          amount: amount['amount'] as int,
          currency: amount['currency'] as String,
          worth: amount['amount'] as int,
          day: body['occurred_on'] as String? ?? today,
          description: body['description'] as String?,
          category: null,
          private: place['visibility'] == 'private',
          counterpart: body.containsKey('to_account_id')
              ? {'is_hidden': false, 'transaction_id': '$id-in', 'account': cash, 'amount': body['received'] ?? amount}
              : null,
        ),
        ...entries,
      ];
      knows(id);
      return id;
    });
    return FakeApi.jsonResponse({'data': entryOf(id)}, 201);
  }

  /// Lets the API answer for the template [id].
  void knowsTemplate(String id) => api
    ..on('POST /templates/$id/use', record)
    ..on('PATCH /templates/$id', (request) {
      final changes = jsonDecode(request.body) as Map<String, dynamic>;
      templates = [
        for (final template in templates) template['id'] == id ? {...template, ...changes} : template,
      ];
      return FakeApi.jsonResponse({'data': templates.firstWhere((template) => template['id'] == id)});
    })
    ..on('DELETE /templates/$id', (_) {
      templates = [...templates.where((template) => template['id'] != id)];
      return http.Response('', 204);
    });

  /// The key each request to [route] came with.
  List<String?> keysOf(String route) => [for (final request in api.sent(route)) request.headers['Idempotency-Key']];

  // The app ----------------------------------------------------------------------------------------------------

  void hideBalances() => prefs.values['privacy.hide_balances'] = '1';

  void switchWorkspace(String id) => container.read(selectedWorkspaceIdProvider.notifier).set(id);

  /// Everything the phone kept, as one text.
  String get kept => jsonEncode(prefs.values);

  // The shell's harness takes no overrides of a feature.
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
    ],
  );

  /// Starts the app and opens the list.
  Future<void> openList(WidgetTester tester, {bool small = true}) async {
    await pump(tester, small: small);
    await tester.tap(byKey('nav-transactions'));
    await tester.pumpAndSettle();
  }

  /// Starts the app and calls [open] with a context under its navigator.
  Future<void> start<T>(
    WidgetTester tester,
    Future<T> Function(BuildContext context) open, {
    bool small = true,
    void Function(T result)? onResult,
  }) async {
    await pump(tester, small: small);
    unawaited(open(tester.element(find.byType(Scaffold).first)).then((result) => onResult?.call(result)));
    await tester.pumpAndSettle();
  }
}

Finder byKey(String key) => find.byKey(ValueKey(key));

/// The text with [words] in what has [key], or the key's own. Amounts are written as rich text.
Finder inside(String key, String words) =>
    find.descendant(of: byKey(key), matching: find.textContaining(words, findRichText: true), matchRoot: true);

Future<void> tapKey(WidgetTester tester, String key) => tapVisible(tester, byKey(key));

/// Types into a field that may be out of sight.
Future<void> fill(WidgetTester tester, String key, String value) async {
  await scrollTo(tester, byKey(key));
  await type(tester, key, value);
  await tester.pumpAndSettle();
}

/// Types [text] on the keyboard, a key at a time, into the field that has the focus: over what is selected there, as a
/// phone does.
Future<void> typeKeys(WidgetTester tester, String text) async {
  for (final key in text.split('')) {
    final now = TextEditingValue.fromJSON(tester.testTextInput.editingState!);
    tester.testTextInput.updateEditingValue(now.replaced(now.selection, key));
    await tester.pump();
  }
}

TextEditingValue fieldValue(WidgetTester tester, String key) =>
    tester.widget<EditableText>(find.descendant(of: byKey(key), matching: find.byType(EditableText))).controller.value;

/// Taps a row or a button by its words, in the sheet or the page in front.
Future<void> tapText(WidgetTester tester, String words) => tapVisible(tester, find.text(words).last);

/// Waits until the message that covers the buttons for a while is gone.
Future<void> waitForMessage(WidgetTester tester) async {
  await tester.pump(const Duration(seconds: 10));
  await tester.pumpAndSettle();
}
