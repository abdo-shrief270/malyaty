import 'package:flutter_test/flutter_test.dart';
import 'package:malyaty/core/api/json.dart';
import 'package:malyaty/features/ai/ai_feature.dart' show claudeLoaderProvider;

import '../../support/harness.dart';
import '../ai/support.dart';
import 'support.dart';

const _show = 'GET /assistant/insights';
const _ask = 'POST /assistant/insights';

const _widgets = [
  {'key': 'ask_assistant', 'size': 'lg'},
  {'key': 'month_insight', 'size': 'lg'},
];

final _points = <Json>[
  {'tone': 'good', 'title': 'Less on food', 'text': 'You spent less on food than in November.', 'amount': egp(120000)},
  {'tone': 'watch', 'title': 'Two subscriptions', 'text': 'You pay twice for the same.', 'amount': null},
  {'tone': 'new_one', 'title': 'Rent', 'text': 'As every month.', 'amount': null},
];

void _set(AssistantHarness h, Json insight) => h.api.json(_show, {'data': insight});

Future<AssistantHarness> _home(
  WidgetTester tester, {
  bool agreed = true,
  String language = 'ar',
  bool small = false,
  Json? insight,
}) async {
  final h = AssistantHarness(agreed: agreed, language: language, widgets: _widgets);
  if (insight != null) _set(h, insight);
  standStill(tester);
  await h.pump(tester, small: small);
  return h;
}

void main() {
  testWidgets('what is written on the home screen opens the chat', (tester) async {
    final h = await _home(tester);
    await write(tester, 'lunch 90');
    expect(h.api.lastBody('POST /assistant/conversations'), {'text': 'lunch 90'});
    expect(key('claude-bubble'), findsOneWidget);
    await askAgain(tester, times: 2);
    expect(find.text('Done.'), findsOneWidget);
    await goBack(tester);
    expect(boxText(tester), isEmpty);
  });

  testWidgets('sends it only once the member agreed, and "Not now" goes back', (tester) async {
    final h = await _home(tester, agreed: false);
    await write(tester, 'lunch 90');
    expect(key('claude-consent'), findsOneWidget);
    expect(find.text('lunch 90'), findsOneWidget);
    await tapVisible(tester, key('claude-refuse'));
    expect(key('claude-consent'), findsNothing);
    expect(h.api.sent('POST /assistant/conversations'), isEmpty);

    await write(tester, 'lunch 95');
    await tapVisible(tester, key('claude-agree'));
    expect(h.api.sent('POST /assistant/conversations'), hasLength(1));
    expect(h.api.lastBody('POST /assistant/conversations'), {'text': 'lunch 95'});
  });

  for (final language in ['ar', 'en']) {
    testWidgets('looks at the month when it is asked to ($language, a small phone)', (tester) async {
      final h = await _home(tester, language: language, small: true);
      await scrollTo(tester, key('insight-ask'));
      expect(h.api.sent(_ask), isEmpty);
      h.api.json(_ask, {'data': insightJson(status: 'thinking')});
      _set(h, insightJson(status: 'thinking'));
      await tapVisible(tester, key('insight-ask'));
      expect(h.api.lastBody(_ask), {'month': '2026-12'});
      expect(key('claude-thinking'), findsOneWidget);
      await askAgain(tester);
      _set(h, insightJson(status: 'done', points: _points));
      await askAgain(tester);
      expect(key('claude-thinking'), findsNothing);
      await scrollTo(tester, find.text('Rent'));
      expect(find.text('Less on food'), findsOneWidget);
      await scrollTo(tester, key('insight-report'));
      final asked = h.api.sent(_show).length;
      expect(h.api.sent(_show).last.url.queryParameters['month'], '2026-12');
      await askAgain(tester, times: 3);
      expect(h.api.sent(_show), hasLength(asked));
      expect(find.text(a('assistant.insight.again', language: language)), findsOneWidget);
      expect(tester.takeException(), isNull);
    });
  }

  testWidgets('tells us about what was written about a month', (tester) async {
    final h = await _home(tester);
    _set(h, insightJson(status: 'done', points: _points));
    h.api.json(_ask, {'data': insightJson(status: 'done', points: _points)});
    await tapVisible(tester, key('insight-ask'));
    h.api.noContent('POST /assistant/reports');
    await tapVisible(tester, key('report'));
    await tapVisible(tester, key('report-send'));
    expect(h.api.lastBody('POST /assistant/reports'), {'month': '2026-12', 'reason': 'offensive'});
    expect(key('reported'), findsOneWidget);
  });

  testWidgets('asks for the agreement first', (tester) async {
    final h = await _home(tester, agreed: false);
    await tapVisible(tester, key('insight-ask'));
    expect(key('claude-consent'), findsOneWidget);
    await tapVisible(tester, key('claude-refuse'));
    expect(h.api.sent(_ask), isEmpty);
    await tapVisible(tester, key('insight-ask'));
    h.api.json(_ask, {'data': insightJson(status: 'thinking')});
    _set(h, insightJson(status: 'thinking'));
    await tapVisible(tester, key('claude-agree'));
    expect(h.api.sent(_ask), hasLength(1));
    expect(key('claude-thinking'), findsOneWidget);
  });

  testWidgets('says why there is nothing', (tester) async {
    final h = await _home(
      tester,
      language: 'en',
      insight: insightJson(status: 'failed', error: 'unavailable'),
    );
    await scrollTo(tester, key('insight-failed'));
    h.api.fails(_ask, 409, 'insight_no_data', message: 'From the API.');
    await tapVisible(tester, key('insight-ask'));
    expect(find.textContaining('Nothing is recorded in Dec'), findsOneWidget);
    h.api.fails(_ask, 429, 'quota_exceeded', details: {'metric': 'ai_credits', 'resets_on': '2027-01-01'});
    await tapVisible(tester, key('insight-ask'));
    expect(find.textContaining('Jan 1, 2027'), findsOneWidget);
    expect(key('insight-ask'), findsNothing);
  });

  testWidgets('waits on after coming back, and gives up without a connection', (tester) async {
    final h = await _home(tester, insight: insightJson(status: 'thinking'));
    final asked = h.api.sent(_show).length;
    await background(tester);
    await tester.pump(const Duration(seconds: 10));
    expect(h.api.sent(_show), hasLength(asked));
    await foreground(tester);
    expect(h.api.sent(_show).length, greaterThan(asked));

    h.api.offline = true;
    await askAgain(tester, times: 5);
    await scrollTo(tester, key('insight-lost'));
    h.api.offline = false;
    _set(h, insightJson(status: 'done', points: _points));
    await tapVisible(tester, find.text(a('assistant.look_again')));
    await askAgain(tester);
    await scrollTo(tester, find.text('Less on food'));
  });

  testWidgets('goes with the agreement', (tester) async {
    final h = await _home(
      tester,
      insight: insightJson(status: 'done', points: _points),
    );
    await scrollTo(tester, find.text('Less on food'));
    _set(h, insightJson());
    h.claude.consent = consentJson();
    await h.container.read(claudeLoaderProvider.notifier).withdraw();
    await tester.pumpAndSettle();
    expect(find.text('Less on food'), findsNothing);
  });

  testWidgets('says that it could not be loaded', (tester) async {
    final h = AssistantHarness(widgets: _widgets);
    h.api.fails(_show, 500, 'server_error', message: 'Oops.');
    await h.pump(tester);
    await scrollTo(tester, find.text('Oops.'));
    _set(h, insightJson());
    await tapVisible(tester, find.text(text('common.try_again')));
    expect(key('insight-ask'), findsOneWidget);
  });
}
