import 'package:flutter_test/flutter_test.dart';
import 'package:malyaty/core/widgets/widgets.dart';
import 'package:malyaty/features/reports/presentation/columns.dart';
import 'package:material_ui/material_ui.dart';

import 'support.dart';

/// The filters the list of transactions in front was asked for last.
Map<String, String> behind(ReportsHarness h) => h.api.sent('GET /transactions').last.url.queryParameters;

/// Without the marks that lay it out.
String more(WidgetTester tester) => sentence(tester, 'report-more');

void main() {
  group('by category', () {
    for (final (now, before, says) in [
      (1243000, 1323000, 'That is EGP 800 less than you spent from Nov 1 to Nov 22, 2026.'),
      (1323000, 1243000, 'That is EGP 800 more than you spent from Nov 1 to Nov 22, 2026.'),
      (1243000, 1243000, 'That is as much as you spent from Nov 1 to Nov 22, 2026.'),
      (1243000, 0, 'You spent nothing from Nov 1 to Nov 22, 2026.'),
    ]) {
      testWidgets('it starts with the number and how it compares: $before before', (tester) async {
        final h = ReportsHarness(language: 'en');
        h.api.json('GET /reports/by-category', byCategoryJson(total: now, before: before));
        await h.openReports(tester);
        expect(sentence(tester), 'You spent EGP ${now == 1243000 ? '12,430' : '13,230'} this month.');
        expect(more(tester), says);
        expect(find.textContaining(RegExp('NaN|Infinity')), findsNothing);
      });
    }

    testWidgets('the same in Arabic', (tester) async {
      final h = ReportsHarness();
      await h.openReports(tester);
      expect(sentence(tester), 'صرفت 12,430 ج.م هذا الشهر.');
      expect(more(tester), contains('أقل بمقدار 800 ج.م'));
      expect(tester.takeException(), isNull);
    });

    testWidgets('two currencies are not compared', (tester) async {
      final h = ReportsHarness(language: 'en');
      h.api.json('GET /reports/by-category', byCategoryJson(beforeCurrency: 'USD'));
      await h.openReports(tester);
      expect(byKey('report-more'), findsNothing);
    });

    testWidgets('with the amounts hidden nothing tells how much or which way', (tester) async {
      final h = ReportsHarness(language: 'en')..hideBalances();
      await h.openReports(tester);
      expect(sentence(tester), isNot(contains('12,430')));
      expect(byKey('report-more'), findsNothing);
      // Nor which category is the bigger one, and by how much.
      await tapKey(tester, 'report-open-food');
      await scrollTo(tester, byKey('report-category-shop'));
      expect(find.byType(ShareBar), findsNothing);
      expect(find.textContaining('%'), findsNothing);
      await tapKey(tester, 'report-view-trend');
      expect(byKey('report-more'), findsNothing);
      await scrollTo(tester, byKey('trend-totals'));
      expect(find.byType(ColumnsPicture, skipOffstage: false), findsNothing);
      expect(find.byType(ColourKey, skipOffstage: false), findsNothing);
      await tapKey(tester, 'report-view-cashFlow');
      await scrollTo(tester, byKey('flow-totals'));
      expect(find.byType(ColumnsPicture, skipOffstage: false), findsNothing);
      expect(find.text(t('reports.picture.balance_title', language: 'en'), skipOffstage: false), findsNothing);
      expect(find.textContaining(RegExp('below zero'), findRichText: true), findsNothing);
      expect(find.textContaining(RegExp(r'\d,\d\d\d'), findRichText: true), findsNothing);
    });

    testWidgets('every category has its share and amount, and its children on demand', (tester) async {
      final h = ReportsHarness(language: 'en');
      await h.openReports(tester);
      await scrollTo(tester, byKey('report-category-food'));
      expect(inside('report-category-food', '64.4%'), findsOneWidget);
      expect(inside('report-category-food', '8,000'), findsOneWidget);
      expect(byKey('report-category-out'), findsNothing);
      await tapKey(tester, 'report-open-food');
      await scrollTo(tester, byKey('report-category-shop'));
      expect(inside('report-category-shop', t('categories.in_archive', language: 'en')), findsOneWidget);
      await scrollTo(tester, byKey('report-own-food'));
      expect(inside('report-own-food', '1,000'), findsOneWidget);
      await scrollTo(tester, byKey('report-category-none'));
      expect(inside('report-category-none', 'less than 0.1%'), findsOneWidget);
      expect(inside('report-category-none', '0.50'), findsOneWidget);
    });

    testWidgets('a number leads to its transactions, with the days and filters of the report', (tester) async {
      final h = ReportsHarness();
      await h.openReports(tester);
      await tapKey(tester, 'report-category-home');
      expect(byKey('transactions-search'), findsOneWidget);
      expect(behind(h), containsPair('filter[category_id]', 'home'));
      expect(behind(h), containsPair('filter[type]', 'expense'));
      expect(behind(h), containsPair('filter[status]', 'posted'));
      expect(behind(h).values, containsAll(['2026-12-01', '2026-12-31']));
      await goBack(tester);
      await tapKey(tester, 'report-open-food');
      await tapKey(tester, 'report-category-out');
      expect(behind(h), containsPair('filter[category_id]', 'out'));
      await goBack(tester);
      await tapKey(tester, 'report-category-none');
      expect(behind(h), containsPair('filter[uncategorised]', 'true'));
      expect(behind(h), isNot(contains('filter[category_id]')));
    });

    testWidgets('with a filter on a category the row of its parent leads to that category', (tester) async {
      final h = ReportsHarness();
      await h.openReports(tester);
      await tapKey(tester, 'report-filter');
      await tapKey(tester, 'report-filter-category_expense');
      await tapText(tester, 'البيت');
      await tapKey(tester, 'report-filter-apply');
      await tapKey(tester, 'report-category-food');
      expect(behind(h), containsPair('filter[category_id]', 'home'));
      await goBack(tester);
      await tapKey(tester, 'report-open-food');
      await tapKey(tester, 'report-category-out');
      expect(behind(h), containsPair('filter[category_id]', 'out'));
    });

    testWidgets('what was received is another question, and a category does not come along', (tester) async {
      final h = ReportsHarness(language: 'en');
      await h.openReports(tester);
      await tapKey(tester, 'report-filter');
      expect(byKey('report-filter-category_income'), findsNothing);
      await tapKey(tester, 'report-filter-category_expense');
      await tapText(tester, 'البيت');
      await tapKey(tester, 'report-filter-apply');
      expect(h.asked('by-category'), containsPair('filter[category_id]', 'home'));
      expect(inside('report-filter-words', 'البيت'), findsOneWidget);
      await tapKey(tester, 'report-kind-income');
      expect(h.asked('by-category'), containsPair('type', 'income'));
      expect(h.asked('by-category'), isNot(contains('filter[category_id]')));
      expect(sentence(tester), startsWith('You received'));
    });

    testWidgets('nothing in it says so', (tester) async {
      final h = ReportsHarness(language: 'en');
      h.api.json('GET /reports/by-category', byCategoryJson(total: 0, before: 0, categories: []));
      await h.openReports(tester);
      expect(sentence(tester), 'You spent nothing this month.');
      await scrollTo(tester, find.text(t('reports.empty', language: 'en')));
    });
  });

  group('month by month', () {
    testWidgets('it asks for twelve months and says the difference in words', (tester) async {
      final h = ReportsHarness(language: 'en');
      h.api.json('GET /reports/trend', trendJson([(100000, 150000), (900000, 500000)]));
      await h.openReports(tester, view: 'trend');
      expect(h.asked('trend'), {'from': '2026-01-01', 'to': '2026-12-31', 'interval': 'month'});
      expect(sentence(tester), 'You received EGP 10,000 and spent EGP 6,500 in the last 12 months.');
      expect(more(tester), 'EGP 3,500 more came in than went out.');
      await scrollTo(tester, byKey('bucket-2026-11-01'));
      expect(inside('bucket-2026-11-01', '-500'), findsOneWidget);
      expect(inside('bucket-2026-12-01', t('reports.bucket.running', language: 'en')), findsOneWidget);
    });

    testWidgets('the picture runs from left to right in Arabic, and a screen reader hears what it is', (tester) async {
      final h = ReportsHarness();
      await h.openReports(tester, view: 'trend');
      await scrollTo(tester, byKey('trend-picture'));
      final picture = tester.widget<ColumnsPicture>(byKey('trend-picture'));
      expect(picture.marks.first.label, t('date.month.1'));
      expect(picture.marks.last.label, t('date.month.12'));
      final paint = find.descendant(of: byKey('trend-picture'), matching: find.byType(CustomPaint));
      expect(Directionality.of(tester.element(paint.last)), TextDirection.ltr);
      final semantics = tester.ensureSemantics();
      expect(find.bySemanticsLabel(t('reports.picture.trend_month')), findsOneWidget);
      semantics.dispose();
    });

    testWidgets('a number of a month leads to that month', (tester) async {
      final h = ReportsHarness();
      await h.openReports(tester, view: 'trend');
      await scrollTo(tester, byKey('bucket-2026-11-01'));
      await tapVisible(tester, find.descendant(of: byKey('bucket-2026-11-01'), matching: byKey('line-out')));
      expect(behind(h).values, containsAll(['2026-11-01', '2026-11-30', 'expense', 'posted']));
    });

    testWidgets('a category shows only its own side', (tester) async {
      final h = ReportsHarness(language: 'en');
      h.api.json('GET /reports/trend', trendJson([(0, 150000), (0, 500000)]));
      await h.openReports(tester, view: 'trend');
      await tapKey(tester, 'report-filter');
      await tapKey(tester, 'report-filter-category_expense');
      await tapText(tester, 'البيت');
      await tapKey(tester, 'report-filter-apply');
      expect(sentence(tester), 'You spent EGP 6,500 in the last 12 months.');
      await scrollTo(tester, byKey('trend-totals'));
      expect(byKey('line-in'), findsNothing);
      expect(byKey('line-net'), findsNothing);
      expect(byKey('line-out'), findsWidgets);
      expect(find.text(t('reports.picture.in', language: 'en')), findsNothing);
    });

    testWidgets('weeks, one that is not whole, and months that have not begun are not in the list', (tester) async {
      final h = ReportsHarness(language: 'en');
      h.api.json(
        'GET /reports/trend',
        trendJson(
          [(0, 100000), (0, 200000), (0, 0)],
          interval: 'week',
          partial: 0,
          buckets: const [
            (from: '2026-12-10', to: '2026-12-11'),
            (from: '2026-12-19', to: '2026-12-25'),
            (from: '2026-12-26', to: '2026-12-31'),
          ],
        ),
      );
      await h.openReports(tester, view: 'trend');
      await tapKey(tester, 'report-interval-week');
      expect(h.asked('trend'), containsPair('interval', 'week'));
      await scrollTo(tester, byKey('report-view-trend'));
      expect(inside('report-view-trend', 'Week by week'), findsOneWidget);
      await scrollTo(tester, byKey('bucket-2026-12-10'));
      expect(inside('bucket-2026-12-10', 'Dec 10 – Dec 11, 2026'), findsOneWidget);
      expect(inside('bucket-2026-12-10', 'Not a whole week'), findsOneWidget);
      expect(byKey('bucket-2026-12-26'), findsNothing);
    });

    testWidgets('all zeros draw nothing and say so', (tester) async {
      final h = ReportsHarness(language: 'en');
      h.api.json('GET /reports/trend', trendJson([for (var i = 0; i < 12; i++) (0, 0)]));
      await h.openReports(tester, view: 'trend');
      expect(sentence(tester), 'You received and spent nothing in the last 12 months.');
      expect(byKey('trend-picture'), findsNothing);
      expect(tester.takeException(), isNull);
    });

    for (final language in ['ar', 'en']) {
      testWidgets('one month, and sixty with amounts of fifteen digits ($language)', (tester) async {
        final h = ReportsHarness(language: language);
        h.api.json('GET /reports/trend', trendJson([(900000, 0)]));
        await h.openReports(tester, view: 'trend');
        await scrollTo(tester, byKey('bucket-2026-12-01'));
        // The only month is all of it.
        expect(byKey('trend-totals'), findsNothing);
        expect(tester.takeException(), isNull);

        h.api.json(
          'GET /reports/trend',
          trendJson([for (var i = 0; i < 60; i++) (150119987579016, 140119987579016 + i)]),
        );
        await tapKey(tester, 'report-interval-week');
        await tapKey(tester, 'report-interval-month');
        await scrollTo(tester, byKey('trend-picture'));
        expect(tester.widget<ColumnsPicture>(byKey('trend-picture')).marks, hasLength(60));
        await scrollTo(tester, byKey('buckets-more'));
        expect(byKey('bucket-2025-12-01'), findsNothing);
        await tapKey(tester, 'buckets-more');
        await scrollTo(tester, byKey('bucket-2025-12-01'));
        expect(tester.takeException(), isNull);
      });
    }

    testWidgets('hundreds of weeks can be pushed aside', (tester) async {
      final h = ReportsHarness();
      String day(int i) => DateTime.utc(2022, 1, 1 + i).toIso8601String().substring(0, 10);
      h.api.json(
        'GET /reports/trend',
        trendJson(
          [for (var i = 0; i < 250; i++) (i, 100)],
          interval: 'week',
          buckets: [for (var i = 0; i < 250; i++) (from: day(i * 7), to: day(i * 7 + 6))],
        ),
      );
      await h.openReports(tester, view: 'trend');
      await tapKey(tester, 'report-interval-week');
      await scrollTo(tester, byKey('trend-picture'));
      await tester.drag(byKey('trend-picture'), const Offset(300, 0));
      await tester.pumpAndSettle();
      expect(tester.takeException(), isNull);
    });
  });

  group('money in and out', () {
    testWidgets('what did not happen has no line, and every number is there', (tester) async {
      final h = ReportsHarness(language: 'en');
      await h.openReports(tester, view: 'cashFlow');
      expect(h.asked('cash-flow'), {'interval': 'month'});
      expect(sentence(tester), 'You have EGP 12,500.');
      expect(more(tester), 'EGP 9,000 came in and EGP 6,500 went out this month.');
      await scrollTo(tester, byKey('flow-totals'));
      for (final (line, amount) in [
        ('start', '10,000'),
        ('income', '9,000'),
        ('expense', '-6,500'),
        ('end', '12,500'),
      ]) {
        await scrollTo(tester, byKey('flow-$line'));
        expect(inside('flow-$line', amount), findsOneWidget, reason: line);
      }
      for (final line in [
        'opening',
        'loans_in',
        'loans_out',
        'moved_in',
        'moved_out',
        'rate',
        'rate_missing',
        'moves',
        'missing',
      ]) {
        expect(byKey('flow-$line'), findsNothing, reason: line);
      }
    });

    testWidgets('moves, opening balances and the work of the rates', (tester) async {
      final h = ReportsHarness(language: 'en');
      h.api.json(
        'GET /reports/cash-flow',
        cashFlowJson(totals: flow(opening: 150000, movedIn: 10000, movedOut: 30000, rate: -4500)),
      );
      await h.openReports(tester, view: 'cashFlow');
      for (final (line, amount) in [
        ('opening', '+1,500'),
        ('moved_in', '+100'),
        ('moved_out', '-300'),
        ('rate', '-45'),
      ]) {
        await scrollTo(tester, byKey('flow-$line'));
        expect(inside('flow-$line', amount), findsOneWidget, reason: line);
      }
      await scrollTo(tester, byKey('flow-moves'));
      // The transactions cannot answer a move or a balance: no way there.
      final requests = h.api.sent('GET /transactions').length;
      await tapKey(tester, 'flow-moved_in');
      await tapKey(tester, 'flow-end');
      expect(h.api.sent('GET /transactions'), hasLength(requests));
      await tapKey(tester, 'flow-expense');
      expect(behind(h), containsPair('filter[type]', 'expense'));
    });

    for (final (language, hint) in [
      ('ar', 'أقرضته أو رددته أو دفعته عن غيرك. لا يُحسب مصروفًا.'),
      ('en', 'You lent it, paid it back or paid it for others. Not counted as spending.'),
    ]) {
      testWidgets('what was lent and borrowed stands apart from in and out ($language)', (tester) async {
        final h = ReportsHarness(language: language);
        h.api.json('GET /reports/cash-flow', cashFlowJson(totals: flow(loansIn: 70000, loansOut: 200000)));
        await h.openReports(tester, view: 'cashFlow', small: true);
        for (final (line, amount) in [('expense', '-6,500'), ('loans_in', '+700'), ('loans_out', '-2,000')]) {
          await scrollTo(tester, byKey('flow-$line'));
          expect(inside('flow-$line', amount), findsOneWidget, reason: line);
        }
        expect(inside('flow-loans_out', hint), findsOneWidget);
        // No list of transactions says what was lent: no way there.
        final requests = h.api.sent('GET /transactions').length;
        await tapKey(tester, 'flow-loans_out');
        expect(h.api.sent('GET /transactions'), hasLength(requests));
        expect(tester.takeException(), isNull);
      });
    }

    for (final (language, words) in [
      ('ar', 'العملات الأخرى محسوبة بعملة جنيه مصري، بسعر كل يوم.'),
      ('en', 'Other currencies are counted in Egyptian Pound, at the rate of each day.'),
    ]) {
      testWidgets('it says when other currencies are converted ($language)', (tester) async {
        final h = ReportsHarness(language: language);
        await h.openReports(tester, view: 'cashFlow');
        expect(byKey('flow-converted'), findsNothing);
        h.api.json('GET /reports/cash-flow', cashFlowJson(converted: true));
        await tapKey(tester, 'report-interval-week');
        await scrollTo(tester, byKey('flow-converted'));
        expect(find.text(words), findsOneWidget);
      });
    }

    testWidgets('a missing rate is said in words, and the difference is not called its work', (tester) async {
      final h = ReportsHarness(language: 'en');
      h.api.json('GET /reports/cash-flow', cashFlowJson(totals: flow(rate: -4500), missing: ['USD']));
      await h.openReports(tester, view: 'cashFlow');
      await scrollTo(tester, byKey('flow-missing'));
      expect(tester.widget<StatusText>(byKey('flow-missing')).text, contains('US Dollar'));
      await scrollTo(tester, byKey('flow-rate_missing'));
      expect(byKey('flow-rate'), findsNothing);
    });

    testWidgets('below zero, and a period that is over', (tester) async {
      final h = ReportsHarness(language: 'en');
      h.api.json(
        'GET /reports/cash-flow',
        cashFlowJson(from: '2026-11-01', to: '2026-11-30', totals: flow(start: 0, income: 0, expense: 612000)),
      );
      await h.openReports(tester, view: 'cashFlow');
      await tapKey(tester, 'report-period');
      await tapKey(tester, 'period-lastMonth');
      expect(h.asked('cash-flow'), {'from': '2026-11-01', 'to': '2026-11-30', 'interval': 'month'});
      expect(sentence(tester), 'You were EGP 6,120 below zero at the end.');
      await scrollTo(tester, byKey('flow-end_over'));
      expect(inside('flow-end_over', '-6,120'), findsOneWidget);
      expect(byKey('flow-start'), findsNothing);
    });

    testWidgets('takes the account alone, and says that the others do not count', (tester) async {
      final h = ReportsHarness(language: 'en');
      h.api.json('GET /reports/cash-flow', cashFlowJson(totals: flow(movedIn: 10000)));
      await h.openReports(tester);
      await tapKey(tester, 'report-filter');
      await tapKey(tester, 'report-filter-account');
      await tapText(tester, 'نقدية البيت');
      await tapKey(tester, 'report-filter-contact');
      await tapText(tester, 'منى السيد');
      await tapKey(tester, 'report-filter-tag');
      await tapText(tester, 'المدرسة');
      await tapKey(tester, 'tag-picker-done');
      await tapKey(tester, 'report-filter-apply');
      expect(h.asked('by-category'), containsPair('filter[account_id]', 'cash'));
      expect(h.asked('by-category'), containsPair('filter[contact_id]', 'mona'));
      expect(h.asked('by-category'), containsPair('filter[tag_id]', 't1'));
      expect(byKey('report-only-account'), findsNothing);

      await tapKey(tester, 'report-view-cashFlow');
      expect(h.asked('cash-flow'), {'interval': 'month', 'filter[account_id]': 'cash'});
      await scrollTo(tester, byKey('report-only-account'));
      await scrollTo(tester, byKey('flow-moved_in'));
      // With one account the others are no secret.
      expect(byKey('flow-moves'), findsNothing);
      await tapKey(tester, 'report-filter');
      expect(byKey('report-filter-contact'), findsNothing);
      expect(byKey('report-filter-tag'), findsNothing);
      await tapKey(tester, 'report-filter-apply');

      // They are still there where they count, and go with one tap.
      await tapKey(tester, 'report-view-category');
      expect(h.asked('by-category'), containsPair('filter[contact_id]', 'mona'));
      await tapKey(tester, 'report-filter-clear');
      expect(h.asked('by-category').keys.where((key) => key.startsWith('filter')), isEmpty);
    });
  });

  group('the period', () {
    testWidgets('a usual one stays when the view changes', (tester) async {
      final h = ReportsHarness(language: 'en');
      await h.openReports(tester);
      expect(h.asked('by-category'), {'type': 'expense'});
      await tapKey(tester, 'report-period');
      await tapKey(tester, 'period-thisYear');
      expect(h.asked('by-category'), containsPair('from', '2026-01-01'));
      expect(sentence(tester), endsWith('this year.'));
      await tapKey(tester, 'report-view-trend');
      expect(h.asked('trend'), containsPair('from', '2026-01-01'));
    });

    testWidgets('own days start with the ones on the screen', (tester) async {
      final h = ReportsHarness(language: 'en');
      await h.openReports(tester);
      await tapKey(tester, 'report-period');
      expect(inside('period-from', 'Dec 1, 2026'), findsOneWidget);
      await tapKey(tester, 'period-to');
      await tapText(tester, '9');
      if (find.text('OK').evaluate().isNotEmpty) await tapText(tester, 'OK');
      await tapKey(tester, 'period-apply');
      expect(h.asked('by-category'), {'from': '2026-12-01', 'to': '2026-12-09', 'type': 'expense'});
      expect(sentence(tester), endsWith('from Dec 1 to Dec 9, 2026.'));
      expect(inside('report-period', 'Dec 1, 2026 – Dec 9, 2026'), findsOneWidget);
    });
  });

  group('who sees what', () {
    testWidgets('somebody who only looks can use all of it', (tester) async {
      final h = ReportsHarness(permissions: reportViewerRights);
      await h.openReports(tester);
      await tapKey(tester, 'report-category-home');
      expect(byKey('transactions-search'), findsOneWidget);
    });

    testWidgets('without the right to the transactions a number leads nowhere', (tester) async {
      final h = ReportsHarness(permissions: ['reports.view']);
      await h.openReports(tester);
      expect(byKey('report-filter'), findsNothing);
      final before = h.api.sent('GET /transactions').length;
      await scrollTo(tester, byKey('report-category-home'));
      await tester.tap(byKey('report-category-home'), warnIfMissed: false);
      await tester.pumpAndSettle();
      expect(byKey('report-sentence'), findsOneWidget);
      expect(h.api.sent('GET /transactions'), hasLength(before));
    });
  });

  testWidgets('what can be tapped is large enough, and has a name', (tester) async {
    final semantics = tester.ensureSemantics();
    final h = ReportsHarness();
    await h.openReports(tester, small: false);
    await tapKey(tester, 'report-open-food');
    await expectLater(tester, meetsGuideline(iOSTapTargetGuideline));
    await expectLater(tester, meetsGuideline(labeledTapTargetGuideline));
    await expectLater(tester, meetsGuideline(textContrastGuideline));
    await tapKey(tester, 'report-view-cashFlow');
    await expectLater(tester, meetsGuideline(iOSTapTargetGuideline));
    semantics.dispose();
  });
}
