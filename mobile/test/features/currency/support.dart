import 'package:flutter_test/flutter_test.dart';
import 'package:malyaty/app/app_strings.dart';
import 'package:malyaty/features/currency/currency_feature.dart';
import 'package:malyaty/features/currency/l10n/strings_ar.dart';
import 'package:malyaty/features/currency/l10n/strings_en.dart';
import 'package:material_ui/material_ui.dart';

import '../../support/fakes.dart';
import '../../support/fixtures.dart';
import '../../support/harness.dart';

const manager = ['multi_currency.view', 'multi_currency.manage'];

/// The day it is in the harness.
const today = '2026-12-22';

/// The string for [key], the shell's or the feature's.
String t(String key, {String language = 'ar', Map<String, Object?> params = const {}}) =>
    AppStrings(Locale(language), const {'ar': currencyAr, 'en': currencyEn}).t(key, params);

/// `54.23 EGP` as the screens write it.
String price(String number, String currency) => '\u2066$number\u2069\u00A0$currency';

Map<String, dynamic> currencyJson(String code, String name, {int minorUnit = 2, String? symbol}) => {
  'code': code,
  'name': name,
  'symbol': symbol ?? code,
  'minor_unit': minorUnit,
};

Map<String, dynamic> currenciesJson({bool arabic = true}) => {
  'data': [
    currencyJson('AED', arabic ? 'درهم إماراتي' : 'United Arab Emirates Dirham'),
    currencyJson('EGP', arabic ? 'جنيه مصري' : 'Egyptian Pound', symbol: arabic ? 'ج.م.' : 'E£'),
    currencyJson('IRR', arabic ? 'ريال إيراني' : 'Iranian Rial'),
    currencyJson('JPY', arabic ? 'ين ياباني' : 'Japanese Yen', minorUnit: 0, symbol: '¥'),
    currencyJson('KWD', arabic ? 'دينار كويتي' : 'Kuwaiti Dinar', minorUnit: 3),
    currencyJson('SEK', arabic ? 'كرونة سويدية' : 'Swedish Krona'),
    currencyJson('USD', arabic ? 'دولار أمريكي' : 'US Dollar', symbol: r'$'),
  ],
};

Map<String, dynamic> rateJson(
  String base,
  String rate, {
  String quote = 'EGP',
  String on = today,
  bool own = false,
  bool derived = false,
}) => {
  'base': base,
  'quote': quote,
  'rate': rate,
  'rate_on': on,
  'source': own ? 'override' : 'feed',
  'provider': own ? null : 'frankfurter',
  'derived': derived,
};

Map<String, dynamic> ratesJson({String on = today, List<Map<String, dynamic>>? rates, String base = 'EGP'}) => {
  'data':
      rates ??
      [
        rateJson('AED', '14.76650000', derived: true),
        rateJson('IRR', '0.00003870', derived: true),
        rateJson('JPY', '0.34620000', derived: true),
        rateJson('KWD', '176.85000000', on: '2026-12-19'),
        rateJson('SEK', '5.80000000', own: true),
        rateJson('USD', '54.23000000'),
      ],
  'meta': {'on': on, 'base_currency': base},
};

/// A harness with this feature and an API that knows currencies and rates.
Harness currencyHarness({String language = 'ar', List<String> permissions = manager}) {
  final h = Harness(language: language, features: [currencyFeature]);
  h.api
    ..json('GET /me/capabilities', capabilitiesJson(permissions: permissions))
    ..on('GET /currencies', (r) => FakeApi.jsonResponse(currenciesJson(arabic: r.headers['Accept-Language'] == 'ar')))
    ..on('GET /exchange-rates', (r) => FakeApi.jsonResponse(ratesJson(on: r.url.queryParameters['on'] ?? today)));
  return h;
}

final moreTab = find.byKey(const ValueKey('nav-\u0000more'));

/// Starts the app and opens "Exchange rates".
Future<Harness> openRates(
  WidgetTester tester, {
  String language = 'ar',
  List<String> permissions = manager,
  bool small = true,
  void Function(FakeApi api)? prepare,
}) async {
  final h = currencyHarness(language: language, permissions: permissions);
  prepare?.call(h.api);
  await h.pump(tester, small: small);
  await openRatesRow(tester);
  return h;
}

Future<void> openRatesRow(WidgetTester tester) async {
  await tester.tap(moreTab);
  await tester.pumpAndSettle();
  await tapVisible(tester, find.byKey(const Key('more-exchange-rates')));
}

Finder rate(String code) => find.byKey(ValueKey('rate-$code'));

Finder inside(Finder parent, String words) => find.descendant(of: parent, matching: find.text(words));

/// Types into a field and shows what follows from it.
Future<void> write(WidgetTester tester, String key, String value) async {
  await scrollTo(tester, find.byKey(Key(key)));
  await type(tester, key, value);
  await tester.pumpAndSettle();
}

String shown(WidgetTester tester, String key) => tester
    .widget<TextField>(find.descendant(of: find.byKey(Key(key)), matching: find.byType(TextField)))
    .controller!
    .text;
