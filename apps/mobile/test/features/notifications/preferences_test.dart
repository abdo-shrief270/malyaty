import 'dart:async';
import 'dart:convert';

import 'package:flutter_test/flutter_test.dart';
import 'package:malyaty/app/auth/confirm_email_screen.dart';
import 'package:malyaty/core/widgets/widgets.dart';
import 'package:malyaty/features/projects/projects_feature.dart' show isolate;
import 'package:material_ui/material_ui.dart';

import 'support.dart';

bool? ticked(WidgetTester tester, String key) => tester.widget<Checkbox>(byKey(key)).value;

bool switched(WidgetTester tester, String key) =>
    tester.widget<Switch>(find.descendant(of: byKey(key), matching: find.byType(Switch))).value;

const put = 'PUT /notification-preferences';

List<Object?> bodies(NoticesHarness app) => [for (final request in app.api.sent(put)) jsonDecode(request.body)];

void main() {
  for (final language in ['ar', 'en']) {
    for (final small in [true, false]) {
      testWidgets('everything is there, in $language${small ? ', on a small phone with large letters' : ''}', (
        tester,
      ) async {
        final app = NoticesHarness(language: language)..preferences['email'] = {'is_verified': false};
        await app.openChoices(tester, small: small);
        for (final words in [
          t('notifications.preferences.for_workspace', language: language, params: {'name': isolate('My account')}),
          t('notifications.preferences.unverified', language: language),
          t('notifications.preferences.what', language: language),
          'قبل موعدها',
          t('notifications.preferences.days.1', language: language),
          language == 'ar' ? 'بين 9 صباحًا و9 مساءً' : 'Between 9:00 in the morning and 9:00 in the evening',
          t('notifications.preferences.digests.monthly', language: language),
          'Chrome, Windows',
          t('notifications.devices.send', language: language),
        ]) {
          await scrollTo(tester, find.text(words).first);
        }
        expect(tester.takeException(), isNull);
      });
    }
  }

  testWidgets('is a row of the settings about the account, also for a viewer', (tester) async {
    final app = NoticesHarness(permissions: viewerRights);
    await app.pump(tester);
    await tapText(tester, t('shell.more'));
    await tapText(tester, t('notifications.title'));
    await tapKey(tester, 'push-dues');
    expect(app.preferences['groups'], contains(containsPair('push', false)));
    expect(ticked(tester, 'push-dues'), isFalse);
  });

  testWidgets('saves each change at once, and only what changed', (tester) async {
    final app = NoticesHarness();
    await app.openChoices(tester);
    await tapKey(tester, 'email-dues');
    await tapKey(tester, 'days-before');
    await tapKey(tester, 'days-3');
    await tapKey(tester, 'digest-monthly');
    expect(bodies(app), [
      {
        'groups': [
          {'key': 'dues', 'email': true},
        ],
      },
      {'days_before': 3},
      {
        'digests': {'monthly': true},
      },
    ]);
    expect(ticked(tester, 'email-dues'), isTrue);
    expect(switched(tester, 'digest-monthly'), isTrue);
    expect(inside('days-before', t('notifications.preferences.days.3')), findsOneWidget);
    // The day that was chosen already is no change.
    await tapKey(tester, 'days-before');
    await tapKey(tester, 'days-3');
    expect(app.sent(put), 3);
  });

  testWidgets('two fast changes do not undo each other, and go one after the other', (tester) async {
    final app = NoticesHarness();
    final first = Completer<void>();
    app.api.on(put, (request) async {
      if (app.sent(put) == 1) await first.future;
      return app.save(request);
    });
    await app.openChoices(tester);
    await tapKey(tester, 'push-dues');
    await tapKey(tester, 'email-dues');
    await tapKey(tester, 'push-scheduled_soon');
    // Changed back before the first answer.
    await tapKey(tester, 'push-dues');
    expect(app.sent(put), 1);
    first.complete();
    await tester.pumpAndSettle();
    expect(app.sent(put), 2);
    expect(bodies(app).last, {
      'groups': unorderedEquals([
        {'key': 'dues', 'email': true, 'push': true},
        {'key': 'scheduled_soon', 'push': false},
      ]),
    });
    expect(ticked(tester, 'push-dues'), isTrue);
    expect(ticked(tester, 'email-dues'), isTrue);
    expect(ticked(tester, 'push-scheduled_soon'), isFalse);
  });

  testWidgets('a refusal takes back only what it was about, and says why', (tester) async {
    final app = NoticesHarness();
    final first = Completer<void>();
    app.api.on(put, (request) async {
      if (app.sent(put) > 1) return app.save(request);
      await first.future;
      return FakeApi.error(403, 'impersonation_forbidden', 'ليس أثناء الدعم.');
    });
    await app.openChoices(tester);
    await tapKey(tester, 'push-dues');
    await tapKey(tester, 'email-dues');
    first.complete();
    await tester.pumpAndSettle();
    expect(ticked(tester, 'push-dues'), isTrue);
    expect(ticked(tester, 'email-dues'), isTrue);
    expect(find.text(t('notifications.preferences.not_saved', params: {'reason': 'ليس أثناء الدعم.'})), findsOneWidget);
  });

  testWidgets('without an answer it says so and asks what is saved now', (tester) async {
    final app = NoticesHarness();
    app.api.on(put, (request) {
      app.save(request);
      return FakeApi.error(504, '', '');
    });
    await app.openChoices(tester);
    await tapKey(tester, 'push-dues');
    expect(find.text(t('notifications.preferences.unsure')), findsOneWidget);
    // It was done.
    expect(ticked(tester, 'push-dues'), isFalse);
    expect(app.sent('GET /notification-preferences'), 2);
  });

  testWidgets('tells how it went after the page was left', (tester) async {
    final app = NoticesHarness();
    final answer = Completer<void>();
    app.api.on(put, (_) async {
      await answer.future;
      return FakeApi.error(422, 'validation_failed', 'غير صحيح');
    });
    await app.openChoices(tester);
    await tapKey(tester, 'push-dues');
    await goBack(tester);
    answer.complete();
    await tester.pumpAndSettle();
    expect(find.text(t('notifications.preferences.not_saved', params: {'reason': 'غير صحيح'})), findsOneWidget);
  });

  testWidgets('a change is never sent to another workspace', (tester) async {
    final app = NoticesHarness();
    final first = Completer<void>();
    app.api.on(put, (request) async {
      await first.future;
      return app.save(request);
    });
    await app.openChoices(tester);
    await tapKey(tester, 'push-dues');
    await tapKey(tester, 'email-dues');
    app.switchWorkspace('01WSSHOP');
    await tester.pumpAndSettle();
    first.complete();
    await tester.pumpAndSettle();
    expect(app.sent(put), 1);
    expect(app.api.sent(put).single.headers['X-Workspace-Id'], '01WSHOME');
  });

  testWidgets('an address that is not confirmed leads to confirming it', (tester) async {
    final app = NoticesHarness()..preferences['email'] = {'is_verified': false};
    await app.openChoices(tester);
    await tapText(tester, t('notifications.preferences.verify'));
    expect(find.byType(ConfirmEmailScreen), findsOneWidget);
    app.preferences['email'] = {'is_verified': true};
    Navigator.of(tester.element(find.byType(ConfirmEmailScreen))).pop();
    await tester.pumpAndSettle();
    expect(byKey('email-unconfirmed'), findsNothing);
  });

  testWidgets('without push on the server it speaks of no device', (tester) async {
    final app = NoticesHarness()
      ..fcm = null
      ..web = null;
    await app.openChoices(tester);
    expect(byKey('push-dues'), findsNothing);
    expect(byKey('email-dues'), findsOneWidget);
    expect(find.text(t('notifications.devices.title')), findsNothing);
  });

  testWidgets('loading, an error, and the last answer without a connection', (tester) async {
    final app = NoticesHarness()..api.fails('GET /notification-preferences', 500, 'server_error', message: 'عطل');
    await app.openChoices(tester, small: true);
    expect(find.text('عطل'), findsOneWidget);
    app.api.json('GET /notification-preferences', {'data': app.preferences});
    await tester.tap(find.text(t('common.try_again')));
    await tester.pumpAndSettle();
    await scrollTo(tester, byKey('push-dues'));
    app.api.offline = true;
    final list = find.byType(ListView).hitTestable();
    await tester.fling(list, const Offset(0, 3000), 5000);
    await tester.pumpAndSettle();
    await tester.fling(list, const Offset(0, 400), 2000);
    await tester.pumpAndSettle();
    expect(find.text(t('home.offline')), findsWidgets);
    await scrollTo(tester, byKey('push-dues'));
    expect(ticked(tester, 'push-dues'), isTrue);
  });

  group('devices', () {
    testWidgets('this phone stands first; a try goes to the one that was chosen', (tester) async {
      final app = NoticesHarness()..turnedOnBefore();
      await app.openChoices(tester);
      await scrollTo(tester, byKey('device-laptop'));
      expect(inside('device-phone', t('notifications.devices.this_phone')), findsOneWidget);
      expect(tester.getTopLeft(byKey('device-phone')).dy, lessThan(tester.getTopLeft(byKey('device-laptop')).dy));
      await tapKey(tester, 'try-phone');
      expect(app.sent('POST /push-devices/phone/test'), 1);
      expect(find.text(t('notifications.devices.sent_here')), findsOneWidget);
      await waitForMessage(tester);
      await tapKey(tester, 'try-laptop');
      expect(find.text(t('notifications.devices.sent')), findsOneWidget);
      await waitForMessage(tester);

      app.api.fails('POST /push-devices/laptop/test', 429, 'too_many_requests');
      await tapKey(tester, 'try-laptop');
      expect(find.text(t('notifications.devices.too_many')), findsOneWidget);
      await waitForMessage(tester);
      app.api.fails('POST /push-devices/laptop/test', 502, '');
      await tapKey(tester, 'try-laptop');
      expect(find.text(t('notifications.devices.sent_unsure')), findsOneWidget);
      await waitForMessage(tester);
      app.devices = [app.devices.first];
      app.api.fails('POST /push-devices/laptop/test', 404, 'not_found');
      await tapKey(tester, 'try-laptop');
      expect(find.text(t('notifications.devices.gone')), findsOneWidget);
      expect(byKey('device-laptop'), findsNothing);
    });

    testWidgets('the buttons of each device say which one', (tester) async {
      final app = NoticesHarness();
      await app.openChoices(tester);
      await scrollTo(tester, byKey('remove-laptop'));
      final semantics = tester.ensureSemantics();
      expect(
        find.bySemanticsLabel(
          t(
            'notifications.devices.of',
            params: {'action': t('notifications.devices.remove'), 'name': 'Chrome, Windows'},
          ),
        ),
        findsOneWidget,
      );
      semantics.dispose();
    });

    testWidgets('removes another device after a question, also when it is gone already', (tester) async {
      final app = NoticesHarness()
        ..turnedOnBefore()
        ..api.fails('DELETE /push-devices/laptop', 404, 'not_found');
      await app.openChoices(tester);
      await tapKey(tester, 'remove-laptop');
      await tester.tap(find.text(t('common.cancel')));
      await tester.pumpAndSettle();
      expect(app.sent('DELETE /push-devices/laptop'), 0);
      await tapKey(tester, 'remove-laptop');
      app.devices = [app.devices.first];
      await tester.tap(find.widgetWithText(AppButton, t('notifications.devices.remove')).last);
      await tester.pumpAndSettle();
      expect(byKey('device-laptop'), findsNothing);
      expect(find.text(t('notifications.devices.removed')), findsOneWidget);
      expect(app.push.log, isNot(contains('delete')));
    });

    testWidgets('removing this phone deletes its address, and the phone offers reminders again', (tester) async {
      final app = NoticesHarness()..turnedOnBefore();
      await app.openChoices(tester);
      await tapKey(tester, 'remove-phone');
      await tester.tap(find.widgetWithText(AppButton, t('notifications.devices.remove')).last);
      await tester.pumpAndSettle();
      expect(app.sent('DELETE /push-devices/phone'), 1);
      expect(app.push.log.last, 'delete');
      expect(byKey('device-phone'), findsNothing);
      await scrollTo(tester, byKey('push-offer'));
      // It stays so when the app comes back.
      final told = app.sent('POST /push-devices');
      await background(tester);
      await foreground(tester);
      expect(app.sent('POST /push-devices'), told);
    });

    testWidgets('when the answer to removing is lost, this phone stays on', (tester) async {
      final app = NoticesHarness()
        ..turnedOnBefore()
        ..api.fails('DELETE /push-devices/phone', 502, '');
      await app.openChoices(tester);
      await tapKey(tester, 'remove-phone');
      await tester.tap(find.widgetWithText(AppButton, t('notifications.devices.remove')).last);
      await tester.pumpAndSettle();
      expect(find.text(t('notifications.devices.remove_unsure')), findsOneWidget);
      expect(app.push.log, isNot(contains('delete')));
      expect(byKey('device-phone'), findsOneWidget);
    });

    testWidgets('no device yet', (tester) async {
      final app = NoticesHarness()..devices = [];
      await app.openChoices(tester, small: true);
      await scrollTo(tester, find.text(t('notifications.devices.none')));
    });
  });
}
