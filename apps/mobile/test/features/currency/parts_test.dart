import 'dart:async';

import 'package:flutter/semantics.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:malyaty/core/api/api_failure.dart';
import 'package:malyaty/core/money/money_formatter.dart';
import 'package:malyaty/core/widgets/widgets.dart';
import 'package:malyaty/features/currency/currency_feature.dart';
import 'package:malyaty/features/currency/domain/typed_number.dart';
import 'package:material_ui/material_ui.dart';

import '../../support/fakes.dart';
import '../../support/harness.dart';
import 'support.dart';

void main() {
  group('the currency picker', () {
    Finder row(String code) => find.byKey(ValueKey('pick-$code'));

    /// Opens it over the app, as a form of another feature will.
    Future<(Harness, Currency? Function())> open(
      WidgetTester tester, {
      String language = 'ar',
      String? current,
      void Function(FakeApi api)? prepare,
    }) async {
      // The module is off: the member holds nothing of it.
      final h = currencyHarness(language: language, permissions: const []);
      prepare?.call(h.api);
      await h.pump(tester, small: true);
      Currency? result;
      unawaited(pickCurrency(tester.element(moreTab), current: current).then((value) => result = value));
      await tester.pumpAndSettle();
      return (h, () => result);
    }

    for (final language in ['ar', 'en']) {
      testWidgets('works while the module is off, base first, found in both languages ($language)', (tester) async {
        final (h, result) = await open(tester, language: language, current: 'EGP');
        expect(h.api.sent('GET /currencies').single.headers, isNot(contains('X-Workspace-Id')));
        expect(inside(row('EGP'), t('workspace.base_currency', language: language)), findsOneWidget);
        expect(tester.getTopLeft(row('EGP')).dy, lessThan(tester.getTopLeft(row('USD')).dy));
        for (final query in ['kwd', 'دينار', 'dinar']) {
          await write(tester, 'currency-search', query);
          expect(row('KWD'), findsOneWidget, reason: query);
          expect(row('USD'), findsNothing);
        }
        await write(tester, 'currency-search', 'zzz');
        expect(find.text(t('common.no_match', language: language)), findsOneWidget);
        await write(tester, 'currency-search', 'kwd');
        await tapVisible(tester, row('KWD'));
        expect((result()?.code, result()?.minorUnit), ('KWD', 3));
      });
    }

    testWidgets('an error with a way to try again, then the last answer without a connection', (tester) async {
      final (h, _) = await open(tester, prepare: (api) => api.fails('GET /currencies', 500, 'server_error'));
      h.api.json('GET /currencies', currenciesJson());
      await tapVisible(tester, find.text(t('common.try_again')));
      expect(row('EGP'), findsOneWidget);

      h.api.offline = true;
      h.container.invalidate(currenciesProvider);
      await tester.pumpAndSettle();
      expect(row('EGP'), findsOneWidget);
      expect(find.text(t('home.offline')), findsOneWidget);
    });
  });

  testWidgets('the decimals of a currency come from the API, for every amount in the app', (tester) async {
    final h = currencyHarness();
    h.api.json('GET /currencies', {
      'data': [currencyJson('NEW', 'New', minorUnit: 4), currencyJson('EGP', 'جنيه مصري')],
    });
    await h.pump(tester);
    h.container.listen(currenciesProvider, (_, _) {});
    await tester.pumpAndSettle();
    expect(h.container.read(moneyFormatterProvider).exponentOf('NEW'), 4);
    expect(h.container.read(currencyExponentsProvider), {'NEW': 4}, reason: 'what is known already changes nothing');
  });

  group('the rate for a form', () {
    Future<AsyncValue<CurrencyRate?>> ask(
      WidgetTester tester,
      RateQuestion question, {
      void Function(FakeApi api)? prepare,
    }) async {
      final h = currencyHarness();
      prepare?.call(h.api);
      await h.pump(tester);
      final answer = h.container.listen(exchangeRateProvider(question), (_, _) {});
      await tester.pumpAndSettle();
      return answer.read();
    }

    testWidgets('to and from the base currency, with its source and its day', (tester) async {
      final rate = (await ask(tester, (from: 'KWD', to: 'EGP', on: '2026-12-22'))).value!;
      expect((formatRate(rate.number), rate.rateOn, rate.source), ('176.85', '2026-12-19', RateSource.feed));
      expect(rate.isOlderThan('2026-12-22'), isTrue);
    });

    testWidgets('the base currency in a foreign one', (tester) async {
      final rate = (await ask(tester, (from: 'EGP', to: 'USD', on: null))).value!;
      expect((rate.base, rate.quote, formatRate(rate.number)), ('EGP', 'USD', '0.01844'));
    });

    testWidgets('a currency to itself asks nobody', (tester) async {
      final rate = (await ask(tester, (from: 'USD', to: 'USD', on: '2026-12-01'))).value!;
      expect((formatRate(rate.number), rate.source), ('1', RateSource.same));
    });

    testWidgets('nobody knows one', (tester) async {
      final answer = await ask(tester, (from: 'XYZ', to: 'EGP', on: null));
      expect((answer.hasValue, answer.value), (true, null));
    });

    testWidgets('a day to come gets the rate of today', (tester) async {
      final answer = await ask(
        tester,
        (from: 'USD', to: 'EGP', on: '2027-01-05'),
        prepare: (api) => api.on(
          'GET /exchange-rates',
          (r) => r.url.queryParameters.containsKey('on')
              ? FakeApi.error(422, 'validation_failed', 'No.', {
                  'fields': {
                    'on': ['Not a day to come.'],
                  },
                })
              : FakeApi.jsonResponse(ratesJson()),
        ),
      );
      expect(answer.value!.rateOn, today);
    });

    testWidgets('the module is off', (tester) async {
      final answer = await ask(tester, (
        from: 'USD',
        to: 'EGP',
        on: null,
      ), prepare: (api) => api.fails('GET /exchange-rates', 403, 'module_disabled'));
      expect((answer.error! as ApiFailure).code, 'module_disabled');
    });
  });

  group('the amount field', () {
    final field = find.byKey(const Key('amount'));

    Future<_FormState> open(
      WidgetTester tester, {
      String language = 'ar',
      String currency = 'EGP',
      int? amount,
      bool emptyIsZero = false,
    }) async {
      final h = currencyHarness(language: language);
      await h.pump(tester, small: true);
      unawaited(
        Navigator.of(tester.element(moreTab)).push(
          MaterialPageRoute<void>(
            builder: (_) => _Form(currency: currency, amount: amount, emptyIsZero: emptyIsZero),
          ),
        ),
      );
      await tester.pumpAndSettle();
      return tester.state(find.byType(_Form));
    }

    String text(WidgetTester tester) => shown(tester, 'amount');
    void leave(WidgetTester tester) => FocusManager.instance.primaryFocus!.unfocus();
    final other = find.byKey(const Key('number-read-other'));

    /// Types [keys] one after the other, as a keypad does.
    Future<void> press(WidgetTester tester, String keys) async {
      await tester.showKeyboard(find.descendant(of: field, matching: find.byType(TextField)));
      for (final key in keys.split('')) {
        final now = text(tester);
        tester.testTextInput.updateEditingValue(
          TextEditingValue(
            text: '$now$key',
            selection: TextSelection.collapsed(offset: now.length + 1),
          ),
        );
        await tester.pump();
      }
      await tester.pumpAndSettle();
    }

    for (final language in ['ar', 'en']) {
      testWidgets('a comma between thousands typed key by key, and how it was read ($language)', (tester) async {
        final form = await open(tester, language: language);
        await press(tester, '1,250');
        expect(form.amount, const Money(125000, 'EGP'));
        final sum = language == 'ar' ? '\u20661,250\u2069\u00A0ج.م' : 'EGP\u00A0\u20661,250\u2069';
        await scrollTo(tester, find.text(t('amount.reads_as', language: language, params: {'number': sum})));
        expect(other, findsNothing, reason: 'three decimals are none in EGP');
        leave(tester);
        await tester.pumpAndSettle();
        expect(text(tester), '1,250');
        await tester.showKeyboard(find.descendant(of: field, matching: find.byType(TextField)));
        await tester.pumpAndSettle();
        expect(text(tester), '1250', reason: 'a digit taken out of 1,250 would leave 1,20');
      });

      testWidgets('a keypad that has only a comma types decimals, three of them too ($language)', (tester) async {
        final form = await open(tester, language: language);
        for (final (keys, amount) in [('12,5', 1250), ('12,50', 1250)]) {
          await write(tester, 'amount', '');
          await press(tester, keys);
          expect(form.amount, Money(amount, 'EGP'), reason: keys);
        }
        await write(tester, 'amount', '');
        form.show('KWD');
        await tester.pumpAndSettle();
        await press(tester, '12,505');
        expect(form.amount, const Money(12505000, 'KWD'), reason: 'as on the web');
        await tapVisible(tester, other);
        expect(form.amount, const Money(12505, 'KWD'));
        expect(text(tester), '12.505');
        expect(find.byKey(const Key('number-reads-as')), findsNothing);
      });
    }

    testWidgets('a point before three digits is no amount in EGP, and two signs are no number', (tester) async {
      final form = await open(tester);
      await press(tester, '1.250');
      expect(form.amount, isNull);
      expect(find.text(t('amount.decimals', params: {'currency': 'ج.م', 'count': 2})), findsOneWidget);
      await write(tester, 'amount', '');
      await press(tester, '1,250,5');
      expect(find.text(t('amount.number')), findsNothing, reason: 'two more digits make it one');
      leave(tester);
      await tester.pumpAndSettle();
      expect(form.amount, isNull);
      await scrollTo(tester, find.text(t('amount.number')));
    });

    for (final language in ['ar', 'en']) {
      testWidgets('minor units out, whatever digits go in ($language)', (tester) async {
        final form = await open(tester, language: language);
        expect(find.text(language == 'ar' ? 'ج.م' : 'EGP'), findsOneWidget);
        await write(tester, 'amount', '١٢٥٠٫٥');
        expect(text(tester), '1250.5');
        expect(form.amount, const Money(125050, 'EGP'));
        leave(tester);
        await tester.pumpAndSettle();
        expect(text(tester), '1,250.5', reason: 'as it was understood');
        await write(tester, 'amount', '');
        expect(form.amount, isNull);
        expect(find.text(t('validation.required', language: language)), findsNothing);

        await write(tester, 'amount', '12.345');
        expect(form.amount, isNull, reason: 'never rounded');
        final label = language == 'ar' ? 'ج.م' : 'EGP';
        expect(
          find.text(t('amount.decimals', language: language, params: {'currency': label, 'count': 2})),
          findsOneWidget,
        );

        // The same digits in dinars are an amount, and in yen they are not.
        form.show('KWD');
        await tester.pumpAndSettle();
        expect(form.amount, const Money(12345, 'KWD'));
        form.show('JPY');
        await tester.pumpAndSettle();
        expect(form.amount, isNull);
        expect(find.text(t('amount.no_decimals', language: language, params: {'currency': 'JPY'})), findsOneWidget);
      });
    }

    testWidgets('where nothing is as good as 0, an empty field gives 0 and only no amount gives null', (tester) async {
      final form = await open(tester, emptyIsZero: true);
      await write(tester, 'amount', '5');
      await write(tester, 'amount', '');
      expect(form.amount, const Money(0, 'EGP'));
      await write(tester, 'amount', '1.2.3');
      expect(form.amount, isNull);
    });

    testWidgets('a form can tell an empty field from one with no amount in it', (tester) async {
      final form = await open(tester);
      await write(tester, 'amount', '1.2.3');
      expect((form.amount, form.isUnreadable), (null, true));
      await write(tester, 'amount', '');
      expect((form.amount, form.isUnreadable), (null, false));
      await write(tester, 'amount', '5');
      expect((form.amount, form.isUnreadable), (const Money(500, 'EGP'), false));
    });

    testWidgets('the keypad has decimals only where the currency does', (tester) async {
      final form = await open(tester);
      TextInputType? keypad() =>
          tester.widget<TextField>(find.descendant(of: field, matching: find.byType(TextField))).keyboardType;
      expect(keypad(), const TextInputType.numberWithOptions(decimal: true));
      form.show('JPY');
      await tester.pumpAndSettle();
      expect(keypad(), const TextInputType.numberWithOptions());
    });

    testWidgets('starts with an amount, and too large a one is said', (tester) async {
      final form = await open(tester, amount: 425050);
      expect(text(tester), '4,250.50');
      await write(tester, 'amount', '99999999999999999');
      expect(form.amount, isNull);
      expect(find.text(t('amount.too_large')), findsOneWidget);
    });

    testWidgets('a long amount gets smaller figures instead of being cut', (tester) async {
      await open(tester);
      double size() =>
          tester.widget<TextField>(find.descendant(of: field, matching: find.byType(TextField))).style!.fontSize!;
      expect(size(), 32);
      await write(tester, 'amount', '125000000.50');
      expect(size(), lessThan(32));
      final editable = tester.renderObject<RenderBox>(find.descendant(of: field, matching: find.byType(EditableText)));
      final painter = TextPainter(
        text: TextSpan(
          text: text(tester),
          style: tester.widget<EditableText>(find.descendant(of: field, matching: find.byType(EditableText))).style,
        ),
        textDirection: TextDirection.ltr,
        textScaler: const TextScaler.linear(1.5),
      )..layout();
      expect(painter.width, lessThanOrEqualTo(editable.size.width));
    });

    testWidgets('a screen reader hears what the field is for, and the currency is a button', (tester) async {
      final semantics = tester.ensureSemantics();
      final form = await open(tester);
      expect(find.bySemanticsLabel(RegExp('المبلغ، ج.م')), findsOneWidget);
      await tester.tap(find.byKey(const Key('amount-currency')));
      expect(form.asked, 1);
      expect(
        tester.getSemantics(find.byKey(const Key('amount-currency'))).getSemanticsData().hasAction(SemanticsAction.tap),
        isTrue,
      );
      expect(tester.getSize(find.byKey(const Key('amount-currency'))).height, greaterThanOrEqualTo(44));
      semantics.dispose();
    });
  });

  test('the largest amount is the one the API takes', () => expect(largestAmount, 9007199254740991));
}

/// A form of another feature.
class _Form extends StatefulWidget {
  const _Form({required this.currency, this.amount, this.emptyIsZero = false});

  final String currency;
  final int? amount;
  final bool emptyIsZero;

  @override
  State<_Form> createState() => _FormState();
}

class _FormState extends State<_Form> {
  late String currency = widget.currency;
  Money? amount;
  bool isUnreadable = false;
  int asked = 0;

  void show(String code) => setState(() => currency = code);

  @override
  Widget build(BuildContext context) => AppPage(
    title: 'Form',
    children: [
      AmountField(
        key: const Key('amount'),
        label: 'المبلغ',
        currency: currency,
        initialAmount: widget.amount,
        emptyIsZero: widget.emptyIsZero,
        onUnreadable: (unreadable) => isUnreadable = unreadable,
        onChanged: (money) => setState(() => amount = money),
        onCurrencyTap: () => asked++,
      ),
    ],
  );
}
