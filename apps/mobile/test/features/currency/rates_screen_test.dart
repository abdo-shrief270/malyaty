import 'dart:async';

import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:malyaty/app/settings/features_screen.dart';
import 'package:malyaty/core/session/session_providers.dart';
import 'package:malyaty/features/currency/presentation/currency_providers.dart';
import 'package:material_ui/material_ui.dart';

import '../../support/fakes.dart';
import '../../support/fixtures.dart';
import '../../support/harness.dart';
import 'support.dart';

void main() {
  for (final language in ['ar', 'en']) {
    String s(String key, [Map<String, Object?> params = const {}]) => t(key, language: language, params: params);
    final ar = language == 'ar';
    final egp = ar ? 'ج.م' : 'EGP';

    testWidgets('each currency as a sentence with where it comes from, and the search ($language)', (tester) async {
      await openRates(tester, language: language);
      final day = ar ? '22 ديسمبر 2026' : 'Dec 22, 2026';
      final before = ar ? '19 ديسمبر 2026' : 'Dec 19, 2026';
      expect(find.text(s('rates.today', {'date': day})), findsOneWidget);

      await scrollTo(tester, rate('USD'));
      expect(inside(rate('USD'), ar ? 'دولار أمريكي' : 'US Dollar'), findsOneWidget);
      expect(
        inside(rate('USD'), s('rates.line', {'one': price('1', 'USD'), 'price': price('54.23', egp)})),
        findsOneWidget,
      );
      expect(inside(rate('USD'), s('rates.from_feed', {'date': day})), findsOneWidget);
      await scrollTo(tester, rate('KWD'));
      expect(inside(rate('KWD'), s('rates.older', {'date': before})), findsOneWidget, reason: 'an older day is marked');
      await scrollTo(tester, rate('SEK'));
      expect(inside(rate('SEK'), s('rates.yours')), findsOneWidget);

      // The currency worth more comes first, and a tiny rate is never zero.
      await write(tester, 'rates-search', 'yen');
      expect(
        inside(rate('JPY'), s('rates.line', {'one': price('1', egp), 'price': price('2.8885', 'JPY')})),
        findsOneWidget,
      );
      expect(rate('USD'), findsNothing);
      await write(tester, 'rates-search', 'ريال ايراني');
      expect(
        inside(rate('IRR'), s('rates.line_about', {'one': price('1', egp), 'price': price('25,840', 'IRR')})),
        findsOneWidget,
      );
      await write(tester, 'rates-search', 'zzz');
      expect(find.text(s('common.no_match')), findsOneWidget);
    });
  }

  testWidgets('the currencies people here use come first', (tester) async {
    await openRates(tester, small: false);
    double top(String code) => tester.getTopLeft(rate(code)).dy;
    expect(top('USD'), lessThan(top('AED')));
    expect(top('AED'), lessThan(top('KWD')));
    await scrollTo(tester, find.text(t('rates.others')));
    expect(tester.getTopLeft(find.text(t('rates.others'))).dy, lessThan(top('IRR')));
  });

  testWidgets('the row on More needs the permission to see rates', (tester) async {
    final h = currencyHarness(permissions: const []);
    await h.pump(tester);
    await tester.tap(moreTab);
    await tester.pumpAndSettle();
    expect(find.byKey(const Key('more-exchange-rates')), findsNothing);
  });

  testWidgets('a viewer reads both ways round and changes nothing', (tester) async {
    await openRates(tester, permissions: const ['multi_currency.view']);
    expect(find.byKey(const Key('rates-add')), findsNothing);
    await scrollTo(tester, find.text(t('rates.read_only')));
    await tapVisible(tester, rate('USD'));
    expect(find.byKey(const Key('rate-now')), findsOneWidget);
    expect(
      find.text(t('rates.line', params: {'one': price('1', 'ج.م'), 'price': price('0.01844', 'USD')})),
      findsOneWidget,
    );
    expect(find.text(t('rates.published_by', params: {'provider': 'Frankfurter'})), findsOneWidget);
    for (final key in ['rate-number', 'rate-save', 'rate-remove', 'rate-turn']) {
      expect(find.byKey(Key(key)), findsNothing);
    }
    await goBack(tester);
    await tapVisible(tester, rate('SEK'));
    expect(find.byKey(const Key('rate-remove')), findsNothing);
  });

  testWidgets('another day is picked from the calendar, up to today, and back to today', (tester) async {
    final h = await openRates(tester);
    expect(h.api.sent('GET /exchange-rates').first.url.query, isEmpty, reason: 'the API knows which day today is');
    await tester.tap(find.byKey(const Key('rates-day')));
    await tester.pumpAndSettle();
    final calendar = tester.widget<DatePickerDialog>(find.byType(DatePickerDialog));
    expect(calendar.lastDate, DateTime(2026, 12, 22));
    expect(calendar.firstDate, DateTime(2000));
    expect(find.text('ديسمبر 2026'), findsOneWidget, reason: 'Western digits');
    expect(
      find.descendant(of: find.byType(DatePickerDialog), matching: find.textContaining(RegExp('[٠-٩]'))),
      findsNothing,
    );
    await tester.tap(find.text('15'));
    await tester.tap(find.text(MaterialLocalizations.of(tester.element(find.byType(DatePickerDialog))).okButtonLabel));
    await tester.pumpAndSettle();
    expect(h.api.sent('GET /exchange-rates').last.url.queryParameters, {'on': '2026-12-15'});
    expect(find.text('15 ديسمبر 2026'), findsOneWidget);
    await tapVisible(tester, find.byKey(const Key('rates-today')));
    expect(find.text(t('rates.today', params: {'date': '22 ديسمبر 2026'})), findsOneWidget);
  });

  group('403', () {
    testWidgets('module_disabled says who can switch it on, to a member', (tester) async {
      await openRates(
        tester,
        prepare: (api) => api.fails('GET /exchange-rates', 403, 'module_disabled', message: 'Off.'),
      );
      expect(find.textContaining(t('rates.off_ask')), findsOneWidget);
      expect(find.textContaining('أكثر من عملة'), findsOneWidget);
      for (final key in ['rates-add', 'rates-day', 'rates-search']) {
        expect(find.byKey(Key(key)), findsNothing);
      }
      expect(find.text(t('common.try_again')), findsNothing);
      expect(find.text(t('home.empty_action')), findsNothing);
    });

    testWidgets('module_disabled leads whoever manages the features there, and the rates are there after', (
      tester,
    ) async {
      final h = await openRates(
        tester,
        permissions: const [...manager, 'entitlements.view', 'entitlements.manage'],
        prepare: (api) => api
          ..fails('GET /exchange-rates', 403, 'module_disabled')
          ..json('GET /modules', modulesJson()),
      );
      expect(find.textContaining(t('rates.off_manage')), findsOneWidget);
      await tapVisible(tester, find.text(t('home.empty_action')));
      expect(find.byType(FeaturesScreen), findsOneWidget);
      h.api.json('GET /exchange-rates', ratesJson());
      await goBack(tester);
      await scrollTo(tester, rate('USD'));
    });

    testWidgets('forbidden is a sentence and nothing to press', (tester) async {
      await openRates(tester, prepare: (api) => api.fails('GET /exchange-rates', 403, 'forbidden', message: ''));
      expect(find.text(t('error.forbidden')), findsOneWidget);
      expect(find.byKey(const Key('rates-add')), findsNothing);
      expect(find.text(t('common.try_again')), findsNothing);
    });
  });

  testWidgets('loading, an error with a way to try again, and empty', (tester) async {
    final answer = Completer<http.Response>();
    final h = currencyHarness()..api.on('GET /exchange-rates', (_) => answer.future);
    await h.pump(tester, small: true);
    await openRatesRow(tester);
    expect(find.bySemanticsLabel(t('common.loading')), findsWidgets);
    answer.complete(FakeApi.error(500, 'server_error', ''));
    await tester.pumpAndSettle();
    expect(find.text(t('error.generic')), findsOneWidget);
    h.api.json('GET /exchange-rates', ratesJson(rates: []));
    await tapVisible(tester, find.text(t('common.try_again')));
    expect(find.text(t('rates.empty')), findsOneWidget);
    expect(find.byKey(const Key('rates-add')), findsOneWidget, reason: 'an own rate can still be set');
  });

  testWidgets('without a connection the last answer is shown under its own day; another day is an error', (
    tester,
  ) async {
    final h = await openRates(tester, small: false);
    await goBack(tester);
    h.api.offline = true;
    h.now = DateTime.utc(2026, 12, 23, 12);
    await tapVisible(tester, find.byKey(const Key('more-exchange-rates')));
    expect(find.text(t('home.offline')), findsOneWidget);
    expect(find.text('22 ديسمبر 2026'), findsOneWidget, reason: 'the old answer is not called today');
    await tester.tap(find.byKey(const Key('rates-day')));
    await tester.pumpAndSettle();
    await tester.tap(find.text('10'));
    await tester.tap(find.text(MaterialLocalizations.of(tester.element(find.byType(DatePickerDialog))).okButtonLabel));
    await tester.pumpAndSettle();
    expect(find.text(t('error.network')), findsOneWidget);
    expect(rate('USD'), findsNothing);
  });

  testWidgets('what the API refused does not come back while it is out of reach, nor from the phone', (tester) async {
    final h = await openRates(tester, small: false);
    expect(rate('USD'), findsOneWidget);
    expect(h.prefs.values['cache.exchange_rates.01WSHOME'], contains('USD'));

    h.api.fails('GET /exchange-rates', 403, 'forbidden', message: '');
    h.container.invalidate(ratesLoaderProvider(null));
    await tester.pumpAndSettle();
    expect(find.text(t('error.forbidden')), findsOneWidget);
    expect(h.prefs.values['cache.exchange_rates.01WSHOME'], isNot(contains('USD')));

    final late = Completer<http.Response>();
    h.api.on('GET /exchange-rates', (_) => late.future);
    h.container.invalidate(ratesLoaderProvider(null));
    await tester.pump();
    expect(rate('USD'), findsNothing, reason: 'also while it loads again');
    late.completeError(http.ClientException('lost'));
    await tester.pumpAndSettle();
    expect(rate('USD'), findsNothing);
    expect(find.text(t('error.forbidden')), findsOneWidget);
  });

  testWidgets('after midnight in the background today is the new day', (tester) async {
    final h = await openRates(tester);
    expect(find.text(t('rates.today', params: {'date': '22 ديسمبر 2026'})), findsOneWidget);
    await background(tester);
    h.now = DateTime.utc(2026, 12, 22, 22, 0, 30);
    h.api.json('GET /exchange-rates', ratesJson(on: '2026-12-23'));
    await foreground(tester);
    expect(find.text(t('rates.today', params: {'date': '23 ديسمبر 2026'})), findsOneWidget);
  });

  testWidgets('another workspace never sees the rates of the last one', (tester) async {
    final h = currencyHarness();
    final second = Completer<http.Response>();
    h.api
      ..json('GET /me/workspaces', {
        'data': [workspaceJson(), workspaceJson(id: '01WSSHOP', name: 'Shop')],
      })
      ..on(
        'GET /exchange-rates',
        (r) => r.headers['X-Workspace-Id'] == '01WSSHOP' ? second.future : FakeApi.jsonResponse(ratesJson()),
      );
    await h.pump(tester);
    final seen = h.container.listen(ratesProvider(null), (_, _) {});
    await tester.pumpAndSettle();
    expect(seen.read().value!.baseCurrency, 'EGP');
    h.container.read(selectedWorkspaceIdProvider.notifier).set('01WSSHOP');
    await tester.pumpAndSettle();
    expect(seen.read(), isA<AsyncLoading<Object?>>());
    second.complete(FakeApi.jsonResponse(ratesJson(rates: [], base: 'SAR')));
    await tester.pumpAndSettle();
    expect(seen.read().value!.baseCurrency, 'SAR');
    expect(h.prefs.values.keys, containsAll(['cache.exchange_rates.01WSHOME', 'cache.exchange_rates.01WSSHOP']));
  });
}
