import 'package:flutter/services.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:malyaty/core/session/session_providers.dart';
import 'package:material_ui/material_ui.dart';

import '../support/harness.dart';

void main() {
  final lockScreen = find.byKey(const Key('lock-screen'));

  for (final language in ['ar', 'en']) {
    testWidgets('cold start: locked, wrong PIN, right PIN ($language)', (tester) async {
      final h = Harness(language: language)..lockWith('1234');
      await h.pump(tester, small: true);
      expect(lockScreen, findsOneWidget);
      // The keypad reads 1 2 3 from the left in both languages.
      expect(
        tester.getCenter(find.byKey(const Key('pin-1'))).dx,
        lessThan(tester.getCenter(find.byKey(const Key('pin-3'))).dx),
      );

      await enterPin(tester, '9999');
      expect(find.text(text('lock.wrong_pin', language: language, params: {'count': 4})), findsOneWidget);
      await enterPin(tester, '1234');
      expect(lockScreen, findsNothing);
      expect(find.byKey(const Key('workspace-switcher')), findsOneWidget);
    });

    testWidgets('the settings turn the lock on with a PIN typed twice ($language)', (tester) async {
      final h = Harness(language: language);
      await h.pump(tester, small: true);
      await tester.tap(find.byKey(const ValueKey('nav-\u0000more')));
      await tester.pumpAndSettle();
      await tapVisible(tester, find.byKey(const Key('more-lock')));
      await tapVisible(tester, find.byKey(const Key('lock-turn-on')));
      await enterPin(tester, '1234');
      await enterPin(tester, '1234');
      expect(h.container.read(appLockProvider).enabled, isTrue);
      expect(lockScreen, findsNothing);
      await scrollTo(tester, find.byKey(const Key('lock-turn-off')));

      // A longer time makes the lock weaker: only with the PIN.
      await tapVisible(tester, find.byKey(const ValueKey('lock-timeout-300')));
      await enterPin(tester, '9999');
      expect(h.container.read(appLockProvider).timeoutSeconds, 60);
      await tapVisible(tester, find.byKey(const ValueKey('lock-timeout-300')));
      await enterPin(tester, '1234');
      expect(h.container.read(appLockProvider).timeoutSeconds, 300);
      await tapVisible(tester, find.byKey(const ValueKey('lock-timeout-0')));
      expect(h.container.read(appLockProvider).timeoutSeconds, 0);
    });

    testWidgets('biometrics are asked about, never switched on alone ($language)', (tester) async {
      final h = Harness(language: language);
      h.biometrics.available = true;
      await h.pump(tester, small: true);
      await tester.tap(find.byKey(const ValueKey('nav-\u0000more')));
      await tester.pumpAndSettle();
      await tapVisible(tester, find.byKey(const Key('more-lock')));
      await tapVisible(tester, find.byKey(const Key('lock-turn-on')));
      await enterPin(tester, '1234');
      await enterPin(tester, '1234');
      expect(find.text(text('lock.biometric_offer', language: language)), findsOneWidget);
      await tester.tap(find.text(text('lock.biometric_decline', language: language)));
      await tester.pumpAndSettle();
      expect(h.container.read(appLockProvider).enabled, isTrue);
      expect(h.container.read(appLockProvider).biometricEnabled, isFalse);

      final toggle = find.descendant(of: find.byKey(const Key('lock-biometric')), matching: find.byType(Switch));
      await tapVisible(tester, toggle);
      await enterPin(tester, '0000');
      expect(h.container.read(appLockProvider).biometricEnabled, isFalse);
      await tapVisible(tester, toggle);
      await enterPin(tester, '1234');
      expect(h.container.read(appLockProvider).biometricEnabled, isTrue);
      await tapVisible(tester, toggle);
      expect(h.container.read(appLockProvider).biometricEnabled, isFalse, reason: 'switching off asks nothing');
    });
  }

  testWidgets('comes back locked after the time in the background, covered while away', (tester) async {
    final h = Harness()..lockWith('1234');
    await h.pump(tester);
    await enterPin(tester, '1234');

    tester.binding.handleAppLifecycleStateChanged(AppLifecycleState.inactive);
    await tester.pump();
    expect(find.byKey(const Key('lock-cover')), findsOneWidget);
    tester.binding.handleAppLifecycleStateChanged(AppLifecycleState.resumed);
    await tester.pump();
    expect(find.byKey(const Key('lock-cover')), findsNothing);

    await background(tester);
    h.now = h.now.add(const Duration(seconds: 30));
    await foreground(tester);
    expect(lockScreen, findsNothing);

    await background(tester);
    h.now = h.now.add(const Duration(minutes: 2));
    await foreground(tester);
    expect(lockScreen, findsOneWidget);
  });

  testWidgets('a clock set back in the settings does not keep the app open', (tester) async {
    final h = Harness()..lockWith('1234');
    await h.pump(tester);
    await enterPin(tester, '1234');
    await background(tester);
    h
      ..now = h.now.add(const Duration(seconds: 5))
      ..bootClock.drift = const Duration(hours: 3);
    for (final state in [AppLifecycleState.hidden, AppLifecycleState.inactive, AppLifecycleState.resumed]) {
      tester.binding.handleAppLifecycleStateChanged(state);
    }
    tester.binding.scheduleFrame();
    expect(h.container.read(appLockProvider).checking, isTrue, reason: 'covered until it is known');
    await tester.pumpAndSettle();
    expect(lockScreen, findsOneWidget);
  });

  testWidgets('asks for biometrics first and keeps the PIN for who cancels', (tester) async {
    final h = Harness()..lockWith('1234', biometric: true);
    h.biometrics
      ..available = true
      ..recognises = false;
    await h.pump(tester);
    expect(h.biometrics.asked, 1);
    expect(lockScreen, findsOneWidget);
    h.biometrics.recognises = true;
    await tester.tap(find.byKey(const Key('pin-biometrics')));
    await tester.pumpAndSettle();
    expect(lockScreen, findsNothing);
  });

  testWidgets('five wrong PINs sign out', (tester) async {
    final h = Harness()..lockWith('1234');
    await h.pump(tester);
    for (var i = 0; i < 5; i++) {
      await enterPin(tester, '0000');
    }
    expect(find.byKey(const Key('sign-in-submit')), findsOneWidget);
    expect(h.secure.values, isEmpty);
  });

  testWidgets('a forgotten PIN is solved by signing out', (tester) async {
    final h = Harness()..lockWith('1234');
    await h.pump(tester);
    await tapVisible(tester, find.byKey(const Key('lock-forgot')));
    await tapVisible(tester, find.byKey(const Key('lock-sign-out')));
    expect(find.byKey(const Key('sign-in-submit')), findsOneWidget);
    expect(h.secure.values, isEmpty);
  });

  testWidgets('the back button leaves the app and does not touch the screens behind the lock', (tester) async {
    final calls = <String>[];
    tester.binding.defaultBinaryMessenger.setMockMethodCallHandler(SystemChannels.platform, (call) async {
      calls.add(call.method);
      return null;
    });
    addTearDown(() => tester.binding.defaultBinaryMessenger.setMockMethodCallHandler(SystemChannels.platform, null));
    final h = Harness()..lockWith('1234');
    await h.pump(tester);
    await enterPin(tester, '1234');
    await tester.tap(find.byKey(const ValueKey('nav-\u0000more')));
    await tester.pumpAndSettle();
    await tapVisible(tester, find.byKey(const Key('more-devices')));
    await background(tester);
    h.now = h.now.add(const Duration(hours: 1));
    await foreground(tester);

    await tester.binding.handlePopRoute();
    await tester.pumpAndSettle();
    expect(calls, contains('SystemNavigator.pop'));
    await enterPin(tester, '1234');
    expect(find.text(text('devices.intro')), findsOneWidget);
  });
}
