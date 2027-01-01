import 'package:flutter_test/flutter_test.dart';
import 'package:malyaty/core/api/json.dart';
import 'package:malyaty/core/widgets/widgets.dart';
import 'package:malyaty/features/ai/ai_feature.dart';
import 'package:malyaty/features/invoicing/invoicing_feature.dart' show invoicesChangesProvider;
import 'package:malyaty/features/projects/projects_feature.dart' show projectChangesProvider;
import 'package:malyaty/features/scheduled/scheduled_feature.dart' show scheduledChangesProvider;
import 'package:malyaty/features/time_tracking/time_tracking_feature.dart' show timeChangesProvider;
import 'package:malyaty/features/transactions/transactions_feature.dart';

import '../../support/fakes.dart';
import '../../support/harness.dart';
import '../ai/support.dart';
import 'support.dart';

const _confirm = 'POST /assistant/actions/A1/confirm';
const _dismiss = 'POST /assistant/actions/A1/dismiss';

final _asked = messageJson('M1', isMine: true, content: 'I paid 500 for internet');
Json _card([Json? action]) => messageJson('M2', content: 'Here it is.', actions: [action ?? actionJson()]);

void main() {
  for (final language in ['ar', 'en']) {
    testWidgets('writes, waits and approves ($language, a small phone)', (tester) async {
      final h = AssistantHarness(language: language);
      h.assistant.answer = _card(
        actionJson(
          button: 'Record it',
          done: 'Recorded',
          rows: [
            rowJson('Account', 'text', 'Cash'),
            rowJson('Day', 'date', '2026-12-22'),
            rowJson('Rate', 'something_new', 'x'),
          ],
        ),
      );
      await h.open(tester, small: true);
      expect(key('assistant-empty'), findsOneWidget);

      await write(tester, ' I paid 500 for internet ');
      expect(h.api.lastBody('POST /assistant/conversations'), {'text': 'I paid 500 for internet'});
      expect(boxText(tester), isEmpty);
      expect(key('claude-thinking'), findsOneWidget);

      await askAgain(tester, times: 2);
      expect(key('claude-thinking'), findsNothing);
      await scrollTo(tester, find.text('Here it is.'));
      expect(find.text('Here it is.'), findsOneWidget);
      expect(h.api.sent(_confirm), isEmpty);
      final asked = h.asked;
      await askAgain(tester, times: 3);
      expect(h.asked, asked, reason: 'nothing to wait for');

      expect(find.descendant(of: key('card-confirm'), matching: find.text('Record it')), findsOneWidget);
      await tapVisible(tester, key('card-confirm'));
      expect(h.api.sent(_confirm), hasLength(1));
      expect(h.api.lastBody(_confirm), {'revision': 1});
      expect(key('card-done'), findsOneWidget);
      expect(find.textContaining('Recorded', findRichText: true), findsOneWidget);
      expect(tester.takeException(), isNull);
    });
  }

  for (final looksAhead in [true, false]) {
    testWidgets('begins with four things, what can be spent among them: $looksAhead', (tester) async {
      final h = AssistantHarness(permissions: ['assistant.view', if (looksAhead) 'forecast.view']);
      await h.open(tester);
      expect(
        [
          for (final name in ['spent', 'food', 'owed', 'left', 'account'])
            if (key('starter-$name').evaluate().isNotEmpty) name,
        ],
        ['spent', 'food', 'owed', looksAhead ? 'left' : 'account'],
      );
    });
  }

  testWidgets('has the chats of before once the newer text is agreed to', (tester) async {
    final h = AssistantHarness(agreed: false);
    h.claude.consent = consentJson(agreedBefore: true);
    h.assistant.put([_asked, _card()]);
    await h.open(tester);
    expect(key('claude-again'), findsOneWidget);
    await tapVisible(tester, key('claude-refuse'));
    expect(find.text(c('claude.consent.again')), findsOneWidget);
    await tester.tap(find.text(a('assistant.agree_look')));
    await tester.pumpAndSettle();
    await tapVisible(tester, key('claude-agree'));
    await tester.tap(key('earlier-chats'));
    await tester.pumpAndSettle();
    await tester.tap(key('chat-C1'));
    await tester.pumpAndSettle();
    expect(key('card'), findsOneWidget);
  });

  testWidgets('sends nothing before the member agreed', (tester) async {
    final h = AssistantHarness(agreed: false);
    await h.open(tester);
    expect(key('claude-consent'), findsOneWidget);
    expect(box, findsNothing);
    expect(key('new-chat'), findsNothing);

    // A tab cannot be closed: it says so, and offers the words again.
    await tapVisible(tester, key('claude-refuse'));
    expect(find.text(c('claude.settings.not_agreed')), findsOneWidget);
    await tester.tap(find.text(a('assistant.agree_look')));
    await tester.pumpAndSettle();
    await tapVisible(tester, key('claude-agree'));
    expect(key('assistant-empty'), findsOneWidget);
    expect(h.api.requests.where((request) => request.url.path.contains('/assistant/')), isEmpty);
  });

  testWidgets('asks again when the agreement was taken back elsewhere, and keeps the words', (tester) async {
    final h = AssistantHarness();
    await h.open(tester);
    h.api.fails('POST /assistant/conversations', 403, 'ai_consent_required');
    await write(tester, 'hello');
    expect(key('claude-consent'), findsOneWidget);
    expect(find.descendant(of: key('claude-bubble'), matching: find.text('hello')), findsOneWidget);

    FakeAssistant(h.api);
    await tapVisible(tester, key('claude-agree'));
    expect(h.api.lastBody('POST /assistant/conversations'), {'text': 'hello'});
    expect(key('claude-thinking'), findsOneWidget);
  });

  testWidgets('a change shows before and after, and closes with "Cancel"', (tester) async {
    final h = AssistantHarness(language: 'en');
    await h.openEarlier(tester, [
      _asked,
      _card(
        actionJson(
          title: 'Change the expense',
          amount: null,
          rows: [
            rowJson('Amount', 'money', egp(60000), was: egp(50000)),
            rowJson('Note', 'text', null, was: 'Old'),
            rowJson('Switched on', 'feature', 'contacts'),
          ],
        ),
      ),
    ]);
    expect(find.bySemanticsLabel(RegExp('Before:')), findsNWidgets(2));
    expect(find.text('Nothing'), findsOneWidget);
    expect(find.textContaining('Contacts'), findsOneWidget);
    await tapVisible(tester, key('card-dismiss'));
    expect(h.api.sent(_dismiss), hasLength(1));
    expect(key('card-dismissed'), findsOneWidget);
  });

  testWidgets('the line that stays names the feature a card switched on', (tester) async {
    final h = AssistantHarness(language: 'en');
    await h.openEarlier(tester, [
      _asked,
      _card(
        actionJson(
          title: 'Switch on',
          amount: null,
          summary: null,
          done: 'Switched on',
          rows: [rowJson('Feature', 'feature', 'contacts')],
        ),
      ),
    ]);
    await tapVisible(tester, key('card-confirm'));
    expect(find.textContaining('Switched on · \u2068Contacts\u2069', findRichText: true), findsOneWidget);
  });

  testWidgets('a dangerous card can be kept, and says what it did', (tester) async {
    final h = AssistantHarness(language: 'en');
    await h.openEarlier(tester, [
      _asked,
      _card(actionJson(isDanger: true, amount: null, button: 'Delete', done: 'Deleted')),
    ]);
    expect(find.text('Delete'), findsOneWidget);
    expect(find.text('Keep it'), findsOneWidget);
    await tapVisible(tester, key('card-confirm'));
    expect(find.textContaining('Deleted', findRichText: true), findsOneWidget);
  });

  testWidgets('a card that changed meanwhile is shown as it is now, and needs another tap', (tester) async {
    final h = AssistantHarness();
    await h.openEarlier(tester, [_asked, _card()]);
    h.api.fails(_confirm, 409, 'assistant_action_changed', message: 'The balance moved.');
    h.assistant.put([_asked, _card(actionJson(title: 'Another title', revision: 2))]);
    await tapVisible(tester, key('card-confirm'));
    expect(find.text('Another title'), findsOneWidget);
    expect(find.text('The balance moved.'), findsOneWidget);
    expect(h.api.lastBody(_confirm), {'revision': 1});
    expect(h.api.sent(_confirm), hasLength(1));
    // The next tap is for what is on the screen now.
    await tapVisible(tester, key('card-confirm'));
    expect(h.api.lastBody(_confirm), {'revision': 2});
  });

  testWidgets('a changed card that could not be loaded cannot be approved', (tester) async {
    final h = AssistantHarness();
    await h.openEarlier(tester, [_asked, _card()]);
    h.api
      ..fails(_confirm, 409, 'assistant_action_changed')
      ..fails('GET /assistant/conversations/C1', 500, 'server_error');
    await tapVisible(tester, key('card-confirm'));
    expect(key('answer-lost'), findsOneWidget);
    await tapVisible(tester, key('card-confirm'));
    expect(h.api.sent(_confirm), hasLength(1));

    FakeAssistant(h.api).put([_asked, _card()]);
    await tapVisible(tester, find.text(a('assistant.look_again')));
    await tapVisible(tester, key('card-confirm'));
    expect(h.api.sent(_confirm), hasLength(2));
    expect(key('card-done'), findsOneWidget);
  });

  testWidgets('a refused card closes and says why', (tester) async {
    final h = AssistantHarness();
    await h.openEarlier(tester, [_asked, _card()]);
    h.api.fails(_confirm, 409, 'assistant_action_failed', message: 'The account is closed.');
    h.assistant.put([_asked, _card(actionJson(status: 'failed', error: 'The account is closed.'))]);
    await tapVisible(tester, key('card-confirm'));
    expect(key('card-failed'), findsOneWidget);
    expect(find.text('The account is closed.'), findsOneWidget);
    expect(key('card-confirm'), findsNothing);
  });

  testWidgets('an answer that was lost: the card is asked for again, and so is what other screens show', (
    tester,
  ) async {
    final h = AssistantHarness();
    await h.openEarlier(tester, [_asked, _card()]);
    final before = h.container.read(transactionChangesProvider);
    h.api.on(_confirm, (_) => FakeApi.error(500, 'server_error', 'Oops.'));
    h.assistant.put([_asked, _card(actionJson(status: 'done'))]);
    await tapVisible(tester, key('card-confirm'));
    expect(key('card-done'), findsOneWidget);
    expect(h.container.read(transactionChangesProvider), isNot(same(before)));
  });

  testWidgets('after a card everything else loads again', (tester) async {
    final h = AssistantHarness();
    await h.openEarlier(tester, [_asked, _card()]);
    final changes = [
      transactionChangesProvider,
      projectChangesProvider,
      timeChangesProvider,
      invoicesChangesProvider,
      scheduledChangesProvider,
    ];
    final before = changes.map(h.container.read<Object?>).toList();
    final capabilities = h.api.sent('GET /me/capabilities').length;
    await tapVisible(tester, key('card-confirm'));
    for (final (index, provider) in changes.indexed) {
      expect(h.container.read<Object?>(provider), isNot(same(before[index])));
    }
    expect(h.api.sent('GET /me/capabilities').length, greaterThan(capabilities));
  });

  for (final (type, request) in [
    ('transaction', 'GET /transactions/X1'),
    ('project', 'GET /projects/X1'),
    ('invoice', 'GET /invoices/X1'),
    ('scheduled', 'GET /scheduled-items/X1'),
    ('time_entry', 'GET /time-entries'),
  ]) {
    testWidgets('opens what was made: $type', (tester) async {
      final h = AssistantHarness();
      await h.openEarlier(tester, [
        _asked,
        _card(actionJson(status: 'done', link: {'type': type, 'id': 'X1'})),
      ]);
      await tapVisible(tester, key('card-open'));
      expect(h.api.sent(request), isNotEmpty);
    });
  }

  testWidgets('offers nothing to open where this app has no screen for it', (tester) async {
    final h = AssistantHarness();
    await h.openEarlier(tester, [
      _asked,
      _card(actionJson(status: 'done', link: {'type': 'spaceship', 'id': 'X1'})),
    ]);
    expect(key('card-done'), findsOneWidget);
    expect(key('card-open'), findsNothing);
  });

  testWidgets('nobody approves an amount that is hidden', (tester) async {
    final h = AssistantHarness();
    h.prefs.values['privacy.hide_balances'] = '1';
    await h.openEarlier(tester, [_asked, _card()]);
    expect(key('card-confirm'), findsNothing);
    await tapVisible(tester, key('card-show'));
    expect(h.api.sent(_confirm), isEmpty);
    expect(key('card-confirm'), findsOneWidget);
  });

  testWidgets('shows a figure, and sends a suggestion with one tap', (tester) async {
    final h = AssistantHarness(language: 'en');
    await h.openEarlier(tester, [
      _asked,
      messageJson(
        'M2',
        content: 'You spent 1,200 on food.',
        suggestions: ['And last month?'],
        figure: {
          'title': 'Food in December',
          'amount': egp(120000),
          'rows': [
            {'label': 'Groceries', 'detail': '12 times', 'amount': egp(90000)},
            {'label': 'Restaurants', 'detail': null, 'amount': egp(30000)},
          ],
        },
      ),
    ], small: true);
    await scrollTo(tester, find.text('Food in December'));
    await scrollTo(tester, find.text('Restaurants'));
    await tapVisible(tester, find.text('And last month?'));
    expect(h.api.lastBody('POST /assistant/conversations/C1/messages'), {'text': 'And last month?'});
    expect(key('suggestions'), findsNothing);
    expect(tester.takeException(), isNull);
  });

  for (final language in ['ar', 'en']) {
    testWidgets('tells us about a bad answer, and says first what goes along ($language, a small phone)', (
      tester,
    ) async {
      final h = AssistantHarness(language: language);
      await h.openEarlier(tester, [_asked, messageJson('M2', content: 'You are bad with money.')], small: true);
      await tapVisible(tester, key('report'));
      expect(find.text(a('assistant.report.along', language: language)), findsOneWidget);
      await tapVisible(tester, key('reason-wrong'));
      await tester.enterText(key('report-note'), ' It was 900. ');
      h.api.fails('POST /assistant/reports', 429, 'rate_limited');
      await tapVisible(tester, key('report-send'));
      expect(find.text(a('assistant.report.too_many', language: language)), findsOneWidget);
      h.api.noContent('POST /assistant/reports');
      await tapVisible(tester, key('report-send'));
      expect(h.api.lastBody('POST /assistant/reports'), {'message_id': 'M2', 'reason': 'wrong', 'note': 'It was 900.'});
      expect(key('report-form'), findsNothing);
      expect(key('reported'), findsOneWidget);
      expect(tester.takeException(), isNull);
    });
  }

  testWidgets('the messages of the plan are used up', (tester) async {
    final h = AssistantHarness(language: 'en');
    await h.open(tester);
    h.api.fails(
      'POST /assistant/conversations',
      429,
      'quota_exceeded',
      details: {'metric': 'ai_credits', 'resets_on': '2027-01-01'},
    );
    await write(tester, 'hello');
    expect(key('used-up'), findsOneWidget);
    expect(find.textContaining('Jan 1, 2027'), findsOneWidget);
    expect(box, findsNothing);
    expect(key('add-by-hand'), findsOneWidget);
  });

  testWidgets('a full chat offers a new one and keeps the words', (tester) async {
    final h = AssistantHarness();
    await h.openEarlier(tester, [_asked, messageJson('M2', content: 'Hi.')]);
    h.api.fails('POST /assistant/conversations/C1/messages', 409, 'conversation_full', message: 'This chat is full.');
    await write(tester, 'one more');
    expect(find.text('This chat is full.'), findsOneWidget);
    expect(boxText(tester), 'one more');
    await tapVisible(tester, find.text(a('assistant.new')));
    expect(boxText(tester), 'one more');
    await send(tester);
    expect(h.api.lastBody('POST /assistant/conversations'), {'text': 'one more'});
  });

  testWidgets('no connection: the words stay, and go once', (tester) async {
    final h = AssistantHarness();
    await h.open(tester);
    h.api.offline = true;
    await write(tester, 'hello');
    expect(key('send-failure'), findsOneWidget);
    expect(boxText(tester), 'hello');
    h.api.offline = false;
    await send(tester);
    final sent = h.api.sent('POST /assistant/conversations');
    expect(sent, hasLength(2));
    expect(sent.first.headers['Idempotency-Key'], isNotNull);
    expect(sent.last.headers['Idempotency-Key'], sent.first.headers['Idempotency-Key']);
    expect(key('send-failure'), findsNothing);
  });

  testWidgets('an answer that did not come can be asked for again', (tester) async {
    final h = AssistantHarness();
    await h.openEarlier(tester, [_asked, messageJson('M2', status: 'failed', error: 'unavailable')]);
    expect(find.text(a('assistant.failed.unavailable')), findsOneWidget);
    await tapVisible(tester, find.text(text('common.try_again')));
    expect(h.api.lastBody('POST /assistant/conversations/C1/messages'), {'text': 'I paid 500 for internet'});
  });

  testWidgets('says that Claude was stopped for everybody', (tester) async {
    final h = AssistantHarness();
    await h.openEarlier(tester, [_asked, messageJson('M2', status: 'failed', error: 'paused')]);
    expect(find.text(a('assistant.failed.paused')), findsOneWidget);
    expect(find.text(a('assistant.failed.unavailable')), findsNothing);
  });

  testWidgets('what Claude refused is not asked again, and a chat that got too long is left', (tester) async {
    final h = AssistantHarness();
    await h.openEarlier(tester, [_asked, messageJson('M2', status: 'failed', error: 'refused')]);
    expect(find.text(text('common.try_again')), findsNothing);
    h.assistant.put([_asked, messageJson('M2', status: 'failed', error: 'too_long')]);
    await tester.tap(key('new-chat'));
    await tester.pumpAndSettle();
    await tester.tap(key('earlier-chats'));
    await tester.pumpAndSettle();
    await tester.tap(key('chat-C1'));
    await tester.pumpAndSettle();
    await tapVisible(tester, find.text(a('assistant.new')));
    expect(key('assistant-empty'), findsOneWidget);
  });

  testWidgets('stops asking behind another app, another tab and another page', (tester) async {
    final h = AssistantHarness();
    h.assistant.thinks = 1000;
    await h.open(tester);
    await write(tester, 'hello');
    await askAgain(tester);
    expect(h.asked, 1);

    await background(tester);
    await tester.pump(const Duration(seconds: 10));
    expect(h.asked, 1);
    await foreground(tester);
    expect(h.asked, 2, reason: 'at once');

    await h.tab(tester, 'dashboard');
    await askAgain(tester, times: 5);
    expect(h.asked, 2);
    await h.tab(tester, 'assistant');
    expect(h.asked, 3);

    await tester.tap(key('earlier-chats'));
    await tester.pumpAndSettle();
    await askAgain(tester, times: 5);
    expect(h.asked, 3);
    await goBack(tester);
    expect(h.asked, 4);
    h.assistant.thinks = 0;
  });

  testWidgets('closes the microphone behind another tab and another page, and keeps the words', (tester) async {
    final speech = FakeSpeech();
    final h = AssistantHarness(speech: speech);
    h.prefs.values['claude.voice_told'] = '1';
    await h.open(tester);
    Future<void> speak(String words) async {
      await tapVisible(tester, key('claude-voice'));
      speech.hear(words);
      await tester.pump();
      expect(speech.isOpen, isTrue);
    }

    await speak('Taxi');
    await h.tab(tester, 'dashboard');
    expect(speech.isOpen, isFalse);
    await h.tab(tester, 'assistant');
    expect(key('claude-voice'), findsOneWidget);
    expect(boxText(tester), 'Taxi');

    await speak('50');
    await tester.tap(key('earlier-chats'));
    await tester.pumpAndSettle();
    expect(speech.isOpen, isFalse);
    await goBack(tester);
    expect(boxText(tester), 'Taxi 50');
  });

  testWidgets('says so when the answer cannot be found out', (tester) async {
    final h = AssistantHarness();
    await h.open(tester);
    await write(tester, 'hello');
    h.api.offline = true;
    await askAgain(tester, times: 4);
    expect(key('answer-lost'), findsOneWidget);
    expect(key('claude-thinking'), findsNothing);
    h.api.offline = false;
    await tapVisible(tester, find.text(a('assistant.look_again')));
    await askAgain(tester, times: 2);
    expect(find.text('Done.'), findsOneWidget);
  });

  testWidgets('deletes a chat for good, also the open one', (tester) async {
    final h = AssistantHarness();
    h.api.noContent('DELETE /assistant/conversations/C1');
    await h.openEarlier(tester, [_asked, messageJson('M2', content: 'Hi.')]);
    await tester.tap(key('earlier-chats'));
    await tester.pumpAndSettle();
    await tester.tap(key('delete-C1'));
    await tester.pumpAndSettle();
    expect(h.api.sent('DELETE /assistant/conversations/C1'), isEmpty);
    await tester.tap(find.text(a('assistant.chats.delete')));
    await tester.pumpAndSettle();
    expect(h.api.sent('DELETE /assistant/conversations/C1'), hasLength(1));
    expect(find.text(a('assistant.chats.empty')), findsOneWidget);
    await goBack(tester);
    expect(key('assistant-empty'), findsOneWidget);
  });

  testWidgets('shows more chats, and why they did not come', (tester) async {
    final h = AssistantHarness();
    await h.open(tester);
    h.api.fails('GET /assistant/conversations', 500, 'server_error', message: 'Oops.');
    await tester.tap(key('earlier-chats'));
    await tester.pumpAndSettle();
    expect(find.text('Oops.'), findsOneWidget);
    h.api.on(
      'GET /assistant/conversations',
      (request) => FakeApi.jsonResponse(
        request.url.queryParameters['cursor'] == null
            ? {
                'data': [chatJson()],
                'meta': {'next_cursor': 'next'},
              }
            : {
                'data': [chatJson(), chatJson(id: 'C2', title: 'Food')],
                'meta': {'next_cursor': null},
              },
      ),
    );
    await tester.tap(find.text(text('common.try_again')));
    await tester.pumpAndSettle();
    await tapVisible(tester, key('chats-more'));
    expect(key('chat-C1'), findsOneWidget);
    expect(key('chat-C2'), findsOneWidget);
    expect(key('chats-more'), findsNothing);
  });

  testWidgets('without a key there is nothing to write in', (tester) async {
    final h = AssistantHarness(
      available: false,
      agreed: false,
      widgets: const [
        {'key': 'ask_assistant', 'size': 'lg'},
        {'key': 'month_insight', 'size': 'lg'},
      ],
    );
    await h.open(tester);
    expect(find.text(c('claude.settings.unavailable')), findsOneWidget);
    await h.tab(tester, 'dashboard');
    expect(find.byType(ClaudeBox), findsNothing);
    expect(key('month-insight'), findsNothing);
    expect(h.api.sent('GET /assistant/insights'), isEmpty);
  });

  testWidgets('without the capability there is no entry', (tester) async {
    final h = AssistantHarness(isOffered: false);
    await h.pump(tester);
    expect(key('nav-assistant'), findsNothing);
  });

  testWidgets('shows money by the eye of the app', (tester) async {
    final h = AssistantHarness();
    await h.openEarlier(tester, [_asked, _card()]);
    expect(find.byType(BalanceToggleButton).hitTestable(), findsOneWidget);
  });
}
