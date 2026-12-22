import 'package:flutter/widgets.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:malyaty/app/app_strings.dart';
import 'package:malyaty/core/money/money_formatter.dart';
import 'package:malyaty/core/privacy/balance_visibility.dart';
import 'package:malyaty/core/storage/storage_providers.dart';
import 'package:malyaty/core/widgets/money_text.dart';

import '../support/fakes.dart';

/// Without the invisible marks that keep the number left to right.
String plain(String text) => text.replaceAll(RegExp('[\u2066\u2069]'), '');

void main() {
  const en = MoneyFormatter(languageCode: 'en', hidden: false);
  const ar = MoneyFormatter(languageCode: 'ar', hidden: false);

  test('uses the exponent of the currency: 2, 0 and 3 digits', () {
    expect(en.format(const Money(125050, 'EGP')), 'EGP 1,250.50');
    expect(en.format(const Money(125050, 'JPY')), 'JPY 125,050');
    expect(en.format(const Money(125050, 'KWD')), 'KWD 125.050');
    expect(en.format(const Money(5, 'EGP')), 'EGP 0.05');
    expect(en.format(const Money(5, 'KWD')), 'KWD 0.005');
  });

  test('hides a zero fraction unless it is asked for', () {
    expect(en.format(const Money(425000, 'EGP')), 'EGP 4,250');
    expect(en.format(const Money(425000, 'EGP'), fraction: MoneyFraction.always), 'EGP 4,250.00');
    expect(en.format(const Money(0, 'EGP')), 'EGP 0');
    expect(en.format(const Money(0, 'JPY'), fraction: MoneyFraction.always), 'JPY 0');
  });

  test('puts the currency after the number in Arabic, with Western digits', () {
    expect(plain(ar.format(const Money(425000, 'EGP'))), '4,250 ج.م');
    expect(plain(ar.format(const Money(125050, 'KWD'))), '125.050 د.ك');
    expect(plain(ar.format(const Money(1000, 'CHF'))), '10 CHF');
    expect(ar.format(const Money(-5000, 'EGP')), '\u2066-50\u2069 ج.م');
  });

  test('shows signs only where they belong', () {
    expect(en.format(const Money(-125050, 'EGP')), 'EGP -1,250.50');
    expect(en.format(const Money(-5, 'EGP')), 'EGP -0.05');
    expect(en.format(const Money(-5000, 'EGP'), sign: MoneySign.none), 'EGP 50');
    expect(en.format(const Money(5000, 'EGP'), sign: MoneySign.incoming), 'EGP +50');
    expect(en.format(const Money(5000, 'EGP'), sign: MoneySign.signed), 'EGP +50');
    expect(en.format(const Money(-5000, 'EGP'), sign: MoneySign.signed), 'EGP -50');
    expect(en.format(const Money(0, 'EGP'), sign: MoneySign.signed), 'EGP 0');
  });

  test('is exact where a float would not be', () {
    expect(en.format(const Money(9007199254740993, 'EGP')), 'EGP 90,071,992,547,409.93');
    expect(en.format(const Money(9223372036854775807, 'JPY')), 'JPY 9,223,372,036,854,775,807');
  });

  test('an exponent from the API wins over the built-in table', () {
    const formatter = MoneyFormatter(languageCode: 'en', hidden: false, exponents: {'XYZ': 4});
    expect(formatter.format(const Money(12345, 'XYZ')), 'XYZ 1.2345');
  });

  test('hidden shows neither the figure nor its sign', () {
    const hidden = MoneyFormatter(languageCode: 'en', hidden: true);
    expect(hidden.format(const Money(-125050, 'EGP'), sign: MoneySign.signed), 'EGP ••••');
  });

  test('reads and writes the shape of the API', () {
    final money = Money.fromJson(const {'amount': 125050, 'currency': 'EGP'});
    expect(money, const Money(125050, 'EGP'));
    expect(money.toJson(), {'amount': 125050, 'currency': 'EGP'});
  });

  for (final language in ['ar', 'en']) {
    testWidgets('MoneyText and the toggle in $language', (tester) async {
      final prefs = FakeKeyValueStore({'app.locale': language});
      final container = ProviderContainer(overrides: [keyValueStoreProvider.overrideWithValue(prefs)]);
      addTearDown(container.dispose);
      await tester.pumpWidget(
        UncontrolledProviderScope(
          container: container,
          child: Localizations(
            locale: Locale(language),
            delegates: const [AppStrings.delegate, DefaultWidgetsLocalizations.delegate],
            child: Directionality(
              textDirection: language == 'ar' ? TextDirection.rtl : TextDirection.ltr,
              child: const Center(child: MoneyText(Money(-425000, 'EGP'))),
            ),
          ),
        ),
      );

      final number = tester.getCenter(find.text('-4,250')).dx;
      final currency = tester.getCenter(find.text(language == 'ar' ? 'ج.م' : 'EGP')).dx;
      expect(currency, lessThan(number), reason: 'after the number read from the right, before it from the left');
      expect(tester.widget<Text>(find.text('-4,250')).textDirection, TextDirection.ltr);

      container.read(balanceHiddenProvider.notifier).toggle();
      await tester.pump();
      expect(find.text('-4,250'), findsNothing);
      expect(find.text('••••'), findsOneWidget);
      expect(prefs.values['privacy.hide_balances'], '1');
    });
  }
}
