import 'dart:async';

import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:material_ui/material_ui.dart';

import '../../support/fakes.dart';
import '../../support/harness.dart';
import 'support.dart';

void main() {
  const put = 'PUT /exchange-rates/override';
  const delete = 'DELETE /exchange-rates/override';
  final save = find.byKey(const Key('rate-save'));

  String words(WidgetTester tester, String key) => tester.widget<Text>(find.byKey(Key(key))).data!;

  Future<Harness> openRate(
    WidgetTester tester,
    String code, {
    String language = 'ar',
    void Function(FakeApi api)? prepare,
  }) async {
    final h = await openRates(tester, language: language, prepare: prepare);
    await tapVisible(tester, rate(code));
    return h;
  }

  for (final language in ['ar', 'en']) {
    String s(String key, [Map<String, Object?> params = const {}]) => t(key, language: language, params: params);
    final egp = language == 'ar' ? 'ج.م' : 'EGP';

    testWidgets('typed with Arabic digits, seen both ways round, saved for that day ($language)', (tester) async {
      final h = await openRate(tester, 'USD', language: language);
      await write(tester, 'rate-number', '٦٠٫٥');
      expect(shown(tester, 'rate-number'), '60.5');
      expect(words(tester, 'rate-preview'), s('rates.line', {'one': price('1', 'USD'), 'price': price('60.5', egp)}));
      expect(
        words(tester, 'rate-preview-opposite'),
        s('rates.line', {'one': price('1', egp), 'price': price('0.01653', 'USD')}),
      );
      final day = language == 'ar' ? '22 ديسمبر 2026' : 'Dec 22, 2026';
      await scrollTo(tester, find.text(s('rates.day_only', {'date': day})));
      expect(find.text(s('rates.far')), findsNothing);

      h.api.json(put, {'data': rateJson('USD', '60.50000000', own: true)});
      // The list loads again behind what was saved, which is on the screen at once.
      final again = Completer<http.Response>();
      h.api.on('GET /exchange-rates', (_) => again.future);
      await tester.tap(save);
      await tester.pumpAndSettle();
      expect(h.api.lastBody(put), {'on': today, 'base': 'USD', 'quote': 'EGP', 'rate': '60.5'});
      expect(find.text(s('rates.saved', {'date': day})), findsOneWidget);
      await scrollTo(tester, rate('USD'));
      expect(inside(rate('USD'), s('rates.yours')), findsOneWidget);
      expect(
        inside(rate('USD'), s('rates.line', {'one': price('1', 'USD'), 'price': price('60.50', egp)})),
        findsOneWidget,
      );
      again.complete(FakeApi.jsonResponse(ratesJson(rates: [rateJson('USD', '61.00000000', own: true)])));
      await tester.pumpAndSettle();
      expect(
        inside(rate('USD'), s('rates.line', {'one': price('1', 'USD'), 'price': price('61', egp)})),
        findsOneWidget,
      );
    });
  }

  testWidgets('the preview shows every digit that was typed', (tester) async {
    await openRate(tester, 'USD');
    await write(tester, 'rate-number', '48.12345');
    expect(
      words(tester, 'rate-preview'),
      t('rates.line', params: {'one': price('1', 'USD'), 'price': price('48.12345', 'ج.م')}),
    );
  });

  testWidgets('a comma in a rate is read as in an amount, and the person can say that it is the decimal one', (
    tester,
  ) async {
    final h = await openRate(tester, 'USD');
    await write(tester, 'rate-number', '48,1234');
    expect(find.byKey(const Key('number-read-other')), findsNothing);
    await write(tester, 'rate-number', '48,125');
    await scrollTo(tester, find.text(t('amount.reads_as', params: {'number': price('48,125', 'ج.م')})));
    await tapVisible(tester, find.byKey(const Key('number-read-other')));
    expect(shown(tester, 'rate-number'), '48.125');
    h.api.json(put, {'data': rateJson('USD', '48.12500000', own: true)});
    await tester.tap(save);
    await tester.pumpAndSettle();
    expect(h.api.lastBody(put)['rate'], '48.125');
  });

  testWidgets('what is no number is said, not called empty', (tester) async {
    final h = await openRate(tester, 'USD');
    await write(tester, 'rate-number', '1.250,50');
    await scrollTo(tester, find.text(t('amount.number')));
    await tester.tap(save);
    await tester.pumpAndSettle();
    expect(find.text(t('validation.required')), findsNothing);
    expect(h.api.sent(put), isEmpty);
  });

  testWidgets('it starts the way round people say it, and can be turned', (tester) async {
    final h = await openRate(tester, 'JPY');
    // One pound costs more than one yen, so the question is about the pound.
    expect(find.text(t('rates.question', params: {'one': price('1', 'ج.م'), 'currency': 'JPY'})), findsOneWidget);
    await write(tester, 'rate-number', '0.35');
    await scrollTo(tester, find.text(t('rates.far')));
    await tapVisible(tester, find.byKey(const Key('rate-turn')));
    expect(shown(tester, 'rate-number'), '0.35', reason: 'what is typed stays');
    expect(find.text(t('rates.far')), findsNothing);
    h.api.json(put, {'data': rateJson('JPY', '0.35000000', own: true)});
    await tester.tap(save);
    await tester.pumpAndSettle();
    expect(h.api.lastBody(put), {'on': today, 'base': 'JPY', 'quote': 'EGP', 'rate': '0.35'});
  });

  testWidgets('the base currency first is sent as it was typed', (tester) async {
    final h = await openRate(tester, 'JPY');
    await write(tester, 'rate-number', '2.9');
    h.api.json(put, {'data': rateJson('EGP', '2.90000000', quote: 'JPY', own: true)});
    // The connection is lost right after: what was saved stays on the screen, not what the phone kept before it.
    h.api.on('GET /exchange-rates', (_) => throw http.ClientException('no connection'));
    await tester.tap(save);
    await tester.pumpAndSettle();
    expect(h.api.lastBody(put), {'on': today, 'base': 'EGP', 'quote': 'JPY', 'rate': '2.9'});
    await scrollTo(tester, find.text(t('home.offline')));
    await scrollTo(tester, rate('JPY'));
    expect(
      inside(rate('JPY'), t('rates.line', params: {'one': price('1', 'ج.م'), 'price': price('2.90', 'JPY')})),
      findsOneWidget,
    );
  });

  testWidgets('a rate for a day that was chosen counts for that day', (tester) async {
    final h = await openRates(tester);
    await tester.tap(find.byKey(const Key('rates-day')));
    await tester.pumpAndSettle();
    await tester.tap(find.text('15'));
    await tester.tap(find.text(MaterialLocalizations.of(tester.element(find.byType(DatePickerDialog))).okButtonLabel));
    await tester.pumpAndSettle();
    await tapVisible(tester, rate('USD'));
    await write(tester, 'rate-number', '50');
    h.api.json(put, {'data': rateJson('USD', '50.00000000', on: '2026-12-15', own: true)});
    await tester.tap(save);
    await tester.pumpAndSettle();
    expect(h.api.lastBody(put)['on'], '2026-12-15');
  });

  testWidgets('it is saved while the form is closing: the list behind it stays', (tester) async {
    final h = await openRate(tester, 'USD');
    await write(tester, 'rate-number', '60');
    final late = Completer<http.Response>();
    h.api.on(put, (_) => late.future);
    await scrollTo(tester, save);
    await tester.tap(save);
    await tester.pump();
    await tester.tap(find.byType(BackButton).hitTestable());
    await tester.pump();
    await tester.pump(const Duration(milliseconds: 50));
    late.complete(FakeApi.jsonResponse({'data': rateJson('USD', '60.00000000', own: true)}));
    await tester.pumpAndSettle();
    expect(save, findsNothing);
    expect(rate('USD'), findsOneWidget);
  });

  testWidgets('what is no rate is said before anything is sent', (tester) async {
    final h = await openRate(tester, 'USD');
    await tester.tap(save);
    await tester.pumpAndSettle();
    await scrollTo(tester, find.text(t('validation.required')));
    await write(tester, 'rate-number', '0');
    await tester.tap(save);
    await tester.pumpAndSettle();
    await scrollTo(tester, find.text(t('rates.error_zero')));
    await write(tester, 'rate-number', '1.123456789');
    expect(find.text(t('rates.error_decimals')), findsOneWidget, reason: 'while typing');
    expect(find.byKey(const Key('rate-preview')), findsNothing);
    await tester.tap(save);
    await tester.pumpAndSettle();
    await write(tester, 'rate-number', '100000001');
    expect(find.text(t('rates.error_large')), findsOneWidget);
    expect(h.api.sent(put), isEmpty);
  });

  testWidgets('refusals of the API in words; the form keeps what was typed', (tester) async {
    final h = await openRate(tester, 'USD');
    await write(tester, 'rate-number', '60');
    Future<void> refused(String sentence) async {
      await tester.tap(save);
      await tester.pumpAndSettle();
      await scrollTo(tester, find.text(sentence));
      expect(shown(tester, 'rate-number'), '60');
    }

    Map<String, Object?> field(String name, String message) => {
      'fields': {
        name: [message],
      },
    };
    h.api.fails(put, 422, 'validation_failed', details: field('rate', 'Not this rate.'));
    await refused('Not this rate.');
    h.api.fails(put, 422, 'validation_failed', details: field('quote', 'One must be EGP.'));
    await refused('One must be EGP.');
    h.api.fails(put, 500, 'server_error', message: '');
    await refused(t('error.generic'));
    h.api.on(put, (_) => throw http.ClientException('no connection'));
    await refused(t('error.network'));
  });

  testWidgets('the module switched off while the form is open', (tester) async {
    final h = await openRate(tester, 'USD');
    await write(tester, 'rate-number', '60');
    h.api
      ..fails(put, 403, 'module_disabled')
      ..fails('GET /exchange-rates', 403, 'module_disabled');
    await tester.tap(save);
    await tester.pumpAndSettle();
    expect(find.textContaining(t('rates.off_ask')), findsOneWidget);
  });

  group('removing', () {
    Future<void> remove(WidgetTester tester) async {
      await tapVisible(tester, find.byKey(const Key('rate-remove')));
      await tester.tap(find.descendant(of: find.byType(AlertDialog), matching: find.text(t('rates.remove'))));
      await tester.pumpAndSettle();
    }

    testWidgets('asks first, then the daily rate is back', (tester) async {
      final h = await openRate(tester, 'SEK');
      await tapVisible(tester, find.byKey(const Key('rate-remove')));
      await tester.tap(find.text(t('common.cancel')));
      await tester.pumpAndSettle();
      expect(h.api.sent(delete), isEmpty);

      h.api
        ..noContent(delete)
        ..json('GET /exchange-rates', ratesJson(rates: [rateJson('SEK', '5.10000000')]));
      await remove(tester);
      expect(h.api.sent(delete).single.url.queryParameters, {'on': today, 'base': 'SEK', 'quote': 'EGP'});
      expect(find.text(t('rates.removed')), findsOneWidget);
      await scrollTo(tester, rate('SEK'));
      expect(inside(rate('SEK'), t('rates.yours')), findsNothing);
      expect(
        inside(rate('SEK'), t('rates.line', params: {'one': price('1', 'SEK'), 'price': price('5.10', 'ج.م')})),
        findsOneWidget,
      );
    });

    testWidgets('one that somebody else removed already', (tester) async {
      final h = await openRate(tester, 'SEK');
      h.api
        ..fails(delete, 404, 'not_found')
        ..json('GET /exchange-rates', ratesJson(rates: [rateJson('SEK', '5.10000000')]));
      await remove(tester);
      expect(find.byKey(const Key('rate-remove')), findsNothing, reason: 'the daily rate is on the screen');
      await scrollTo(tester, find.text(t('rates.removed_already')));
    });

    testWidgets('a daily rate has nothing to remove', (tester) async {
      await openRate(tester, 'USD');
      expect(find.byKey(const Key('rate-remove')), findsNothing);
    });
  });

  testWidgets('a currency without any rate gets one through the picker', (tester) async {
    final h = await openRates(tester, prepare: (api) => api.json('GET /exchange-rates', ratesJson(rates: [])));
    await tester.tap(find.byKey(const Key('rates-add')));
    await tester.pumpAndSettle();
    expect(find.byKey(const ValueKey('pick-EGP')), findsNothing, reason: 'the base currency has no rate');
    await tapVisible(tester, find.byKey(const ValueKey('pick-IRR')));
    expect(find.text(t('rates.none')), findsOneWidget);
    await write(tester, 'rate-number', '0.0004');
    h.api.json(put, {'data': rateJson('IRR', '0.00040000', own: true)});
    await tester.tap(save);
    await tester.pumpAndSettle();
    expect(h.api.lastBody(put), {'on': today, 'base': 'IRR', 'quote': 'EGP', 'rate': '0.0004'});
  });
}
