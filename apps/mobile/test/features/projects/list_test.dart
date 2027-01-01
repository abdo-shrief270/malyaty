import 'dart:async';

import 'package:flutter_riverpod/flutter_riverpod.dart' show ProviderScope;
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:malyaty/features/projects/projects_feature.dart';
import 'package:material_ui/material_ui.dart';

import 'support.dart';

const route = 'GET /projects';

Future<void> openProjectList(WidgetTester tester, WorkHarness h, {bool small = true}) async {
  await h.pump(tester, small: small);
  await tester.tap(byKey('nav-projects'));
  await tester.pumpAndSettle();
}

Future<void> pull(WidgetTester tester) async {
  await tester.fling(find.byType(ListView).hitTestable().last, const Offset(0, 3000), 5000);
  await tester.pumpAndSettle();
  await tester.fling(find.byType(ListView).hitTestable().last, const Offset(0, 500), 1500);
  await tester.pumpAndSettle();
}

/// The `projects` entry of the navigation.
void main() {
  for (final language in ['ar', 'en']) {
    testWidgets('what is worked on, with what came in and what is waiting ($language)', (tester) async {
      final h = WorkHarness(language: language);
      await openProjectList(tester, h);
      expect(h.api.sent(route).last.url.queryParameters['filter[status]'], 'active,paused');
      // 10,000 for the first stage and a third of the second.
      expect(inside('project-shop', '15,000'), findsOneWidget);
      expect(inside('project-shop', h.s('projects.late_of', {'amount': ''}).trim().split(' ').last), findsWidgets);
      expect(inside('project-shop', '38'), findsOneWidget);
      await tester.scrollUntilVisible(byKey('project-talks'), 100, scrollable: find.byType(Scrollable).last);
      expect(inside('project-talks', 'استشارات منى'), findsOneWidget);
      expect(byKey('project-old'), findsNothing);
      expect(tester.takeException(), isNull);
    });
  }

  testWidgets('the chips choose by status', (tester) async {
    final h = WorkHarness();
    await openProjectList(tester, h);
    for (final (chip, status, shown) in [
      ('lead', 'lead', 'idea'),
      ('done', 'done,cancelled', 'old'),
      ('all', null, 'shop'),
    ]) {
      await tapKey(tester, 'projects-$chip');
      expect(h.api.sent(route).last.url.queryParameters['filter[status]'], status);
      expect(byKey('project-$shown'), findsOneWidget);
    }
    expect(tester.takeException(), isNull);
  });

  testWidgets('nothing yet says what a project is for, and leads to the form', (tester) async {
    final h = WorkHarness()..projects = [];
    await openProjectList(tester, h);
    expect(find.text(t('projects.empty')), findsOneWidget);
    await tapKey(tester, 'projects-done');
    expect(find.text(t('projects.none_here')), findsOneWidget);
    await tapKey(tester, 'projects-add');
    expect(byKey('project-name'), findsOneWidget);
  });

  testWidgets('a viewer sees them and adds none', (tester) async {
    final h = WorkHarness(permissions: workViewerRights)..projects = [];
    await openProjectList(tester, h);
    expect(find.text(t('projects.empty_viewer')), findsOneWidget);
    expect(byKey('projects-add'), findsNothing);
  });

  testWidgets('it is loading, fails, and comes when it is tried again', (tester) async {
    final h = WorkHarness();
    final answer = Completer<http.Response>();
    h.api.on(route, (_) => answer.future);
    await h.pump(tester, small: true);
    await tester.tap(byKey('nav-projects'));
    await tester.pump(const Duration(milliseconds: 400));
    expect(find.bySemanticsLabel(t('common.loading')), findsWidgets);
    answer.complete(FakeApi.error(500, 'server_error', 'No.'));
    await tester.pumpAndSettle();
    h.api.on(route, (request) => FakeApi.jsonResponse(h.projectPage(request)));
    await tapText(tester, t('common.try_again'));
    expect(byKey('project-shop'), findsOneWidget);
  });

  testWidgets('the next page comes when it is asked for', (tester) async {
    final h = WorkHarness()..projectsAtOnce = 1;
    await openProjectList(tester, h);
    expect(byKey('project-talks'), findsNothing);
    await tapText(tester, t('common.show_more'));
    expect(byKey('project-talks'), findsOneWidget);
    expect(h.api.sent(route).last.url.queryParameters['cursor'], '1');
  });

  testWidgets('without a connection the last list stays, and says so', (tester) async {
    final h = WorkHarness();
    await openProjectList(tester, h);
    // Notes are nobody's business on a lost phone.
    expect(h.kept, contains('متجر النور'));
    expect(h.kept, isNot(contains('التسليم على ثلاث مراحل')));
    h.api.offline = true;
    await pull(tester);
    expect(byKey('project-shop'), findsOneWidget);
    expect(find.text(t('common.try_again')), findsWidgets);
  });

  testWidgets('a refusal hides what the phone kept, and offers nothing', (tester) async {
    final h = WorkHarness();
    await openProjectList(tester, h);
    h.api.fails(route, 403, 'module_disabled');
    await pull(tester);
    expect(byKey('project-shop'), findsNothing);
    expect(byKey('projects-add'), findsNothing);
    h.api.fails(route, 500, 'server_error');
    await pull(tester);
    expect(byKey('project-shop'), findsNothing);
  });

  testWidgets('a late answer of the workspace before is not shown in this one', (tester) async {
    final h = WorkHarness();
    await openProjectList(tester, h);
    final late = Completer<http.Response>();
    h.api.on(
      route,
      (request) => h.isHome(request)
          ? late.future
          : FakeApi.jsonResponse({
              'data': <Object>[],
              'meta': {'next_cursor': null},
            }),
    );
    await tapKey(tester, 'projects-all');
    h.switchWorkspace('01WSSHOP');
    await tester.pump(const Duration(seconds: 1));
    late.complete(
      FakeApi.jsonResponse({
        'data': h.projects,
        'meta': {'next_cursor': null},
      }),
    );
    await tester.pumpAndSettle();
    expect(find.textContaining('متجر النور'), findsNothing);
  });

  testWidgets('a project changed elsewhere is right here at once', (tester) async {
    final h = WorkHarness();
    await openProjectList(tester, h);
    h.changeProject('shop', {'name': 'متجر النور الجديد'});
    ProviderScope.containerOf(tester.element(find.byType(Scaffold).first))
        .read(projectChangesProvider.notifier)
        .reload();
    await tester.pumpAndSettle();
    expect(inside('project-shop', 'متجر النور الجديد'), findsOneWidget);
  });
}
