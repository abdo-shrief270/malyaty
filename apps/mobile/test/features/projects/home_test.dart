import 'package:flutter_test/flutter_test.dart';
import 'package:malyaty/features/projects/projects_feature.dart';
import 'package:malyaty/features/transactions/transactions_feature.dart'
    show addTransaction, transactionChangesProvider;

import 'support.dart';

/// Projects outside their own screens: the home page, the picker, and the way to transactions and back.
void main() {
  for (final language in ['ar', 'en']) {
    testWidgets('the home page says what is worked on, and leads there ($language)', (tester) async {
      final h = WorkHarness(language: language);
      await h.pump(tester, small: true);
      await scrollTo(tester, byKey('active-talks'));
      expect(inside('active-shop', '4'), findsOneWidget);
      expect(inside('active-talks', '500'), findsOneWidget);
      await tapKey(tester, 'active-shop');
      expect(byKey('project-tiles'), findsOneWidget);
      await goBack(tester);
      await tapText(tester, h.s('projects.see_all'));
      expect(byKey('projects-all'), findsOneWidget);
      expect(tester.takeException(), isNull);
    });
  }

  testWidgets('with no project the home page offers the first one, and opens it once it is added', (tester) async {
    final h = WorkHarness()..projects = [];
    await h.pump(tester, small: true);
    await tapText(tester, t('projects.add'));
    await fill(tester, 'project-name', 'تطبيق');
    await tapKey(tester, 'project-contact');
    await tapText(tester, 'شركة النور');
    await tapKey(tester, 'project-save');
    expect(byKey('project-tiles'), findsOneWidget);
    await goBack(tester);
    expect(inside('projects-active', 'تطبيق'), findsOneWidget);
  });

  testWidgets('a viewer is offered no project to add', (tester) async {
    final h = WorkHarness(permissions: workViewerRights)..projects = [];
    await h.pump(tester, small: true);
    expect(byKey('projects-active'), findsOneWidget);
    expect(find.text(t('projects.add')), findsNothing);
  });

  testWidgets('nothing of a project is on the home page of another workspace', (tester) async {
    final h = WorkHarness();
    await h.pump(tester, small: true);
    expect(byKey('active-shop'), findsOneWidget);
    h.switchWorkspace('01WSSHOP');
    await tester.pumpAndSettle();
    expect(byKey('active-shop'), findsNothing);
  });

  // Spending ---------------------------------------------------------------------------------------------------

  Future<WorkHarness> open(
    WidgetTester tester, {
    String language = 'ar',
    Set<String> fields = const {'transaction.project'},
    List<String> permissions = workRights,
    int spent = 5,
  }) async {
    final h = WorkHarness(language: language, fields: fields, permissions: permissions);
    h.entries = [
      for (var i = 1; i <= spent; i++)
        entryJson(
          'x$i',
          amount: i * 1000 + 700,
          description: 'صور $i',
          day: '2026-12-1$i',
          lines: [
            lineJson('l$i', i * 1000, project: 'shop'),
            lineJson('m$i', 700),
          ],
        ),
      ...h.entries,
    ];
    for (var i = 1; i <= spent; i++) {
      h.knows('x$i');
    }
    await h.start(tester, (context) => openProject(context, 'shop'));
    return h;
  }

  for (final language in ['ar', 'en']) {
    testWidgets('what was spent: the newest three, only the part for this project ($language)', (tester) async {
      final h = await open(tester, language: language);
      await scrollTo(tester, byKey('project-transactions'));
      expect(inside('spent-x5', '50'), findsOneWidget);
      expect(inside('spent-x5', '57'), findsNothing);
      expect(byKey('spent-x3'), findsOneWidget);
      expect(byKey('spent-x2'), findsNothing);
      await tapKey(tester, 'project-transactions');
      expect(h.api.sent('GET /transactions').last.url.queryParameters['filter[project_id]'], 'shop');
      expect(h.api.sent('GET /transactions').last.url.queryParameters.containsKey('filter[type]'), isFalse);
      expect(tester.takeException(), isNull);
    });
  }

  testWidgets('an expense is added for this project, and the page follows', (tester) async {
    final h = await open(tester, spent: 0);
    await scrollTo(tester, byKey('project-spending'));
    expect(find.text(t('projects.spent.empty')), findsOneWidget);
    await tapText(tester, t('projects.spent.add'));
    await fill(tester, 'entry-amount', '20');
    final asked = h.api.sent('GET /projects/shop/profitability').length;
    await tapKey(tester, 'entry-save');
    expect((h.api.lastBody('POST /transactions')['lines'] as List).single, containsPair('project_id', 'shop'));
    expect(h.api.sent('GET /projects/shop/profitability').length, greaterThan(asked));
  });

  testWidgets('where an expense takes no project, none is added here', (tester) async {
    await open(tester, fields: const {});
    await scrollTo(tester, byKey('project-transactions'));
    expect(find.text(t('projects.spent.add')), findsNothing);
  });

  testWidgets('an expense changed elsewhere is right here at once', (tester) async {
    final h = await open(tester);
    h.change('x5', {
      'lines': [lineJson('l5', 9900, project: 'shop')],
    });
    h.container.read(transactionChangesProvider.notifier).reload();
    await tester.pumpAndSettle();
    await scrollTo(tester, byKey('spent-x5'));
    expect(inside('spent-x5', '99'), findsOneWidget);
  });

  // In a transaction -------------------------------------------------------------------------------------------

  testWidgets('a transaction picks one of the projects, by a search too', (tester) async {
    final h = WorkHarness();
    await h.start(tester, addTransaction);
    await fill(tester, 'entry-amount', '20');
    await tapKey(tester, 'entry-more');
    await tapKey(tester, 'entry-project');
    // Cancelled ones are not offered.
    expect(byKey('pick-project-shop'), findsOneWidget);
    expect(byKey('pick-project-never'), findsNothing);
    await type(tester, 'project-picker-search', 'منى');
    await tester.pump(const Duration(seconds: 1));
    await tester.pumpAndSettle();
    expect(byKey('pick-project-shop'), findsNothing);
    await tapKey(tester, 'pick-project-talks');
    expect(inside('entry-project', 'استشارات منى'), findsOneWidget);
    await tapKey(tester, 'entry-save');
    expect((h.api.lastBody('POST /transactions')['lines'] as List).single, containsPair('project_id', 'talks'));
  });

  testWidgets('a transaction leads to its project', (tester) async {
    final h = WorkHarness();
    h.change('e1', {
      'lines': [lineJson('l1', 12050, project: 'shop')],
    });
    await h.openList(tester);
    await tapKey(tester, 'transaction-e1');
    expect(inside('entry-project-shop', 'متجر النور'), findsOneWidget);
    await tapKey(tester, 'entry-project-shop');
    expect(byKey('project-tiles'), findsOneWidget);
  });
}
