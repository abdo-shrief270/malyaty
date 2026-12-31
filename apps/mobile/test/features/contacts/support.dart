import 'dart:async';
import 'dart:convert';
import 'dart:typed_data';

import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:malyaty/app/app_strings.dart';
import 'package:malyaty/app/feature.dart';
import 'package:malyaty/core/api/api_client.dart';
import 'package:malyaty/core/lock/pin_hasher.dart';
import 'package:malyaty/core/session/session_providers.dart';
import 'package:malyaty/core/storage/storage_providers.dart';
import 'package:malyaty/features/attachments/attachments_feature.dart';
import 'package:malyaty/features/attachments/l10n/strings_ar.dart';
import 'package:malyaty/features/attachments/l10n/strings_en.dart';
import 'package:malyaty/features/contacts/contacts_feature.dart';
import 'package:malyaty/features/contacts/l10n/strings_ar.dart';
import 'package:malyaty/features/contacts/l10n/strings_en.dart';
import 'package:malyaty/features/currency/currency_feature.dart';
import 'package:malyaty/features/currency/l10n/strings_ar.dart';
import 'package:malyaty/features/currency/l10n/strings_en.dart';
import 'package:material_ui/material_ui.dart';

import '../../support/fakes.dart';
import '../../support/fixtures.dart';
import '../../support/harness.dart';

const contactRights = ['contacts.view', 'contacts.create', 'contacts.update', 'contacts.delete', 'contacts.manage'];
const dueRights = ['dues.view', 'dues.create', 'dues.update', 'dues.delete', 'dues.manage'];
const fileRights = ['attachments.view', 'attachments.create', 'attachments.delete'];
const allRights = [...contactRights, ...dueRights, ...fileRights, 'tenancy.view'];
const viewerRights = ['contacts.view', 'dues.view', 'attachments.view', 'tenancy.view'];

/// The day it is in the harness.
const today = '2026-12-22';

/// The string for [key], the shell's or a feature's.
String t(String key, {String language = 'ar', Map<String, Object?> params = const {}}) =>
    AppStrings(Locale(language), const {
      'ar': {...currencyAr, ...attachmentsAr, ...contactsAr},
      'en': {...currencyEn, ...attachmentsEn, ...contactsEn},
    }).t(key, params);

Map<String, dynamic> money(int amount, [String currency = 'EGP']) => {'amount': amount, 'currency': currency};

Map<String, dynamic> balanceJson({
  List<Map<String, dynamic>> receivable = const [],
  List<Map<String, dynamic>> payable = const [],
}) => {'receivable': receivable, 'payable': payable};

/// What no list may keep on the phone.
const secretPhone = '+20 100 555 0101';
const secretEmail = 'mona.private@example.com';
const secretNote = 'تفضل الاتصال مساءً';
const linkSecret = 'signature=s3cret';

Map<String, dynamic> contactJson(
  String id,
  String name, {
  Set<String> roles = const {'person'},
  bool details = true,
  String? linked,
  bool archived = false,
  Map<String, dynamic>? balance,
  bool update = true,
  bool delete = true,
}) => {
  'id': id,
  'name': name,
  'phone': details ? secretPhone : null,
  'email': details ? secretEmail : null,
  'notes': details ? secretNote : null,
  for (final role in ['client', 'vendor', 'employee', 'person']) 'is_$role': roles.contains(role),
  'linked_user_id': linked,
  'is_archived': archived,
  'balance': balance ?? balanceJson(),
  'can': {'update': update, 'delete': delete},
  'created_at': '2026-12-01T10:00:00Z',
};

Map<String, dynamic> fileJson(String id, String name) => {
  'id': id,
  'attachable_type': 'due',
  'attachable_id': 'd1',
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

Map<String, dynamic> dueJson(
  String id, {
  String contact = 'mona',
  String name = 'منى السيد',
  String direction = 'receivable',
  String kind = 'other',
  String title = 'سلفة للسيارة',
  int amount = 500000,
  int settled = 0,
  int waiting = 0,
  List<Map<String, dynamic>>? payments,
  bool settle = false,
  String currency = 'EGP',
  String? on,
  String status = 'open',
  bool overdue = false,
  String? origin,
  String? notes,
  List<Map<String, dynamic>> files = const [],
  bool update = true,
  bool? cancel,
  bool? delete,
}) => {
  'id': id,
  'contact': {'id': contact, 'name': name},
  'direction': direction,
  'kind': kind,
  'title': title,
  'amount': money(amount, currency),
  'settled': money(settled, currency),
  'waiting': money(waiting, currency),
  'payments': ?payments,
  'remaining': money(status == 'settled' || status == 'cancelled' ? 0 : amount - settled, currency),
  'due_on': on,
  'status': status,
  'is_overdue': overdue,
  'origin': origin == null ? null : {'type': origin, 'id': 'o1'},
  'project_id': null,
  'notes': notes,
  'attachments': files,
  'can': {
    'update': update && origin == null,
    'cancel': cancel ?? (update && origin == null && settled == 0 && waiting == 0),
    'delete': delete ?? (update && origin == null && settled == 0 && waiting == 0),
    'settle': settle,
  },
  'created_at': '2026-12-01T10:00:00Z',
};

Map<String, dynamic> totalsJson({
  int receivable = 0,
  int payable = 0,
  int? receivableAmount,
  int? payableAmount,
  bool converted = false,
  List<String> unconverted = const [],
}) => {
  'receivable': {'amount': money(receivableAmount ?? receivable), 'remaining': money(receivable)},
  'payable': {'amount': money(payableAmount ?? payable), 'remaining': money(payable)},
  'is_converted': converted,
  'unconverted_currencies': unconverted,
};

Map<String, dynamic> pageJson(List<Map<String, dynamic>> data, {String? next, Map<String, dynamic>? totals}) => {
  'data': data,
  'meta': {'next_cursor': next, 'totals': ?totals},
};

/// `GET /contacts/{id}/balance`.
Map<String, dynamic> inBaseJson(
  String id,
  Map<String, dynamic> open, {
  int receivable = 0,
  int payable = 0,
  bool converted = false,
  List<String> unconverted = const [],
}) => {
  'data': {
    'contact_id': id,
    ...open,
    'in_base': {
      'receivable': money(receivable),
      'payable': money(payable),
      'net': money(receivable - payable),
      'is_converted': converted,
      'unconverted_currencies': unconverted,
    },
  },
};

Map<String, dynamic> currencyJson(String code, String name, {int minorUnit = 2, String? symbol}) => {
  'code': code,
  'name': name,
  'symbol': symbol ?? code,
  'minor_unit': minorUnit,
};

class FakeAttachmentSource implements AttachmentSource {
  @override
  Set<FileOrigin> get origins => const {FileOrigin.gallery, FileOrigin.files};

  List<PhoneFile> next = const [];

  @override
  Future<List<PhoneFile>> pick(FileOrigin origin) async => next;
}

PhoneFile phoneFile(String name) => PhoneFile(
  name: name,
  size: 2048,
  upload: UploadFile.bytes(Uint8List.fromList(utf8.encode('content of $name')), name: name),
);

/// The shell's harness with this feature and the two it uses, and an API that remembers contacts and dues.
class ContactsHarness extends Harness {
  ContactsHarness({
    super.language,
    this.permissions = allRights,
    this.type = 'personal',
    this.persona,
    this.members = 2,
    this.source,
  }) : super(features: [currencyFeature, attachmentsFeature, contactsFeature]) {
    api
      ..json('GET /me/workspaces', {
        'data': [
          workspaceJson(type: type, persona: persona),
          workspaceJson(id: '01WSSHOP', type: 'business', name: 'The shop'),
        ],
      })
      ..on(
        'GET /me/capabilities',
        (request) => FakeApi.jsonResponse(capabilities(request.headers['X-Workspace-Id'] ?? '01WSHOME')),
      )
      ..json('GET /members', {
        'data': [memberJson(id: 'm1', name: 'Sara Adel', isMe: true), memberJson(id: 'm2', name: 'Kholoud Mostafa')],
        'meta': {'next_cursor': null},
      })
      ..json('GET /currencies', {
        'data': [
          currencyJson('EGP', 'جنيه مصري'),
          currencyJson('JPY', 'ين ياباني', minorUnit: 0),
          currencyJson('USD', 'دولار أمريكي', symbol: r'$'),
        ],
      })
      ..on('GET /contacts', (request) => _in(request, contactsPage))
      ..on('GET /dues', (request) => _in(request, duesPage));
    people = [
      contactJson(
        'mona',
        'منى السيد',
        balance: balanceJson(receivable: [money(500000), money(2000, 'USD')], payable: [money(75050)]),
        roles: {'client', 'person'},
        update: _can('contacts.update'),
        delete: _can('contacts.delete'),
      ),
      contactJson(
        'nour',
        'شركة النور للتوريدات',
        roles: {'vendor'},
        details: false,
        balance: balanceJson(payable: [money(1200000)]),
        update: _can('contacts.update'),
        delete: _can('contacts.delete'),
      ),
      contactJson('omar', 'عمر', details: false, update: _can('contacts.update'), delete: _can('contacts.delete')),
    ];
    owed = [
      dueJson('d1', on: '2026-12-01', overdue: true, update: _can('dues.update')),
      dueJson(
        'd2',
        title: 'تصميم شعار',
        amount: 200000,
        settled: 50000,
        status: 'partial',
        on: '2027-01-10',
        update: _can('dues.update'),
      ),
      dueJson(
        'd3',
        contact: 'nour',
        name: 'شركة النور للتوريدات',
        direction: 'payable',
        title: 'توريد أقمشة',
        amount: 1200000,
        update: _can('dues.update'),
      ),
    ];
  }

  final List<String> permissions;
  final String type;
  final String? persona;

  /// The keys of the home page, in the current workspace.
  List<String> widgets = const [];
  List<String> quickActions = const [];

  /// Members and open invitations, as the limits count them.
  final int members;
  final FakeAttachmentSource? source;

  bool _can(String permission) => permissions.contains(permission);

  Map<String, dynamic> capabilities(String workspace) => {
    ...capabilitiesJson(
      workspaceId: workspace,
      permissions: permissions,
      nav: [
        {'key': 'dashboard', 'route': '/app', 'icon': 'home'},
        if (_can('contacts.view')) {'key': 'contacts', 'route': '/app/contacts', 'icon': 'users'},
        if (_can('dues.view')) {'key': 'dues', 'route': '/app/dues', 'icon': 'hand-coins'},
      ],
      widgets: [
        for (final key in widgets) {'key': key, 'size': 'sm'},
      ],
      quickActions: quickActions,
    ),
    'workspace': {
      'id': workspace,
      'type': workspace == '01WSHOME' ? type : 'business',
      'base_currency': 'EGP',
      'budget_mode': 'none',
    },
    'limits': {
      'members': {'used': members, 'limit': null, 'period': null},
    },
  };

  // The API ----------------------------------------------------------------------------------------------------

  late List<Map<String, dynamic>> people;
  late List<Map<String, dynamic>> owed;
  Map<String, dynamic>? totals;

  /// The other workspace is empty.
  http.Response _in(http.Request request, Map<String, dynamic> Function(Map<String, String> query) page) =>
      FakeApi.jsonResponse(
        request.headers['X-Workspace-Id'] == '01WSHOME'
            ? page(request.url.queryParameters)
            : pageJson(const [], totals: totalsJson()),
      );

  Map<String, dynamic> contactsPage(Map<String, String> query) {
    final search = query['filter[search]'] ?? '';
    final role = query['filter[role]'];
    return pageJson([
      for (final person in people)
        if ('${person['is_archived']}' == query['filter[is_archived]'] &&
            (person['name'] as String).contains(search) &&
            (role == null || person['is_$role'] == true))
          {...person, if (!_can('dues.view')) 'balance': null},
    ]);
  }

  Map<String, dynamic> duesPage(Map<String, String> query) {
    final statuses = query['filter[status]']?.split(',');
    final found = [
      for (final due in owed)
        if ((query['filter[contact_id]'] ?? contactOf(due)) == contactOf(due) &&
            (query['filter[direction]'] ?? due['direction']) == due['direction'] &&
            (query['filter[kind]'] ?? due['kind']) == due['kind'] &&
            (statuses == null || statuses.contains(due['status'])) &&
            (query['filter[overdue]'] != 'true' || due['is_overdue'] == true))
          due,
    ];
    int sum(String direction, String key) => found
        .where((due) => due['direction'] == direction && due['status'] != 'cancelled')
        .fold(0, (sum, due) => sum + ((due[key] as Map)['amount'] as int));
    return pageJson(
      found,
      totals:
          totals ??
          totalsJson(
            receivable: sum('receivable', 'remaining'),
            payable: sum('payable', 'remaining'),
            receivableAmount: sum('receivable', 'amount'),
            payableAmount: sum('payable', 'amount'),
          ),
    );
  }

  static Object? contactOf(Map<String, dynamic> due) => (due['contact'] as Map)['id'];

  /// Lets the API answer for the contact [id], with its balance.
  void knowsContact(String id, {Map<String, dynamic>? inBase}) {
    Map<String, dynamic> find() => people.firstWhere((person) => person['id'] == id);
    api
      ..on(
        'GET /contacts/$id',
        (_) => FakeApi.jsonResponse({
          'data': {...find(), if (!_can('dues.view')) 'balance': null},
        }),
      )
      ..on('GET /contacts/$id/balance', (_) {
        final open = find()['balance'] as Map<String, dynamic>;
        return FakeApi.jsonResponse(inBase ?? inBaseJson(id, open, receivable: 500000, payable: 75050));
      })
      ..on('PATCH /contacts/$id', (request) {
        final changes = jsonDecode(request.body) as Map<String, dynamic>;
        people = [
          for (final person in people) person['id'] == id ? {...person, ...changes} : person,
        ];
        return FakeApi.jsonResponse({'data': find()});
      })
      ..on('DELETE /contacts/$id', (_) {
        people = [...people.where((person) => person['id'] != id)];
        return http.Response('', 204);
      });
  }

  /// Lets the API answer for the due [id].
  void knowsDue(String id) {
    http.Response answer() {
      final due = owed.where((due) => due['id'] == id).firstOrNull;
      return due == null ? FakeApi.error(404, 'not_found', 'Not found.') : FakeApi.jsonResponse({'data': due});
    }

    api
      ..on('GET /dues/$id', (_) => answer())
      ..on('PATCH /dues/$id', (request) {
        final changes = jsonDecode(request.body) as Map<String, dynamic>;
        final cancelled = changes.remove('is_cancelled');
        owed = [
          for (final due in owed)
            due['id'] == id
                ? {...due, ...changes, if (cancelled != null) 'status': cancelled == true ? 'cancelled' : 'open'}
                : due,
        ];
        return answer();
      })
      ..on('DELETE /dues/$id', (_) {
        owed = [...owed.where((due) => due['id'] != id)];
        return http.Response('', 204);
      });
  }

  /// Takes new contacts (`new1`, `new2`...).
  void takesContacts() => api.on('POST /contacts', (request) {
    final body = jsonDecode(request.body) as Map<String, dynamic>;
    final id = 'new${api.sent('POST /contacts').length}';
    final made = {...contactJson(id, body['name'] as String, details: false), ...body};
    people = [...people, made];
    return FakeApi.jsonResponse({'data': made}, 201);
  });

  /// Takes new dues. Like the API, it answers the same key with the same due.
  void takesDues() => api.on('POST /dues', recordDue);

  final _recorded = <String, Map<String, dynamic>>{};

  http.Response recordDue(http.Request request) {
    final due = _recorded.putIfAbsent(request.headers['Idempotency-Key']!, () {
      final body = jsonDecode(request.body) as Map<String, dynamic>;
      final id = 'made${_recorded.length + 1}';
      final amount = body['amount'] as Map<String, dynamic>;
      final made = {
        ...dueJson(
          id,
          contact: body['contact_id'] as String,
          name: people.firstWhere((person) => person['id'] == body['contact_id'])['name'] as String,
          direction: body['direction'] as String,
          title: body['title'] as String,
          amount: amount['amount'] as int,
          currency: amount['currency'] as String,
          on: body['due_on'] as String?,
          notes: body['notes'] as String?,
        ),
      };
      owed = [...owed, made];
      knowsDue(id);
      return made;
    });
    return FakeApi.jsonResponse({'data': due}, 201);
  }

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

  /// Starts the app and goes to an entry of the navigation: `contacts` or `dues`.
  Future<void> go(WidgetTester tester, String entry, {bool small = true}) async {
    await pump(tester, small: small);
    await tester.tap(find.byKey(ValueKey('nav-$entry')));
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

/// Types a search and waits for the pause after which the API is asked.
Future<void> search(WidgetTester tester, String key, String value) async {
  await scrollTo(tester, find.byKey(Key(key)));
  await type(tester, key, value);
  await tester.pump(const Duration(milliseconds: 400));
  await tester.pumpAndSettle();
}

/// Types into a field that is not an `AppTextField` or has a list around it.
Future<void> fill(WidgetTester tester, String key, String value) async {
  await scrollTo(tester, find.byKey(Key(key)));
  await type(tester, key, value);
  await tester.pumpAndSettle();
}

Finder byKey(String key) => find.byKey(ValueKey(key));
