import 'dart:async';

import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:malyaty/features/contacts/contacts_feature.dart' show contactsChangesProvider;
import 'package:malyaty/features/currency/currency_feature.dart' show rateChangesProvider;
import 'package:malyaty/features/reports/reports_feature.dart';
import 'package:material_ui/material_ui.dart';

import 'support.dart';

const route = 'GET /reports/by-category';

void main() {
  Future<void> pull(WidgetTester tester) async {
    await tester.fling(find.byType(ListView).hitTestable().last, const Offset(0, 3000), 5000);
    await tester.pumpAndSettle();
    await tester.fling(find.byType(ListView).hitTestable().last, const Offset(0, 500), 1500);
    await tester.pumpAndSettle();
  }

  for (final language in ['ar', 'en']) {
    testWidgets('it is loading, fails, and comes when it is tried again ($language)', (tester) async {
      final h = ReportsHarness(language: language);
      final answer = Completer<http.Response>();
      h.api.on(route, (_) => answer.future);
      await h.pump(tester, small: true);
      await tester.tap(byKey('nav-reports'));
      await tester.pump(const Duration(milliseconds: 400));
      expect(find.bySemanticsLabel(t('common.loading', language: language)), findsWidgets);
      answer.complete(FakeApi.error(500, 'server_error', 'No.'));
      await tester.pumpAndSettle();
      h.api.json(route, byCategoryJson());
      await tapText(tester, t('common.try_again', language: language));
      expect(sentence(tester), contains('12,430'));
    });
  }

  for (final (code, says) in [('module_disabled', 'module_disabled'), ('forbidden', 'forbidden')]) {
    testWidgets('a refusal ($says) has a sentence, no button, and nothing stays on the phone', (tester) async {
      final h = ReportsHarness();
      await h.openReports(tester);
      expect(h.kept, contains('reports.category'));
      expect(h.kept, contains('1243000'));
      h.api
        ..fails(route, 403, code)
        ..fails('GET /dashboard', 500, 'server_error');
      await pull(tester);
      expect(byKey('report-sentence'), findsNothing);
      expect(byKey('report-period'), findsNothing);
      expect(find.text(t('common.try_again')), findsNothing);
      // The other reports and the widgets went with it.
      final reports = {
        for (final MapEntry(:key, :value) in h.prefs.values.entries)
          if (key.contains('reports.')) value,
      };
      expect(reports.join(), isNot(contains('1243000')));

      // No answer afterwards does not bring back what was refused.
      h.api.fails(route, 500, 'server_error');
      await pull(tester);
      expect(byKey('report-sentence'), findsNothing);
    });
  }

  testWidgets('a filter that is gone says so, and can be taken off', (tester) async {
    final h = ReportsHarness();
    await h.openReports(tester);
    h.api.on(
      route,
      (r) => r.url.queryParameters.containsKey('filter[category_id]')
          ? FakeApi.error(422, 'validation_failed', 'Wrong.', {
              'fields': {
                'filter.category_id': ['هذا التصنيف لم يعد موجودًا.'],
              },
            })
          : FakeApi.jsonResponse(byCategoryJson()),
    );
    await tapKey(tester, 'report-filter');
    await tapKey(tester, 'report-filter-category_expense');
    await tapText(tester, 'البيت');
    await tapKey(tester, 'report-filter-apply');
    await scrollTo(tester, find.text('هذا التصنيف لم يعد موجودًا.'));
    expect(find.text(t('common.try_again')), findsNothing);
    await tapKey(tester, 'report-filter-clear');
    expect(sentence(tester), contains('12,430'));
  });

  group('without a connection', () {
    testWidgets('what it opens with was kept, and is marked', (tester) async {
      final h = ReportsHarness();
      await h.openReports(tester);
      await h.restartOffline(tester);
      await tapKey(tester, 'nav-reports');
      expect(sentence(tester), contains('12,430'));
      expect(find.text(t('home.offline')), findsWidgets);
      // Another question has no answer.
      await tapKey(tester, 'report-kind-income');
      expect(byKey('report-sentence'), findsNothing);
    });

    testWidgets('what was kept last month does not stand in for this one', (tester) async {
      final h = ReportsHarness();
      await h.openReports(tester);
      await h.restartOffline(tester, now: DateTime.utc(2027, 1, 3, 12));
      await tapKey(tester, 'nav-reports');
      expect(byKey('report-sentence'), findsNothing);
    });

    testWidgets('the older answer on the phone does not replace the newer one on the screen', (tester) async {
      final h = ReportsHarness();
      await h.openReports(tester);
      final old = {...h.prefs.values};
      h.api.json(route, byCategoryJson(total: 2000000));
      await pull(tester);
      h.prefs.values.addAll(old);
      h.api.offline = true;
      await pull(tester);
      expect(sentence(tester), contains('20,000'));
      expect(find.text(t('home.offline')), findsWidgets);
    });
  });

  group('another workspace', () {
    testWidgets('sees nothing of the last one, not in a late answer either', (tester) async {
      final h = ReportsHarness();
      await h.openReports(tester);
      final late = Completer<http.Response>();
      h.api.on(
        route,
        (r) => r.headers['X-Workspace-Id'] == '01WSHOME'
            ? late.future
            : FakeApi.jsonResponse(byCategoryJson(total: 0, before: 0, categories: [])),
      );
      await tapKey(tester, 'report-kind-income');
      await tapKey(tester, 'report-kind-expense');
      h.switchWorkspace('01WSSHOP');
      await tester.pumpAndSettle();
      if (byKey('report-sentence').evaluate().isEmpty) {
        await tester.tap(byKey('nav-reports'));
        await tester.pumpAndSettle();
      }
      late.complete(FakeApi.jsonResponse(byCategoryJson(type: 'income')));
      await tester.pumpAndSettle();
      expect(sentence(tester), t('reports.expense_none', params: {'period': t('reports.period.thisMonth_in')}));
      expect(find.textContaining('12,430', findRichText: true), findsNothing);
    });

    testWidgets('is not asked for a filter of the last one, and an open sheet or page closes', (tester) async {
      final h = ReportsHarness();
      await h.openReports(tester);
      await tapKey(tester, 'report-filter');
      await tapKey(tester, 'report-filter-category_expense');
      await tapText(tester, 'البيت');
      await tapKey(tester, 'report-filter-apply');
      await tapKey(tester, 'report-period');
      h.switchWorkspace('01WSSHOP');
      await tester.pumpAndSettle();
      expect(byKey('period-apply'), findsNothing);
      for (final request in h.api.requests.where((r) => r.headers['X-Workspace-Id'] == '01WSSHOP')) {
        expect(request.url.queryParameters.keys, isNot(contains('filter[category_id]')));
      }
    });

    testWidgets('closes a report that another screen opened', (tester) async {
      final h = ReportsHarness();
      await h.start<void>(tester, (context) => openReports(context, ReportView.cashFlow));
      expect(sentence(tester), contains('12,500'));
      h.switchWorkspace('01WSSHOP');
      await tester.pumpAndSettle();
      expect(byKey('report-view-category'), findsNothing);
    });
  });

  group('it follows a change', () {
    testWidgets('of a transaction, made from the list behind a number', (tester) async {
      final h = ReportsHarness();
      await h.openReports(tester);
      await tapKey(tester, 'report-category-food');
      await tapKey(tester, 'transaction-e1');
      final before = h.api.sent(route).length;
      h.api.json(route, byCategoryJson(total: 1230950));
      await tapKey(tester, 'entry-cancel');
      await fill(tester, 'cancel-reason', 'سُجّلت بالخطأ');
      await tapKey(tester, 'cancel-confirm');
      await waitForMessage(tester);
      while (find.byType(BackButton).hitTestable().evaluate().isNotEmpty) {
        await goBack(tester);
      }
      expect(h.api.sent(route).length, greaterThan(before));
      await scrollTo(tester, byKey('report-sentence'));
      expect(sentence(tester), contains('12,309.50'));
    });

    testWidgets('of the contacts and of a rate', (tester) async {
      final h = ReportsHarness();
      await h.openReports(tester);
      h.api.noContent('DELETE /exchange-rates/override');
      for (final write in [
        () => h.container.read(contactsChangesProvider.notifier).reload(),
        () => h.container.read(rateChangesProvider.notifier).remove(on: today, foreign: 'USD', base: 'EGP'),
      ]) {
        final before = h.api.sent(route).length;
        write();
        await tester.pumpAndSettle();
        expect(h.api.sent(route), hasLength(before + 1));
        expect(byKey('report-sentence'), findsOneWidget);
      }
    });

    testWidgets('of the month, when the phone was left open over it', (tester) async {
      final h = ReportsHarness(language: 'en');
      await h.openReports(tester);
      await tapKey(tester, 'report-period');
      await tapKey(tester, 'period-lastMonth');
      expect(h.asked('by-category')['from'], '2026-11-01');
      h.now = DateTime.utc(2027, 1, 2, 12);
      await tapKey(tester, 'report-kind-income');
      expect(h.asked('by-category')['from'], '2026-12-01');
    });
  });
}
