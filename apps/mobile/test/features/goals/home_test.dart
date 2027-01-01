import 'package:flutter_test/flutter_test.dart';
import 'package:malyaty/features/goals/goals_feature.dart';

import 'support.dart';

/// The home widget `goals`.
void main() {
  for (final language in ['ar', 'en']) {
    testWidgets('the goals whose day comes first, and the way to them ($language)', (tester) async {
      final h = GoalHarness(language: language);
      await h.pump(tester, small: true);
      await scrollTo(tester, byKey('home-goal-laptop'));
      expect(inside('home-goal-aswan', '15,000'), findsOneWidget);
      expect(inside('home-goal-aswan', '1,500'), findsOneWidget);
      await tapKey(tester, 'home-goal-aswan');
      expect(byKey('goal-tiles'), findsOneWidget);
      await goBack(tester);
      await tapText(tester, h.s('goals.see_all'));
      expect(byKey('goals-archive'), findsOneWidget);
      expect(tester.takeException(), isNull);
    });
  }

  testWidgets('nothing to save for yet: whoever may adds a goal, and sees its page', (tester) async {
    final h = GoalHarness()..goals = [];
    await h.pump(tester, small: true);
    await tapText(tester, t('goals.add'));
    await fill(tester, 'goal-name', 'كاميرا');
    await fill(tester, 'goal-amount', '100');
    await tapKey(tester, 'goal-save');
    expect(byKey('goal-saved'), findsOneWidget);
    await goBack(tester);
    expect(inside('goals-widget', 'كاميرا'), findsOneWidget);
  });

  for (final isViewer in [false, true]) {
    testWidgets('once the only goal is reached it says so, and leads to it (viewer: $isViewer)', (tester) async {
      final h = GoalHarness(permissions: isViewer ? savingViewerRights : savingRights);
      h.goals = [...h.goals.where((goal) => goal['id'] == 'hard')];
      await h.pump(tester, small: true);
      expect(find.text(t(isViewer ? 'goals.widget.reached_viewer' : 'goals.widget.reached')), findsOneWidget);
      expect(find.text(t('goals.widget.empty')), findsNothing);
      await tapText(tester, t('goals.see_all'));
      expect(find.text('لأيام الشدة'), findsOneWidget);
    });
  }

  testWidgets('a viewer is offered no goal to add', (tester) async {
    final h = GoalHarness(permissions: savingViewerRights)..goals = [];
    await h.pump(tester, small: true);
    expect(byKey('goals-widget'), findsOneWidget);
    expect(find.text(t('goals.add')), findsNothing);
    expect(find.text(t('goals.put_aside')), findsNothing);
  });

  testWidgets('it fails and comes again, and shows nothing when the API has nothing for it', (tester) async {
    final h = GoalHarness();
    h.api.fails('GET /dashboard', 500, 'server_error');
    await h.pump(tester, small: true);
    h.api.on('GET /dashboard', (request) => FakeApi.jsonResponse({'widgets': h.widgetsOf(request)}));
    await tapText(tester, t('common.try_again'));
    expect(byKey('home-goal-aswan'), findsOneWidget);
    h.api.json('GET /dashboard', {
      'widgets': [
        {'key': 'goals', 'data': null},
      ],
    });
    h.container.read(goalChangesProvider.notifier).reload();
    await tester.pumpAndSettle();
    expect(byKey('goals-widget'), findsNothing);
  });

  testWidgets('nothing of a goal is on the home page of another workspace', (tester) async {
    final h = GoalHarness();
    await h.pump(tester, small: true);
    expect(byKey('home-goal-aswan'), findsOneWidget);
    h.switchWorkspace('01WSSHOP');
    await tester.pumpAndSettle();
    expect(byKey('home-goal-aswan'), findsNothing);
  });

  testWidgets('without the module there is no goal anywhere', (tester) async {
    final h = GoalHarness(permissions: workRights);
    await h.pump(tester, small: true);
    expect(byKey('nav-goals'), findsNothing);
    expect(byKey('goals-widget'), findsNothing);
    expect(h.api.sent('GET /goals'), isEmpty);
  });
}
