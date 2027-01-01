import 'dart:async';

import 'package:flutter/services.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:malyaty/app/app_navigator.dart';
import 'package:malyaty/app/locale_controller.dart';
import 'package:malyaty/core/push/firebase_push_service.dart';
import 'package:malyaty/core/push/push_service.dart';
import 'package:malyaty/core/session/session_providers.dart';
import 'package:malyaty/features/invoicing/presentation/invoice_screen.dart';
import 'package:malyaty/features/notifications/presentation/notifications_screen.dart';
import 'package:malyaty/features/transactions/presentation/entry_form_screen.dart' show addTemplate;
import 'package:material_ui/material_ui.dart';

import '../../support/fixtures.dart';
import 'support.dart';

const invoice = PushMessage(id: 'n5', workspaceId: '01WSHOME', kind: 'invoice', targetId: 'inv-11');
const inShop = PushMessage(id: 'n5', workspaceId: '01WSSHOP', kind: 'invoice', targetId: 'inv-11');
const register = 'POST /push-devices';

Future<void> leaveAndReturn(WidgetTester tester) async {
  await background(tester);
  await foreground(tester);
}

void main() {
  group('offered', () {
    testWidgets('only when it is set up for this kind of phone; until then nothing is started', (tester) async {
      for (final config in [
        null,
        {...fcmJson, 'android_app_id': null},
      ]) {
        final app = NoticesHarness()..fcm = config;
        await app.openNotices(tester);
        expect(byKey('push-offer'), findsNothing);
        expect(app.push.log, isEmpty);
        await tester.pumpWidget(const SizedBox());
      }
    });

    testWidgets('nothing is started and nobody is asked before a tap', (tester) async {
      final app = NoticesHarness();
      await app.openNotices(tester, small: true);
      expect(byKey('push-offer'), findsOneWidget);
      expect(app.push.log, isEmpty);
      expect(app.sent(register), 0);
    });

    testWidgets('after the tap the phone asks, and the API gets the address with the language', (tester) async {
      final app = NoticesHarness();
      await app.openNotices(tester);
      await tapKey(tester, 'push-turn-on');
      expect(app.push.log, ['start', 'ask', 'channel ${t('notifications.channel')}', 'address']);
      expect(app.push.options!.toJson(), {
        'project_id': 'a-project',
        'sender_id': '123456',
        'api_key': 'a-key',
        'app_id': '1:123456:android:abc',
      });
      expect(app.api.lastBody(register), {'kind': 'fcm', 'token': 'address-1', 'language': 'ar'});
      expect(app.api.sent(register).single.headers.containsKey('X-Workspace-Id'), isFalse);
      expect(byKey('push-offer'), findsNothing);
      expect(find.text(t('notifications.push.on')), findsOneWidget);
      // The address is nowhere on the phone.
      expect(app.kept, isNot(contains('address-1')));
    });

    testWidgets('refused: it leads to the settings of the phone, and is on when they allow it', (tester) async {
      final app = NoticesHarness()..push.answer = PushPermission.refused;
      await app.openNotices(tester, small: true);
      await tapKey(tester, 'push-turn-on');
      expect(byKey('push-refused'), findsOneWidget);
      expect(app.sent(register), 0);
      await tapText(tester, t('notifications.push.phone_settings'));
      expect(app.push.log.last, 'settings');
      // Back without allowing it.
      await leaveAndReturn(tester);
      expect(byKey('push-refused'), findsOneWidget);
      app.push.now = PushPermission.given;
      await leaveAndReturn(tester);
      expect(byKey('push-refused'), findsNothing);
      expect(app.sent(register), 1);
    });

    testWidgets('what fails turns nothing on', (tester) async {
      final app = NoticesHarness()..push.offline = true;
      await app.openNotices(tester);
      await tapKey(tester, 'push-turn-on');
      expect(find.text(t('notifications.push.failed')), findsOneWidget);
      expect(byKey('push-offer'), findsOneWidget);
      await waitForMessage(tester);

      app.push.offline = false;
      app.api.fails(register, 409, 'push_unavailable');
      await tapKey(tester, 'push-turn-on');
      expect(find.text(t('notifications.push.unavailable')), findsOneWidget);
      expect(byKey('push-offer'), findsOneWidget);
      // The address nobody uses is gone again.
      expect(app.push.log.last, 'delete');
      await leaveAndReturn(tester);
      expect(app.sent(register), 1);
    });
  });

  group('the address', () {
    testWidgets('is told when it changes and in another language, and not again at the next start', (tester) async {
      final before = NoticesHarness()..turnedOnBefore();
      await before.pump(tester);
      expect(before.sent(register), 1);
      expect(before.push.log, isNot(contains('ask')));
      await leaveAndReturn(tester);
      expect(before.sent(register), 1);
      expect(before.sent('GET /push-devices'), 0);
      expect(before.kept, isNot(contains('address-1')));

      final app = NoticesHarness()
        ..turnedOnBefore()
        ..prefs.values.addAll(before.prefs.values);
      await tester.pumpWidget(const SizedBox());
      await app.pump(tester);
      await leaveAndReturn(tester);
      expect(app.sent(register), 0);
      expect(app.sent('GET /push-devices'), 1);

      app.push.renews('address-2');
      await tester.pumpAndSettle();
      expect(app.api.lastBody(register)['token'], 'address-2');
      expect(app.sent(register), 1);

      app.container.read(localeProvider.notifier).set(const Locale('en'));
      await tester.pumpAndSettle();
      expect(app.api.lastBody(register)['language'], 'en');
      expect(app.push.log, contains('channel Reminders'));
      expect(app.sent(register), 2);
    });

    testWidgets('removed on another device does not come back by itself, and can be turned on again', (tester) async {
      final before = NoticesHarness()..turnedOnBefore();
      await before.pump(tester);
      for (final language in ['ar', 'en']) {
        final app = NoticesHarness(language: language)
          ..turnedOnBefore()
          ..prefs.values['push.phone'] = before.prefs.values['push.phone']!
          ..devices = [deviceJson('laptop', 'Chrome, Windows', kind: 'web')];
        await tester.pumpWidget(const SizedBox());
        await app.openNotices(tester);
        expect(app.sent(register), 0);
        expect(app.push.log.last, 'delete');
        expect(byKey('push-offer'), findsOneWidget);
        await tapKey(tester, 'push-turn-on');
        expect(app.sent(register), 1);
        expect(byKey('push-offer'), findsNothing);
      }
    });

    testWidgets('removed on another device while the app is open: the settings offer it again', (tester) async {
      final app = NoticesHarness()..turnedOnBefore();
      await app.pump(tester);
      app.devices = [deviceJson('laptop', 'Chrome, Windows', kind: 'web')];
      await app.openChoicesAgain(tester);
      await scrollTo(tester, byKey('push-offer'));
      expect(byKey('push-offer'), findsOneWidget);
      await leaveAndReturn(tester);
      expect(app.sent(register), 1);
    });

    testWidgets('when the API could not be told, the next look at the app tries again', (tester) async {
      final app = NoticesHarness()..turnedOnBefore();
      app.api.fails(register, 502, '');
      await app.pump(tester);
      expect(app.sent(register), 1);
      app.api.on(register, (_) => FakeApi.jsonResponse({'data': app.devices.first}));
      await leaveAndReturn(tester);
      expect(app.sent(register), 2);
      await leaveAndReturn(tester);
      expect(app.sent(register), 2);
    });

    testWidgets('is deleted when the session ends, with what the phone still shows', (tester) async {
      final app = NoticesHarness()..turnedOnBefore();
      await app.pump(tester);
      unawaited(app.container.read(sessionProvider.notifier).signOut());
      await tester.pumpAndSettle();
      expect(app.push.log, containsAllInOrder(['address', 'clear', 'delete']));
      // And the next one who signs in is told of, as the phone still wants reminders.
      app.api.json(
        'POST /auth/token',
        authResultJson(
          token: 'other',
          user: userJson(id: '01OTHER'),
        ),
      );
      app.push.token = 'address-2';
      await app.container.read(sessionProvider.notifier).signIn(email: 'a@b.c', password: 'secret');
      await tester.pumpAndSettle();
      expect(app.sent(register), 2);
      expect(app.api.sent(register).last.headers['Authorization'], 'Bearer other');
      expect(app.api.lastBody(register)['token'], 'address-2');
    });

    testWidgets('without a connection it is deleted later, also by the next start', (tester) async {
      final app = NoticesHarness()..turnedOnBefore();
      await app.pump(tester);
      app.push.offline = true;
      unawaited(app.container.read(sessionProvider.notifier).signOut());
      await tester.pumpAndSettle();
      expect(app.push.log, isNot(contains('delete')));
      app.push.offline = false;
      await leaveAndReturn(tester);
      expect(app.push.log.last, 'delete');

      final next = NoticesHarness()
        ..prefs.values['push.phone'] = pushIsOn
        ..secure.values.clear();
      await tester.pumpWidget(const SizedBox());
      await next.pump(tester);
      expect(next.push.log, ['clear', 'start', 'delete']);
    });

    testWidgets('one that comes after signing out is not told to anybody, and deleted', (tester) async {
      final app = NoticesHarness()
        ..turnedOnBefore()
        ..push.holdAddress = Completer<void>();
      await app.pump(tester);
      unawaited(app.container.read(sessionProvider.notifier).signOut());
      await tester.pumpAndSettle();
      app.push.holdAddress!.complete();
      await tester.pumpAndSettle();
      expect(app.sent(register), 0);
      expect(app.push.log.last, 'delete');
    });

    testWidgets('a phone that took the permission back says so', (tester) async {
      final app = NoticesHarness()
        ..turnedOnBefore()
        ..push.now = PushPermission.refused;
      await app.openNotices(tester);
      expect(byKey('push-refused'), findsOneWidget);
    });

    testWidgets('when the server has no push any more, the address goes and the next start starts nothing', (
      tester,
    ) async {
      final app = NoticesHarness()
        ..turnedOnBefore()
        ..fcm = null;
      await app.pump(tester);
      expect(app.push.log.last, 'delete');
      expect(app.sent(register), 0);
      final next = NoticesHarness()
        ..prefs.values.addAll(app.prefs.values)
        ..fcm = null;
      await tester.pumpWidget(const SizedBox());
      await next.pump(tester);
      expect(next.push.log, isEmpty);
    });
  });

  group('a tap', () {
    testWidgets('opens what it is about, marks it as read and refreshes the bell', (tester) async {
      final app = NoticesHarness()..turnedOnBefore();
      await app.pump(tester);
      await background(tester);
      app.push.tap(invoice);
      await foreground(tester);
      expect(find.byType(InvoiceScreen), findsOneWidget);
      expect(app.sent('POST /notifications/n5/read'), 1);
      await goBack(tester);
      expect(count(1), findsOneWidget);
    });

    testWidgets('that started the app opens it too, once', (tester) async {
      final app = NoticesHarness()
        ..turnedOnBefore()
        ..push.first = invoice;
      await app.pump(tester);
      expect(find.byType(InvoiceScreen), findsOneWidget);
      await goBack(tester);
      await leaveAndReturn(tester);
      expect(find.byType(InvoiceScreen), findsNothing);
    });

    testWidgets('waits behind the lock', (tester) async {
      final app = NoticesHarness()
        ..turnedOnBefore()
        ..lockWith('1234')
        ..push.first = invoice;
      await app.pump(tester);
      expect(find.byType(InvoiceScreen), findsNothing);
      expect(app.sent('POST /notifications/n5/read'), 0);
      await enterPin(tester, '1234');
      expect(find.byType(InvoiceScreen), findsOneWidget);
      await goBack(tester);

      // Again after the app was away for longer than the lock allows.
      await background(tester);
      app.now = app.now.add(const Duration(minutes: 5));
      app.push.tap(invoice);
      await foreground(tester);
      expect(find.byType(InvoiceScreen), findsNothing);
      await enterPin(tester, '1234');
      expect(find.byType(InvoiceScreen), findsOneWidget);
    });

    testWidgets('is forgotten when nobody is signed in: the next one did not tap on it', (tester) async {
      final app = NoticesHarness()
        ..prefs.values['push.phone'] = pushIsOn
        ..push.now = PushPermission.given
        ..push.first = invoice
        ..secure.values.clear();
      await app.pump(tester);
      app.api.json('POST /auth/token', authResultJson());
      await app.container.read(sessionProvider.notifier).signIn(email: 'a@b.c', password: 'secret');
      await tester.pumpAndSettle();
      expect(find.byType(InvoiceScreen), findsNothing);
      expect(bell, findsOneWidget);
    });

    testWidgets('from another workspace goes there first', (tester) async {
      final app = NoticesHarness()..turnedOnBefore();
      await app.pump(tester);
      app.push.tap(inShop);
      await tester.pumpAndSettle();
      expect(find.byType(InvoiceScreen), findsOneWidget);
      expect(app.container.read(currentWorkspaceIdProvider), '01WSSHOP');
      expect(app.api.sent('POST /notifications/n5/read').single.headers['X-Workspace-Id'], '01WSSHOP');
      expect(app.api.sent('GET /invoices/inv-11').single.headers['X-Workspace-Id'], '01WSSHOP');
    });

    testWidgets('asks before it closes what is open, as something may be typed there', (tester) async {
      final app = NoticesHarness()..turnedOnBefore();
      await app.pump(tester, small: true);
      unawaited(addTemplate(app.container.read(appNavigatorProvider).currentContext!));
      await tester.pumpAndSettle();
      app.push.tap(inShop);
      await tester.pumpAndSettle();
      expect(app.container.read(currentWorkspaceIdProvider), '01WSHOME');
      await tester.tap(find.text(t('leave.stay')));
      await tester.pumpAndSettle();
      expect(app.container.read(currentWorkspaceIdProvider), '01WSHOME');
      expect(find.byType(InvoiceScreen), findsNothing);
      expect(app.sent('POST /notifications/n5/read'), 0);

      app.push.tap(inShop);
      await tester.pumpAndSettle();
      await tester.tap(find.text(t('notifications.other_workspace.go')));
      await tester.pumpAndSettle();
      expect(find.byType(InvoiceScreen), findsOneWidget);
      await goBack(tester);
      expect(bell, findsOneWidget);
    });

    testWidgets('from a workspace the phone has not heard of looks for it, and says when it is not there', (
      tester,
    ) async {
      final app = NoticesHarness()..turnedOnBefore();
      await app.pump(tester);
      const message = PushMessage(id: 'n5', workspaceId: '01WSNEW', kind: 'invoice', targetId: 'inv-11');
      app.push.tap(message);
      await tester.pumpAndSettle();
      expect(find.text(t('notifications.not_member')), findsOneWidget);
      expect(find.byType(InvoiceScreen), findsNothing);
      app.api.json('GET /me/workspaces', {
        'data': [workspaceJson(), workspaceJson(id: '01WSNEW', name: 'New')],
      });
      app.push.tap(message);
      await tester.pumpAndSettle();
      expect(find.byType(InvoiceScreen), findsOneWidget);
    });

    testWidgets('on a limit opens the budgets, and the list while there is no screen for them', (tester) async {
      const message = PushMessage(id: 'n5', workspaceId: '01WSHOME', kind: 'budget_month', targetId: '2026-12');
      for (final hasScreen in [false, true]) {
        final app = NoticesHarness(budgets: hasScreen)..turnedOnBefore();
        await app.pump(tester);
        app.push.tap(message);
        await tester.pumpAndSettle();
        expect(find.text('the budgets'), hasScreen ? findsOneWidget : findsNothing);
        expect(find.byType(NotificationsScreen), hasScreen ? findsNothing : findsOneWidget);
        expect(app.sent('POST /notifications/n5/read'), 1);
        await tester.pumpWidget(const SizedBox());
      }
    });

    testWidgets('with nothing to open, or a kind it does not know, shows the list', (tester) async {
      final app = NoticesHarness()..turnedOnBefore();
      await app.pump(tester);
      for (final message in [
        const PushMessage(),
        const PushMessage(id: 'n5', workspaceId: '01WSHOME', kind: 'rocket', targetId: 'x'),
      ]) {
        app.push.tap(message);
        await tester.pumpAndSettle();
        expect(find.byType(NotificationsScreen), findsOneWidget);
        await goBack(tester);
      }
    });
  });

  testWidgets('a push while the app is open refreshes the bell and the list, and shows nothing else', (tester) async {
    final app = NoticesHarness()..turnedOnBefore();
    await app.openNotices(tester);
    final asked = app.sent('GET /notifications/summary');
    app.notices = [noticeJson('n7', 'جديد'), ...app.notices];
    app.push
      ..comes(const PushMessage(id: 'n7', workspaceId: '01WSHOME'))
      ..comes(const PushMessage(id: 'n8', workspaceId: '01WSHOME'))
      ..comes(const PushMessage(id: 'n9', workspaceId: '01WSSHOP'));
    await tester.pump(const Duration(seconds: 1));
    await tester.pumpAndSettle();
    expect(app.sent('GET /notifications/summary'), asked + 1);
    expect(byKey('notification-n7'), findsOneWidget);
    expect(find.byType(SnackBar), findsNothing);
    await goBack(tester);
    expect(count(3), findsOneWidget);
  });

  test('what comes with a push is taken only when it looks like an id', () {
    final message = PushMessage.fromData({
      'id': '01ARZ3NDEKTSV4RRFFQ69G5FAV',
      'workspace_id': '../me',
      'kind': 'due',
      'target_id': 'x/../../me?y=',
    });
    expect(message.id, '01ARZ3NDEKTSV4RRFFQ69G5FAV');
    expect(message.workspaceId, isNull);
    expect(message.kind, 'due');
    expect(message.targetId, isNull);
  });

  test('the phone is asked by the names MainActivity.kt and AppDelegate.swift know', () async {
    TestWidgetsFlutterBinding.ensureInitialized();
    const channel = MethodChannel('app/device');
    final messenger = TestDefaultBinaryMessengerBinding.instance.defaultBinaryMessenger;
    final calls = <(String, Object?)>[];
    messenger.setMockMethodCallHandler(channel, (call) async {
      calls.add((call.method, call.arguments));
      return call.method == 'openNotificationSettings' ? true : null;
    });
    final push = FirebasePushService();
    expect(await push.openPhoneSettings(), isTrue);
    await push.nameChannel('Reminders');
    await push.clearShown();
    expect(calls, [
      ('openNotificationSettings', null),
      ('nameNotificationChannel', 'Reminders'),
      ('clearNotifications', null),
    ]);
    messenger.setMockMethodCallHandler(channel, null);
    expect(await push.openPhoneSettings(), isFalse);
    await push.nameChannel('Reminders');
  });
}
