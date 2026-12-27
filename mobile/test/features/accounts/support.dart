import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:malyaty/app/app_strings.dart';
import 'package:malyaty/features/accounts/accounts_feature.dart';
import 'package:malyaty/features/accounts/l10n/strings_ar.dart';
import 'package:malyaty/features/accounts/l10n/strings_en.dart';
import 'package:malyaty/features/currency/currency_feature.dart';
import 'package:malyaty/features/currency/l10n/strings_ar.dart';
import 'package:malyaty/features/currency/l10n/strings_en.dart';
import 'package:material_ui/material_ui.dart';

import '../../support/fakes.dart';
import '../../support/fixtures.dart';
import '../../support/harness.dart';

const allAccountRights = [
  'accounts.view',
  'accounts.create',
  'accounts.update',
  'accounts.delete',
  'accounts.manage',
  'entitlements.manage',
  'tenancy.view',
];

/// The string for [key], the shell's or the feature's.
String t(String key, {String language = 'ar', Map<String, Object?> params = const {}}) =>
    AppStrings(Locale(language), const {
      'ar': {...accountsAr, ...currencyAr},
      'en': {...accountsEn, ...currencyEn},
    }).t(key, params);

Map<String, dynamic> moneyJson(int amount, [String currency = 'EGP']) => {'amount': amount, 'currency': currency};

Map<String, dynamic> accountJson(
  String id,
  String name, {
  String type = 'bank',
  int balance = 0,
  int? opening,
  String currency = 'EGP',
  String openingOn = '2026-12-01',
  String? institution,
  String? lastFour,
  bool private = false,
  String? holder,
  bool? spend,
  bool archived = false,
  bool can = true,
  bool? canTurn,
  bool check = false,
}) => {
  'id': id,
  'type': type,
  'name': name,
  'currency': currency,
  'opening_balance': moneyJson(opening ?? balance, currency),
  'opening_on': openingOn,
  'current_balance': moneyJson(balance, currency),
  'institution': institution,
  'last_four': lastFour,
  'visibility': private ? 'private' : 'workspace',
  'owner_user_id': private ? '01USER' : null,
  'holder': holder == null ? null : {'id': 'U$holder', 'name': holder},
  'include_in_safe_to_spend': spend ?? !const ['credit_card', 'custody'].contains(type),
  'is_archived': archived,
  'sort': 0,
  'can': {
    'update': can,
    'delete': can,
    'archive': can,
    'change_visibility': canTurn ?? (can && type != 'custody'),
    'reconcile': check && !archived,
  },
  'created_at': '2026-12-01T10:00:00Z',
};

Map<String, dynamic> totalsJson({
  int assets = 1690050,
  int debts = -350000,
  String base = 'EGP',
  bool converted = false,
  String? ratesOn,
  List<String> missing = const [],
}) => {
  'assets': moneyJson(assets, base),
  'debts': moneyJson(debts, base),
  'net': moneyJson(assets + debts, base),
  'is_converted': converted,
  'rates_on': ratesOn,
  'missing_currencies': missing,
};

/// One of each kind. [can] false is what a viewer gets: nothing may be changed.
List<Map<String, dynamic>> someAccounts({bool can = true}) => [
  accountJson('cash', 'نقدية البيت', type: 'cash', balance: 145000, can: can),
  accountJson(
    'salary',
    'حساب الراتب',
    balance: 1240050,
    opening: 500000,
    institution: 'البنك الأهلي',
    lastFour: '1234',
    can: can,
  ),
  accountJson('wallet', 'محفظة الهاتف', type: 'wallet', balance: 65000, private: can, can: can),
  accountJson('visa', 'بطاقة المشتريات', type: 'credit_card', balance: -350000, lastFour: '9876', can: can),
  accountJson('dollars', 'توفير بالدولار', balance: 45000, currency: 'USD', can: can),
  accountJson('old', 'حساب قديم', balance: 100, archived: true, can: can),
];

/// Answers `GET /accounts` as the API does: the accounts in use or the archive, with the totals of the ones in use.
void serveAccounts(FakeApi api, List<Map<String, dynamic>> accounts, {Map<String, dynamic>? totals}) =>
    api.on('GET /accounts', (request) => accountsAnswer(request, accounts, totals: totals));

http.Response accountsAnswer(
  http.Request request,
  List<Map<String, dynamic>> accounts, {
  Map<String, dynamic>? totals,
}) {
  final archived = request.url.queryParameters['filter[is_archived]'] == 'true';
  return FakeApi.jsonResponse({
    'data': [
      for (final account in accounts)
        if (account['is_archived'] == archived) account,
    ],
    'meta': {'next_cursor': null, 'totals': archived ? totalsJson(assets: 0, debts: 0) : totals ?? totalsJson()},
  });
}

Map<String, dynamic> accountCapabilities({
  List<String> permissions = allAccountRights,
  String type = 'personal',
  String workspaceId = '01WSHOME',
  bool widget = false,
}) {
  final json = capabilitiesJson(
    workspaceId: workspaceId,
    permissions: permissions,
    nav: [
      {'key': 'accounts', 'route': '/app/accounts', 'icon': 'wallet'},
    ],
    widgets: [
      if (widget) {'key': 'account_balances', 'size': 'sm'},
    ],
  );
  return {
    ...json,
    'workspace': {...json['workspace'] as Map<String, dynamic>, 'type': type},
  };
}

/// A harness with this feature and an API that knows [accounts].
Harness accountsHarness({
  String language = 'ar',
  List<String> permissions = allAccountRights,
  String type = 'personal',
  bool widget = false,
  List<Map<String, dynamic>>? accounts,
  Map<String, dynamic>? totals,
}) {
  final h = Harness(language: language, features: [currencyFeature, accountsFeature]);
  h.api
    ..json('GET /me/workspaces', {
      'data': [workspaceJson(type: type)],
    })
    ..json('GET /me/capabilities', accountCapabilities(permissions: permissions, type: type, widget: widget))
    ..json('GET /currencies', {
      'data': [
        for (final (code, name, unit) in [
          ('EGP', 'جنيه مصري', 2),
          ('KWD', 'دينار كويتي', 3),
          ('USD', 'دولار أمريكي', 2),
        ])
          {'code': code, 'name': name, 'symbol': code, 'minor_unit': unit},
      ],
    });
  for (final id in ['cash', 'salary', 'wallet', 'visa', 'dollars', 'old', 'mine']) {
    h.api.json('GET /accounts/$id/reconciliations', {
      'data': <Object>[],
      'meta': {'next_cursor': null},
    });
  }
  serveAccounts(h.api, accounts ?? someAccounts(can: permissions.contains('accounts.manage')), totals: totals);
  return h;
}

final accountsTab = find.byKey(const ValueKey('nav-accounts'));

/// Starts the app and opens the accounts.
Future<Harness> openAccounts(
  WidgetTester tester, {
  String language = 'ar',
  List<String> permissions = allAccountRights,
  String type = 'personal',
  bool small = true,
  List<Map<String, dynamic>>? accounts,
  Map<String, dynamic>? totals,
  void Function(Harness h)? prepare,
}) async {
  final h = accountsHarness(
    language: language,
    permissions: permissions,
    type: type,
    accounts: accounts,
    totals: totals,
  );
  prepare?.call(h);
  await h.pump(tester, small: small);
  await tester.tap(accountsTab);
  await tester.pumpAndSettle();
  return h;
}

Finder account(String id) => find.byKey(ValueKey('account-$id'));

Finder inside(Finder parent, String words) => find.descendant(of: parent, matching: find.text(words));

/// Opens the account [id] from the list.
Future<void> openAccount(WidgetTester tester, String id) => tapVisible(tester, account(id));

/// Answers the question in front with the button that says [label].
Future<void> answer(WidgetTester tester, String label) async {
  await tester.tap(find.descendant(of: find.byType(AlertDialog), matching: find.text(label)).last);
  await tester.pumpAndSettle();
}

/// Opens the form for a new account of [type].
Future<void> openForm(WidgetTester tester, String type) async {
  await tapVisible(tester, find.byKey(const Key('accounts-add')));
  await tapVisible(tester, find.byKey(ValueKey('account-type-$type')));
}

/// Types into a field that may be out of sight.
Future<void> write(WidgetTester tester, String key, String value) async {
  await scrollTo(tester, find.byKey(Key(key)));
  await type(tester, key, value);
  await tester.pumpAndSettle();
}
