import 'dart:async';

import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:malyaty/core/session/session_providers.dart';
import 'package:malyaty/features/reports/reports_feature.dart' show ShareBar;
import 'package:material_ui/material_ui.dart';

import 'support.dart';

const route = 'GET /dashboard';

void main() {
  Map<String, String> asked(ReportsHarness h) => h.api.sent(route).last.url.queryParameters;

  for (final language in ['ar', 'en']) {
    testWidgets('both come with one request, in both languages ($language)', (tester) async {
      final h = ReportsHarness(language: language);
      await h.pump(tester, small: true);
      expect(h.api.sent(route), hasLength(1));
      expect(asked(h), {'keys': 'month_summary,top_categories'});
      await scrollTo(tester, byKey('month-comparison'));
      expect(inside('widget-month_summary', '9,000'), findsOneWidget);
      if (language == 'en') {
        expect(sentence(tester, 'month-comparison'), 'You spent EGP 800 less than from Nov 1 to Nov 22, 2026.');
      }
      await scrollTo(tester, byKey('top-rest'));
      expect(inside('top-rest', '(4)'), findsOneWidget);
      expect(tester.takeException(), isNull);
      expect(h.api.sent(route), hasLength(1));
    });
  }

  testWidgets('a hidden one is not asked for, and without both nothing is asked', (tester) async {
    final h = ReportsHarness()..layout = (order: [], hidden: ['month_summary']);
    await h.pump(tester);
    expect(asked(h), {'keys': 'top_categories'});
    final none = ReportsHarness()..layout = (order: [], hidden: ['month_summary', 'top_categories']);
    await none.pump(tester);
    expect(none.api.sent(route), isEmpty);
  });

  testWidgets('one without data shows its error, the other goes on, and trying again brings it', (tester) async {
    final h = ReportsHarness();
    h.widgets = {'month_summary': null, 'top_categories': topCategoriesJson()};
    await h.pump(tester);
    await scrollTo(tester, byKey('widget-month_summary'));
    expect(inside('widget-month_summary', t('reports.widget.failed')), findsOneWidget);
    await scrollTo(tester, byKey('top-food'));
    h.widgets = {'month_summary': monthSummaryJson(), 'top_categories': topCategoriesJson()};
    await scrollTo(tester, byKey('widget-month_summary'));
    await tapVisible(
      tester,
      find.descendant(of: byKey('widget-month_summary'), matching: find.text(t('common.try_again'))),
    );
    await scrollTo(tester, byKey('month-comparison'));
  });

  testWidgets('an API that does not answer shows an error in both, not in the rest of the home', (tester) async {
    final h = ReportsHarness();
    h.api.fails(route, 500, 'server_error');
    await h.pump(tester);
    await scrollTo(tester, byKey('recent-e1'));
    for (final key in ['month_summary', 'top_categories']) {
      await scrollTo(tester, byKey('widget-$key'));
      expect(
        find.descendant(of: byKey('widget-$key'), matching: find.text(t('common.try_again'))),
        findsOneWidget,
        reason: key,
      );
    }
  });

  testWidgets('a number leads to its transactions, and the title to the reports', (tester) async {
    final h = ReportsHarness();
    await h.pump(tester, small: true);
    Map<String, String> behind() => h.api.sent('GET /transactions').last.url.queryParameters;
    await tapKey(tester, 'top-home');
    expect(behind(), containsPair('filter[category_id]', 'home'));
    expect(behind().values, containsAll(['2026-12-01', '2026-12-22', 'expense', 'posted']));
    await goBack(tester);
    await tapKey(tester, 'top-none');
    expect(behind(), containsPair('filter[uncategorised]', 'true'));
    await goBack(tester);
    await tapKey(tester, 'top-rest');
    expect(sentence(tester), contains('12,430'));
    await goBack(tester);
    await tapVisible(
      tester,
      find.descendant(of: byKey('widget-month_summary'), matching: find.text(t('reports.widget.more'))),
    );
    expect(h.asked('trend'), contains('interval'));
  });

  testWidgets('an empty month leads to the first entry, once, and shows it afterwards', (tester) async {
    final h = ReportsHarness();
    h.entries = [];
    h.widgets = {
      'month_summary': monthSummaryJson(income: 0, expense: 0, before: 0),
      'top_categories': topCategoriesJson(entries: [], rest: false),
    };
    h.layout = (order: [], hidden: ['recent_transactions']);
    await h.pump(tester, small: true);
    await scrollTo(tester, find.text(t('reports.widget.empty_spent')));
    await scrollTo(tester, find.text(t('reports.widget.empty_month')));
    expect(find.text(t('transactions.add')), findsOneWidget);
    await tapText(tester, t('transactions.add'));
    h.widgets = {'month_summary': monthSummaryJson(income: 0, expense: 1200), 'top_categories': topCategoriesJson()};
    await fill(tester, 'entry-amount', '12');
    await tapKey(tester, 'entry-save');
    await scrollTo(tester, byKey('widget-month_summary'));
    expect(inside('widget-month_summary', '12'), findsWidgets);
    expect(find.text(t('reports.widget.empty_month')), findsNothing);
  });

  testWidgets('somebody who only looks sees them without a button for a first one', (tester) async {
    final h = ReportsHarness(permissions: reportViewerRights);
    h.entries = [];
    h.widgets = {
      'month_summary': monthSummaryJson(income: 0, expense: 0, before: 0),
      'top_categories': topCategoriesJson(entries: [], rest: false),
    };
    await h.pump(tester, small: true);
    await scrollTo(tester, find.text(t('reports.widget.empty_month')));
    expect(find.text(t('transactions.add')), findsNothing);
  });

  testWidgets('with the amounts hidden nothing tells how much or which way', (tester) async {
    final h = ReportsHarness()..hideBalances();
    await h.pump(tester);
    await scrollTo(tester, byKey('widget-month_summary'));
    expect(byKey('month-comparison'), findsNothing);
    expect(find.textContaining(RegExp(r'\d,\d\d\d'), findRichText: true), findsNothing);
    await scrollTo(tester, byKey('top-rest'));
    expect(find.byType(ShareBar), findsNothing);
    expect(find.textContaining('%'), findsNothing);
  });

  testWidgets('without a connection the last ones are shown', (tester) async {
    final h = ReportsHarness();
    await h.pump(tester);
    await h.restartOffline(tester);
    await scrollTo(tester, byKey('month-comparison'));
    // Another month: what is kept says nothing about it.
    await h.restartOffline(tester, now: DateTime.utc(2027, 1, 3, 12));
    await scrollTo(tester, byKey('widget-month_summary'));
    expect(byKey('month-comparison'), findsNothing);
  });

  testWidgets('nothing of the last workspace shows in the next, not in a late answer either', (tester) async {
    final h = ReportsHarness();
    final late = Completer<http.Response>();
    final empty = {
      'widgets': [
        {'key': 'month_summary', 'data': monthSummaryJson(income: 0, expense: 0, before: 0)},
        {'key': 'top_categories', 'data': topCategoriesJson(entries: [], rest: false)},
      ],
    };
    h.api.on(route, (r) => r.headers['X-Workspace-Id'] == '01WSHOME' ? late.future : FakeApi.jsonResponse(empty));
    await h.pump(tester, size: const Size(390, 3000));
    h.switchWorkspace('01WSSHOP');
    await tester.pumpAndSettle();
    late.complete(
      FakeApi.jsonResponse({
        'widgets': [
          {'key': 'month_summary', 'data': monthSummaryJson()},
          {'key': 'top_categories', 'data': topCategoriesJson()},
        ],
      }),
    );
    await tester.pumpAndSettle();
    expect(h.container.read(currentWorkspaceIdProvider), '01WSSHOP');
    expect(find.text(t('reports.widget.empty_month')), findsOneWidget);
    expect(byKey('top-food'), findsNothing);
    final there = h.api.sent(route).where((r) => r.headers['X-Workspace-Id'] == '01WSSHOP');
    expect(there, hasLength(1));
  });
}
