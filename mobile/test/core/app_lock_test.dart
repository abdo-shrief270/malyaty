import 'package:flutter_test/flutter_test.dart';
import 'package:malyaty/core/lock/app_lock.dart';
import 'package:malyaty/core/lock/biometric_authenticator.dart';
import 'package:malyaty/core/lock/pin_hasher.dart';

import '../support/fakes.dart';

void main() {
  const prompt = BiometricPrompt(reason: 'reason', title: 'title', cancel: 'cancel');
  late FakeSecureStore store;
  late FakeKeyValueStore marks;
  late FakeBiometrics biometrics;
  late FakeBootClock bootClock;
  late DateTime now;

  AppLock lock() => AppLock(
    store: store,
    marks: marks,
    biometrics: biometrics,
    bootClock: bootClock,
    hasher: PinHasher(iterations: 2),
    now: () => now,
  );

  /// The app is started again: a new object on the same storage.
  Future<AppLock> coldStart() async {
    final result = lock();
    await result.load();
    return result;
  }

  setUp(() {
    store = FakeSecureStore();
    marks = FakeKeyValueStore();
    bootClock = FakeBootClock(() => now);
    biometrics = FakeBiometrics();
    now = DateTime.utc(2026, 12, 22, 12);
  });

  Future<void> away(AppLock lock, Duration time) {
    lock.appBackgrounded();
    now = now.add(time);
    return lock.appResumed();
  }

  test('is off until it is turned on, and never locks then', () async {
    final app = await coldStart();
    expect(app.snapshot.ready, isTrue);
    expect(app.snapshot.enabled, isFalse);
    await away(app, const Duration(days: 1));
    expect(app.snapshot.locked, isFalse);
  });

  test('locks on a cold start and opens with the right PIN', () async {
    final first = await coldStart();
    await first.enable('1234');
    expect(first.snapshot.locked, isFalse, reason: 'the person who turned it on is here');

    final app = await coldStart();
    expect(app.snapshot.locked, isTrue);
    expect(await app.unlockWithPin('4321'), PinCheck.wrong);
    expect(app.snapshot.locked, isTrue);
    expect(await app.unlockWithPin('1234'), PinCheck.correct);
    expect(app.snapshot.locked, isFalse);
  });

  test('takes four digits only', () async {
    final app = await coldStart();
    for (final bad in ['123', '12345', '12a4', '', '١٢٣٤']) {
      await expectLater(app.enable(bad), throwsArgumentError, reason: bad);
    }
  });

  group('in the background', () {
    test('stays open for less than the time and locks at it', () async {
      final app = await coldStart();
      await app.enable('1234');
      await away(app, const Duration(seconds: 59));
      expect(app.snapshot.locked, isFalse);
      await away(app, const Duration(seconds: 60));
      expect(app.snapshot.locked, isTrue);
    });

    test('follows the time the user picked, also after a restart', () async {
      final first = await coldStart();
      await first.enable('1234');
      await first.setTimeoutSeconds(300, pin: '1234');

      final app = await coldStart();
      await app.unlockWithPin('1234');
      await away(app, const Duration(seconds: 299));
      expect(app.snapshot.locked, isFalse);
      await away(app, const Duration(seconds: 300));
      expect(app.snapshot.locked, isTrue);
    });

    test('0 locks every time', () async {
      final app = await coldStart();
      await app.enable('1234');
      await app.setTimeoutSeconds(0);
      await away(app, Duration.zero);
      expect(app.snapshot.locked, isTrue);
    });

    test('counts from when the app was left, not from the last of several signals', () async {
      final app = await coldStart();
      await app.enable('1234');
      app.appBackgrounded();
      now = now.add(const Duration(seconds: 40));
      app.appBackgrounded();
      now = now.add(const Duration(seconds: 30));
      await app.appResumed();
      expect(app.snapshot.locked, isTrue);
    });

    test('a clock that was set back locks', () async {
      final app = await coldStart();
      await app.enable('1234');
      await away(app, const Duration(hours: -3));
      expect(app.snapshot.locked, isTrue);
    });

    test('a clock that was set back to about when the app was left does not hide the time away', () async {
      final app = await coldStart();
      await app.enable('1234');
      bootClock.drift = Duration.zero;
      app.appBackgrounded();
      // Two hours later somebody sets the clock to ten seconds after the app was left.
      now = now.add(const Duration(seconds: 10));
      bootClock.drift = const Duration(hours: 2);
      final decided = app.appResumed();
      expect(app.snapshot.checking, isTrue, reason: 'the app stays covered until the time is known');
      await decided;
      expect(app.snapshot.locked, isTrue);
      expect(app.snapshot.checking, isFalse);
    });

    test('a restart of the phone or a clock that cannot be read locks', () async {
      final app = await coldStart();
      await app.enable('1234');
      app.appBackgrounded();
      now = now.add(const Duration(seconds: 10));
      bootClock.drift = const Duration(days: -400);
      await app.appResumed();
      expect(app.snapshot.locked, isTrue, reason: 'the time since the start went backwards');

      await app.unlockWithPin('1234');
      bootClock.broken = true;
      await away(app, const Duration(seconds: 1));
      expect(app.snapshot.locked, isTrue, reason: 'nobody knows how long it was');
    });
  });

  group('wrong PINs', () {
    test('are counted down, and the right one starts the count again', () async {
      final app = await coldStart();
      await app.enable('1234');
      await app.unlockWithPin('0000');
      await app.unlockWithPin('0000');
      expect(app.snapshot.remainingAttempts, 3);
      await app.unlockWithPin('1234');
      expect(app.snapshot.remainingAttempts, 5);
    });

    test('are remembered when the app is closed', () async {
      final first = await coldStart();
      await first.enable('1234');
      for (var i = 0; i < 4; i++) {
        await first.unlockWithPin('0000');
      }
      final app = await coldStart();
      expect(app.snapshot.remainingAttempts, 1);
      expect(await app.unlockWithPin('0000'), PinCheck.tooManyAttempts);
    });

    test('at the limit the app stays locked, for the right PIN and for biometrics too', () async {
      final first = await coldStart();
      await first.enable('1234');
      await first.enableBiometric('1234');
      final app = await coldStart();
      for (var i = 0; i < 5; i++) {
        await app.unlockWithPin('0000');
      }
      expect(app.snapshot.locked, isTrue);
      expect(await app.unlockWithPin('1234'), PinCheck.tooManyAttempts);
      expect(await app.unlockWithBiometrics(prompt), isFalse);
      expect(app.snapshot.locked, isTrue);

      final again = lock();
      expect(await again.load(), isFalse, reason: 'the caller ends the session');
      expect(again.snapshot.locked, isTrue);
    });

    test('count in the settings as well', () async {
      final app = await coldStart();
      await app.enable('1234');
      expect(await app.disable('0000'), PinCheck.wrong);
      expect(await app.changePin('0000', '9999'), PinCheck.wrong);
      expect(app.snapshot.remainingAttempts, 3);
      expect(app.snapshot.enabled, isTrue);
    });
  });

  group('biometrics', () {
    test('open the app and start the count again', () async {
      final first = await coldStart();
      await first.enable('1234');
      await first.enableBiometric('1234');
      final app = await coldStart();
      await app.unlockWithPin('0000');
      expect(app.snapshot.canUseBiometrics, isTrue);
      expect(await app.unlockWithBiometrics(prompt), isTrue);
      expect(app.snapshot.locked, isFalse);
      expect(app.snapshot.remainingAttempts, 5);
    });

    test('cancelled or not recognised leave the PIN as the way in', () async {
      final first = await coldStart();
      await first.enable('1234');
      await first.enableBiometric('1234');
      final app = await coldStart();
      biometrics.recognises = false;
      expect(await app.unlockWithBiometrics(prompt), isFalse);
      expect(app.snapshot.locked, isTrue);
      expect(app.snapshot.remainingAttempts, 5, reason: 'not a wrong PIN');
      expect(await app.unlockWithPin('1234'), PinCheck.correct);
    });

    test('are not offered on a phone without them, or when they were not turned on', () async {
      biometrics.available = false;
      final app = await coldStart();
      await app.enable('1234');
      await app.enableBiometric('1234');
      expect(app.snapshot.canUseBiometrics, isFalse);
      expect(app.snapshot.biometricEnabled, isFalse);
      expect(await app.unlockWithBiometrics(prompt), isFalse);
      expect(biometrics.asked, 0);

      biometrics.available = true;
      expect(await app.enableBiometric('1234'), PinCheck.correct);
      expect(app.snapshot.canUseBiometrics, isTrue);
    });
  });

  group('what makes the lock weaker needs the PIN', () {
    test('biometrics stay off until they are asked for with it', () async {
      final app = await coldStart();
      await app.enable('1234');
      expect(app.snapshot.biometricEnabled, isFalse, reason: 'nobody was asked');
      expect(await app.enableBiometric('0000'), PinCheck.wrong);
      expect(app.snapshot.biometricEnabled, isFalse);
      expect(app.snapshot.remainingAttempts, 4);
      expect(await app.enableBiometric('1234'), PinCheck.correct);
      expect((await coldStart()).snapshot.canUseBiometrics, isTrue);
      await app.disableBiometric();
      expect((await coldStart()).snapshot.canUseBiometrics, isFalse);
    });

    test('a longer time does, a shorter one does not', () async {
      final app = await coldStart();
      await app.enable('1234');
      expect(app.needsPinForTimeout(300), isTrue);
      await expectLater(app.setTimeoutSeconds(300), throwsArgumentError);
      expect(await app.setTimeoutSeconds(300, pin: '0000'), PinCheck.wrong);
      expect(app.snapshot.timeoutSeconds, 60);
      expect(await app.setTimeoutSeconds(300, pin: '1234'), PinCheck.correct);
      expect(app.needsPinForTimeout(0), isFalse);
      expect(await app.setTimeoutSeconds(0), PinCheck.correct);
      expect(app.snapshot.timeoutSeconds, 0);
    });
  });

  group('the mark beside the settings', () {
    test('tells a lock whose settings were thrown away from no lock at all', () async {
      final app = await coldStart();
      await app.enable('1234');
      store.values.clear(); // Android could not decrypt them any more.
      expect(await lock().load(), isFalse);

      await app.reset();
      expect(marks.values, isEmpty);
      expect(await lock().load(), isTrue, reason: 'after signing out there is nothing to miss');
    });

    test('goes with the lock, and comes to a lock from before there were marks', () async {
      final app = await coldStart();
      await app.enable('1234');
      marks.values.clear();
      await coldStart();
      expect(marks.values, contains(AppLock.markKey));
      await app.disable('1234');
      expect(marks.values, isEmpty);
    });
  });

  test('changing the PIN and turning the lock off need the present PIN', () async {
    final app = await coldStart();
    await app.enable('1234');
    expect(await app.changePin('1234', '9876'), PinCheck.correct);
    final restarted = await coldStart();
    expect(await restarted.unlockWithPin('1234'), PinCheck.wrong);
    expect(await restarted.disable('9876'), PinCheck.correct);
    expect((await coldStart()).snapshot.enabled, isFalse);
  });

  test('settings that cannot be read are reported, so the app does not open without its lock', () async {
    store.values[AppLock.storageKey] = 'garbage';
    expect(await lock().load(), isFalse);
    store
      ..values.clear()
      ..broken = true;
    expect(await lock().load(), isFalse);
  });

  test('the PIN itself is never stored', () async {
    final app = await coldStart();
    await app.enable('7391');
    expect(store.values.values.join(), isNot(contains('7391')));
  });

  group('the PIN hash', () {
    test('matches a known PBKDF2-HMAC-SHA256 result', () {
      // Python: hashlib.pbkdf2_hmac('sha256', b'1234', b'0123456789abcdef', 1000)
      const stored = PinHash(
        salt: 'MDEyMzQ1Njc4OWFiY2RlZg==',
        hash: 'lthrw4diKhMqjsP6Pb8Ut8JakDM53i2wZ0MKCGR8gn4=',
        iterations: 1000,
      );
      expect(PinHasher().verify('1234', stored), isTrue);
      expect(PinHasher().verify('1235', stored), isFalse);
    });

    test('has its own salt every time and is slow by default', () {
      final hasher = PinHasher(iterations: 2);
      expect(hasher.hash('1234').salt, isNot(hasher.hash('1234').salt));
      expect(hasher.hash('1234').hash, isNot(hasher.hash('1234').hash));
      expect(PinHasher().iterations, greaterThanOrEqualTo(20000));
    });

    test('survives storage and refuses damaged values', () {
      final hash = PinHasher(iterations: 3).hash('1234');
      expect(PinHasher().verify('1234', PinHash.fromJson(hash.toJson())), isTrue);
      expect(PinHasher().verify('1234', PinHash.fromJson(const {})), isFalse);
      expect(PinHasher().verify('1234', const PinHash(salt: '*', hash: '*', iterations: 1)), isFalse);
    });
  });
}
