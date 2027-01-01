import 'dart:async';

import 'package:flutter/semantics.dart' show SemanticsNode;
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:malyaty/features/forecast/forecast_feature.dart';
import 'package:malyaty/features/transactions/transactions_feature.dart' show OfflineNotice, transactionChangesProvider;
import 'package:material_ui/material_ui.dart' show Semantics, Switch;

import 'support.dart';

const settingsRoute = 'PUT /forecast/settings';

/// The page Ahead: the lowest day, the chart with its table, and how the number of the home page is worked out.
void main() {
  for (final language in ['ar', 'en']) {
    testWidgets('the lowest day, the chart, what was tried and how it is worked out ($language)', (tester) async {
      final h = PlannedHarness(language: language);
      await h.start(tester, openAhead);
      expect(inside('lowest', '27,000'), findsOneWidget);
      expect(inside('lowest', '2 ${h.s('month.1')}'), findsOneWidget);
      await scrollTo(tester, byKey('day-by-day'));
      await scrollTo(tester, byKey('scenario-phone'));
      expect(inside('scenario-phone', '21,650'), findsOneWidget);
      await scrollTo(tester, byKey('worked-out'));
      for (final (group, amount) in [('bills', '-10,350'), ('gameya', '-2,000'), ('card', '-6,900')]) {
        expect(inside('group-$group', amount), findsOneWidget);
      }
      expect(inside('worked-out-sum', '27,000'), findsOneWidget);
      expect(inside('worked-out-notes', h.s('forecast.worked_out.card.full')), findsOneWidget);
      expect(tester.takeException(), isNull);
    });
  }

  testWidgets('another span asks for it, and the first one is there again at once', (tester) async {
    final h = PlannedHarness();
    await h.start(tester, openAhead);
    await tapKey(tester, 'span-12');
    expect(h.api.sent('GET /forecast').last.url.queryParameters['months'], '12');
    expect(h.api.sent('GET /scenarios').last.url.queryParameters['months'], '12');
    expect(byKey('lowest'), findsOneWidget);
  });

  testWidgets('the same numbers stand in a table, month by month', (tester) async {
    final semantics = tester.ensureSemantics();
    final h = PlannedHarness(language: 'en');
    await h.start(tester, openAhead);
    await tapKey(tester, 'as-table');
    await scrollTo(tester, byKey('month-2027-01'));
    final label = tester.getSemantics(byKey('month-2027-01')).label;
    for (final words in ['January 2027', '22,000', '19,250', '36,650']) {
      expect(label, contains(words));
    }
    // The last one ends before its month does.
    await scrollTo(tester, find.textContaining('Until '));
    await tapKey(tester, 'as-table');
    expect(byKey('forecast-table'), findsNothing);
    semantics.dispose();
  });

  testWidgets('a finger on the chart says the day, and a screen reader goes through the days', (tester) async {
    final semantics = tester.ensureSemantics();
    final h = PlannedHarness(language: 'en');
    await h.start(tester, openAhead);
    await scrollTo(tester, byKey('chart-days'));
    SemanticsNode chart() =>
        tester.getSemantics(find.ancestor(of: byKey('chart-days'), matching: find.byType(Semantics)).first);
    expect(chart().value, contains('46,250'));
    expect(chart().value, startsWith('today'));
    expect(chart().increasedValue, contains('23 December'));
    final box = tester.getRect(byKey('chart-days'));
    await tester.tapAt(box.center);
    await tester.pumpAndSettle();
    expect(byKey('chart-tip'), findsOneWidget);
    // The same day once more puts it away.
    await tester.tapAt(box.center);
    await tester.pumpAndSettle();
    expect(byKey('chart-tip'), findsNothing);
    semantics.dispose();
  });

  group('what was tried', () {
    testWidgets('goes into the chart and the table, one at a time', (tester) async {
      final h = PlannedHarness(language: 'en');
      await h.start(tester, openAhead);
      await tapKey(tester, 'scenario-switch-phone');
      expect(h.api.sent('GET /scenarios/phone/forecast').single.url.queryParameters['months'], '3');
      await scrollTo(tester, byKey('day-by-day'));
      expect(inside('day-by-day', h.s('forecast.chart.as_is')), findsOneWidget);
      await tapKey(tester, 'as-table');
      await scrollTo(tester, byKey('month-2027-02'));
      expect(inside('month-2027-02', '31,300'), findsOneWidget);
      await tapKey(tester, 'scenario-switch-flat');
      bool isOn(String id) => tester.widget<Switch>(byKey('scenario-switch-$id')).value;
      expect((isOn('phone'), isOn('flat')), (false, true));
      await tapKey(tester, 'scenario-switch-flat');
      expect(isOn('flat'), isFalse);
      await scrollTo(tester, byKey('day-by-day'));
      expect(inside('day-by-day', h.s('forecast.chart.as_is')), findsNothing);
    });

    testWidgets('a second line that does not come is said, with the first one still there', (tester) async {
      final h = PlannedHarness();
      await h.start(tester, openAhead);
      h.api.fails('GET /scenarios/phone/forecast', 500, 'server_error');
      await tapKey(tester, 'scenario-switch-phone');
      await scrollTo(tester, byKey('scenario-failed'));
      expect(byKey('chart-days'), findsOneWidget);
      h.knowsScenario('phone');
      await tapVisible(
        tester,
        find.descendant(of: byKey('scenario-failed'), matching: find.text(t('common.try_again'))),
      );
      expect(byKey('scenario-failed'), findsNothing);
    });

    testWidgets('is empty at first, with a way to begin', (tester) async {
      final h = PlannedHarness()..scenarios = [];
      await h.start(tester, openAhead);
      await scrollTo(tester, byKey('no-scenarios'));
      expect(find.text(t('planning.try_first')), findsOneWidget);
    });

    testWidgets('an error says so, and is no "nothing yet"', (tester) async {
      final h = PlannedHarness();
      h.api.fails('GET /scenarios', 500, 'server_error');
      await h.start(tester, openAhead);
      await scrollTo(tester, byKey('what-if'));
      expect(byKey('no-scenarios'), findsNothing);
      expect(find.descendant(of: byKey('what-if'), matching: find.text(t('common.try_again'))), findsOneWidget);
    });

    testWidgets('is not there where the module is off, and nothing asks for it', (tester) async {
      final h = PlannedHarness(permissions: [...aheadRights.where((right) => !right.startsWith('planning'))]);
      await h.start(tester, openAhead);
      await scrollTo(tester, byKey('worked-out'));
      expect(byKey('what-if'), findsNothing);
      expect(h.api.sent('GET /scenarios'), isEmpty);
    });
  });

  testWidgets('with only this module the page works, and says nothing about cards and goals', (tester) async {
    final h = PlannedHarness(permissions: const ['accounts.view', 'forecast.view', 'forecast.manage']);
    await h.start(tester, openAhead);
    expect(inside('lowest', '27,000'), findsOneWidget);
    await scrollTo(tester, byKey('worked-out-notes'));
    expect(inside('worked-out-notes', t('forecast.worked_out.card.full')), findsNothing);
    expect(inside('worked-out-notes', t('forecast.worked_out.goals.no')), findsNothing);
    // There is nothing to choose.
    expect(byKey('change-settings'), findsNothing);
    expect(tester.takeException(), isNull);
  });

  testWidgets('who cannot see the balances reads why', (tester) async {
    final h = PlannedHarness(permissions: [...aheadRights.where((right) => right != 'accounts.view')]);
    await h.start(tester, openAhead);
    expect(find.text(t('forecast.no_access')), findsWidgets);
    expect(byKey('lowest'), findsNothing);
    expect(h.api.sent('GET /forecast'), isEmpty);
  });

  testWidgets('while it loads there is a frame, and an error can be tried again', (tester) async {
    final h = PlannedHarness();
    final answer = Completer<http.Response>();
    h.api.on(
      'GET /forecast',
      (request) =>
          request.url.queryParameters['months'] == '3' ? answer.future : FakeApi.error(500, 'server_error', ''),
    );
    await h.pump(tester, small: true);
    unawaited(openAhead(tester.element(byKey('safe-label'))));
    await tester.pump();
    await tester.pump(const Duration(seconds: 1));
    expect(byKey('lowest'), findsNothing);
    answer.complete(FakeApi.error(500, 'server_error', ''));
    await tester.pumpAndSettle();
    h.api.on('GET /forecast', (request) => FakeApi.jsonResponse({'data': h.forecast(3, true)}));
    await tapVisible(tester, find.text(t('common.try_again')).first);
    expect(inside('lowest', '27,000'), findsOneWidget);
  });

  testWidgets('without a connection the last answer stands: nothing can be changed from it', (tester) async {
    final h = PlannedHarness();
    await h.start(tester, openAhead);
    h.api.offline = true;
    h.container.read(transactionChangesProvider.notifier).reload();
    await tester.pumpAndSettle();
    expect(find.byType(OfflineNotice), findsWidgets);
    expect(inside('lowest', '27,000'), findsOneWidget);
    await scrollTo(tester, byKey('scenario-phone'));
    expect(byKey('scenario-change-phone'), findsNothing);
    h.api.offline = false;
    await tapVisible(tester, find.text(t('common.try_again')).first);
    expect(byKey('lowest'), findsOneWidget);
  });

  testWidgets('a shortfall ahead is said in words', (tester) async {
    final h = PlannedHarness()..inAccounts = 1000000;
    await h.start(tester, openAhead);
    expect(inside('lowest', t('forecast.lowest.short')), findsOneWidget);
    expect(inside('lowest', '9,250'), findsOneWidget);
    expect(inside('lowest', '-'), findsNothing);
  });

  testWidgets('another workspace closes the page', (tester) async {
    final h = PlannedHarness();
    await h.start(tester, openAhead);
    h.switchWorkspace('01WSSHOP');
    await tester.pumpAndSettle();
    expect(byKey('lowest'), findsNothing);
  });

  group('what counts', () {
    Future<PlannedHarness> open(WidgetTester tester, {String language = 'ar'}) async {
      final h = PlannedHarness(language: language);
      await h.start(tester, openAhead);
      await tapKey(tester, 'change-settings');
      return h;
    }

    for (final language in ['ar', 'en']) {
      testWidgets('is changed for everybody, and every number is asked for again ($language)', (tester) async {
        final h = await open(tester, language: language);
        expect(find.text(h.s('forecast.settings.text')), findsOneWidget);
        await tapKey(tester, 'card-minimum');
        await tapKey(tester, 'settings-goals');
        final asked = h.api.sent('GET /safe-to-spend').length;
        await tapKey(tester, 'settings-save');
        expect(h.api.lastBody(settingsRoute), {'card_payment': 'minimum', 'with_goals': true});
        expect(byKey('settings-save'), findsNothing);
        expect(h.api.sent('GET /safe-to-spend').length, greaterThan(asked));
        await waitForMessage(tester);
        await scrollTo(tester, byKey('worked-out-notes'));
        expect(inside('worked-out-notes', h.s('forecast.worked_out.card.minimum')), findsOneWidget);
        expect(inside('worked-out-notes', h.s('forecast.worked_out.goals.yes')), findsOneWidget);
        expect(tester.takeException(), isNull);
      });
    }

    testWidgets('what was not saved stays on the page, and leaving asks', (tester) async {
      final h = await open(tester);
      await tapKey(tester, 'settings-goals');
      for (final refuse in [
        () => h.api.fails(settingsRoute, 403, 'forbidden', message: 'لا يمكنك.'),
        () => h.api.fails(settingsRoute, 502, 'server_error'),
        () => h.api.offline = true,
      ]) {
        refuse();
        await tapKey(tester, 'settings-save');
        expect(byKey('settings-save'), findsOneWidget);
        expect(tester.widget<Switch>(find.byType(Switch).hitTestable().last).value, isTrue);
      }
      await goBack(tester);
      expect(find.text(t('leave.unsaved')), findsOneWidget);
    });
  });
}
