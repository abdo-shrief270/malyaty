import 'dart:async';

import 'package:flutter/foundation.dart' show debugPrint;
import 'package:flutter/services.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:malyaty/features/calendar/calendar_feature.dart';
import 'package:malyaty/features/calendar/presentation/phone_feed_screen.dart';
import 'package:material_ui/material_ui.dart' show BackButton, SelectableText, Switch;

import '../forecast/support.dart';

const route = 'POST /calendar-feeds';
const secret = PlannedHarness.feedSecret;

/// The addresses for the calendar on a phone.
void main() {
  /// What was copied, and what was handed to the calendar app.
  late List<String> copied;
  late List<String> followed;
  var opens = true;

  setUp(() {
    copied = [];
    followed = [];
    opens = true;
    final messenger = TestDefaultBinaryMessengerBinding.instance.defaultBinaryMessenger
      ..setMockMethodCallHandler(const MethodChannel('app/device'), (call) async {
        if (call.method == 'openCalendar') {
          followed.add(call.arguments as String);
          return opens;
        }
        return null;
      });
    messenger.setMockMethodCallHandler(SystemChannels.platform, (call) async {
      if (call.method == 'Clipboard.setData') copied.add((call.arguments as Map)['text'] as String);
      return null;
    });
  });

  Future<PlannedHarness> open(
    WidgetTester tester, {
    String language = 'ar',
    List<String> permissions = aheadRights,
    bool withOne = false,
  }) async {
    final h = PlannedHarness(language: language, permissions: permissions);
    if (withOne) {
      h
        ..feeds = [PlannedHarness.feedJson('old')]
        ..knowsFeed('old');
    }
    await h.start(tester, openPhoneFeeds);
    return h;
  }

  for (final language in ['ar', 'en']) {
    testWidgets('one is made without amounts, shown once, opened and copied ($language)', (tester) async {
      final h = PlannedHarness(language: language);
      await h.start(tester, openCalendar);
      await tapKey(tester, 'to-phone');
      expect(byKey('no-feeds'), findsOneWidget);
      expect(fieldValue(tester, 'feed-name').text, h.s('app.name'));
      await tapKey(tester, 'feed-dues');
      await tapKey(tester, 'feed-make');
      expect(h.api.lastBody(route), {
        'name': h.s('app.name'),
        'include': ['in', 'out'],
        'shows_amounts': false,
      });
      await scrollTo(tester, byKey('feed-address'));
      final address = tester.widget<SelectableText>(byKey('feed-address')).data!;
      expect(address, contains(secret));
      await tapKey(tester, 'feed-open');
      expect(followed.single, address.replaceFirst('https', 'webcal'));
      await tapKey(tester, 'feed-copy');
      expect(copied, [address]);
      await waitForMessage(tester);
      await tapKey(tester, 'feed-done');
      expect(byKey('feed-address'), findsNothing);
      // It is in the list, without its address.
      await scrollTo(tester, byKey('feed-row-feed1'));
      expect(find.textContaining(secret, findRichText: true), findsNothing);
      expect(tester.takeException(), isNull);
    });
  }

  testWidgets('the address is nowhere on the phone, not while it is shown and not after', (tester) async {
    final said = <String>[];
    final before = debugPrint;
    debugPrint = (message, {wrapWidth}) => said.add('$message');
    final h = await open(tester);
    await tapKey(tester, 'feed-make');
    expect(byKey('feed-address'), findsOneWidget);
    expect(h.kept, isNot(contains(secret)));
    expect('${h.secure.values}', isNot(contains(secret)));
    await goBack(tester);
    unawaited(openPhoneFeeds(tester.element(byKey('safe-label'))));
    await tester.pumpAndSettle();
    expect(byKey('feed-address'), findsNothing);
    expect(h.kept, isNot(contains(secret)));
    debugPrint = before;
    expect(said.where((line) => line.contains(secret)), isEmpty);
  });

  testWidgets('when no calendar app opens, it says what to do', (tester) async {
    await open(tester);
    opens = false;
    await tapKey(tester, 'feed-make');
    await tapKey(tester, 'feed-open');
    expect(find.text(t('calendar.phone.ready.not_opened')), findsOneWidget);
  });

  testWidgets('what is missing is said at its field, and no more once it is there', (tester) async {
    final h = await open(tester);
    await fill(tester, 'feed-name', ' ');
    for (final part in ['in', 'out', 'dues']) {
      await tapKey(tester, 'feed-$part');
    }
    await tapKey(tester, 'feed-make');
    expect(h.api.sent(route), isEmpty);
    await scrollTo(tester, find.text(t('calendar.phone.missing_name')));
    await scrollTo(tester, find.text(t('calendar.phone.missing_include')));
    await tapKey(tester, 'feed-out');
    expect(find.text(t('calendar.phone.missing_include')), findsNothing);
    expect(find.text(t('calendar.phone.missing_name')), findsOneWidget);
    await fill(tester, 'feed-name', 'هاتفي');
    expect(find.text(t('calendar.phone.missing_name')), findsNothing);
    await tapKey(tester, 'feed-amounts');
    await tapKey(tester, 'feed-make');
    expect(h.api.lastBody(route), {
      'name': 'هاتفي',
      'include': ['out'],
      'shows_amounts': true,
    });
  });

  testWidgets('ten are enough: the refusal is under the thumb, and what is typed stays', (tester) async {
    final h = await open(tester);
    h.api.fails(route, 409, 'feed_limit_reached', message: 'لديك عشرة روابط.');
    await fill(tester, 'feed-name', 'هاتفي');
    await tapKey(tester, 'feed-make');
    expect(find.text('لديك عشرة روابط.').hitTestable(), findsOneWidget);
    expect(fieldValue(tester, 'feed-name').text, 'هاتفي');
    expect(byKey('feed-lost'), findsNothing);
  });

  group('a lost answer', () {
    testWidgets('says that the address may exist, asks for the list, and stays said', (tester) async {
      final h = await open(tester);
      h.losesTheAnswer(route);
      await fill(tester, 'feed-name', 'هاتفي');
      await tapKey(tester, 'feed-make');
      await scrollTo(tester, byKey('feed-lost'));
      expect(byKey('feed-address'), findsNothing);
      await scrollTo(tester, byKey('feed-row-feed1'));
      // Another try that is refused does not take the warning away.
      h.api.fails(route, 429, 'rate_limited');
      await tapKey(tester, 'feed-make');
      await scrollTo(tester, byKey('feed-lost'));
      h.answersAgain(route);
      await tapKey(tester, 'feed-make');
      expect(byKey('feed-lost'), findsNothing);
      expect(byKey('feed-address'), findsOneWidget);
    });

    testWidgets('an answer without an address counts as one', (tester) async {
      final h = await open(tester);
      h.api.json(route, {'data': PlannedHarness.feedJson('odd'), 'meta': <String, Object>{}}, status: 201);
      await tapKey(tester, 'feed-make');
      await scrollTo(tester, byKey('feed-lost'));
    });
  });

  group('leaving', () {
    testWidgets('with something changed asks', (tester) async {
      await open(tester);
      await tapKey(tester, 'feed-amounts');
      await goBack(tester);
      expect(find.text(t('leave.unsaved')), findsOneWidget);
    });

    testWidgets('while it is made says what it costs, and then what became of it', (tester) async {
      final h = await open(tester);
      final answer = Completer<http.Response>();
      h.api.on(route, (request) => answer.future);
      await scrollTo(tester, byKey('feed-make'));
      await tester.tap(byKey('feed-make'));
      await tester.pump();
      await tester.tap(find.byType(BackButton).hitTestable());
      await tester.pump(const Duration(seconds: 1));
      expect(find.text(t('calendar.phone.leaving')), findsOneWidget);
      await tester.tap(find.text(t('leave.go')));
      await tester.pump(const Duration(seconds: 1));
      answer.complete(
        FakeApi.jsonResponse({
          'data': PlannedHarness.feedJson('late'),
          'meta': {'url': 'https://api.example.com/$secret.ics'},
        }, 201),
      );
      await tester.pumpAndSettle();
      expect(find.textContaining(secret), findsNothing);
      expect(find.text(t('calendar.phone.left', params: {'name': '\u2068${t('app.name')}\u2069'})), findsOneWidget);
    });
  });

  group('switching one off', () {
    Future<void> end(WidgetTester tester) async {
      await tapKey(tester, 'feed-end-old');
      expect(find.text(t('calendar.phone.revoke_text')), findsOneWidget);
      await tapText(tester, t('calendar.phone.revoke'));
    }

    testWidgets('asks first, and it is gone', (tester) async {
      final h = await open(tester, withOne: true);
      await end(tester);
      expect(h.api.sent('DELETE /calendar-feeds/old'), hasLength(1));
      expect(byKey('feed-row-old'), findsNothing);
      expect(find.text(t('calendar.phone.revoked')), findsOneWidget);
    });

    testWidgets('one that is gone already is done', (tester) async {
      final h = await open(tester, withOne: true);
      h.feeds = [];
      await end(tester);
      expect(find.text(t('calendar.phone.revoked')), findsOneWidget);
      expect(byKey('feed-row-old'), findsNothing);
    });

    testWidgets('with a lost answer looks whether it is gone', (tester) async {
      final h = await open(tester, withOne: true);
      h.api.on('DELETE /calendar-feeds/old', (_) {
        h.feeds = [];
        return FakeApi.error(504, 'server_error', 'No.');
      });
      await end(tester);
      expect(find.text(t('calendar.phone.revoked')), findsOneWidget);
    });

    testWidgets('that did not happen says so, and it can be tried again', (tester) async {
      final h = await open(tester, withOne: true);
      h.api.fails('DELETE /calendar-feeds/old', 500, 'server_error');
      await end(tester);
      expect(find.text(t('calendar.phone.revoked')), findsNothing);
      await waitForMessage(tester);
      h.knowsFeed('old');
      await end(tester);
      expect(byKey('feed-row-old'), findsNothing);
    });

    testWidgets('the one whose address is shown takes the address away', (tester) async {
      await open(tester);
      await tapKey(tester, 'feed-make');
      await tapKey(tester, 'feed-end-feed1');
      await tapText(tester, t('calendar.phone.revoke'));
      expect(byKey('feed-address'), findsNothing);
    });
  });

  testWidgets('who may only look can switch theirs off, and make none', (tester) async {
    await open(tester, permissions: aheadViewerRights, withOne: true);
    expect(byKey('feed-make'), findsNothing);
    expect(find.byType(Switch), findsNothing);
    await scrollTo(tester, byKey('feed-end-old'));
  });

  testWidgets('without a connection it never says that there are none', (tester) async {
    final h = PlannedHarness();
    await h.pump(tester, small: true);
    h.api.offline = true;
    unawaited(openPhoneFeeds(tester.element(byKey('safe-label'))));
    await tester.pumpAndSettle();
    expect(byKey('no-feeds'), findsNothing);
    await scrollTo(tester, find.text(t('common.try_again')).last);
  });

  testWidgets('another workspace closes the page with its address', (tester) async {
    final h = await open(tester);
    await tapKey(tester, 'feed-make');
    h.switchWorkspace('01WSSHOP');
    await tester.pumpAndSettle();
    expect(byKey('feed-address'), findsNothing);
  });
}
