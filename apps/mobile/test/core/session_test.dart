import 'dart:async';

import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:malyaty/core/api/api_failure.dart';
import 'package:malyaty/core/session/session_providers.dart';

import '../support/fakes.dart';
import '../support/fixtures.dart';
import '../support/harness.dart';

/// Lets everything that is already due run.
Future<void> settle() => Future<void>.delayed(const Duration(milliseconds: 30));

void main() {
  TestWidgetsFlutterBinding.ensureInitialized();

  Future<Harness> started({bool signedIn = true, void Function(Harness h)? prepare}) async {
    final harness = Harness(signedIn: signedIn);
    prepare?.call(harness);
    addTearDown(harness.container.dispose);
    // Kept alive as the app does.
    harness.container
      ..listen(sessionProvider, (_, _) {})
      ..listen(appLockProvider, (_, _) {})
      ..listen(workspacesProvider, (_, _) {}, onError: (_, _) {})
      ..listen(capabilitiesProvider, (_, _) {});
    await settle();
    return harness;
  }

  SessionState session(Harness h) => h.container.read(sessionProvider);

  group('signing in', () {
    test('sends the device name and platform and keeps the token only in secure storage', () async {
      final h = await started(signedIn: false);
      expect(session(h).status, SessionStatus.signedOut);
      h.api.json('POST /auth/token', authResultJson());

      final challenge = await h.container
          .read(sessionProvider.notifier)
          .signIn(email: 'sara@example.com', password: 'pass-word');

      expect(challenge, isNull);
      expect(h.api.lastBody('POST /auth/token'), {
        'email': 'sara@example.com',
        'password': 'pass-word',
        'device_name': 'Samsung SM-A546E',
        'platform': 'android',
      });
      expect(session(h).isSignedIn, isTrue);
      expect(h.secure.values[SessionController.tokenKey], 'device-token');
      expect(h.prefs.values.values.where((v) => v.contains('device-token')), isEmpty);
    });

    test('with two-factor authentication there is no token until the challenge is answered', () async {
      final h = await started(signedIn: false);
      h.api
        ..json('POST /auth/token', challengeJson)
        ..json('POST /auth/2fa/challenge', authResultJson());
      final controller = h.container.read(sessionProvider.notifier);

      final challenge = await controller.signIn(email: 'sara@example.com', password: 'pass-word');
      expect(challenge, 'challenge-1');
      expect(session(h).status, SessionStatus.signedOut);
      expect(h.secure.values, isNot(contains(SessionController.tokenKey)));

      await controller.answerChallenge(challenge!, code: '123456');
      expect(h.api.lastBody('POST /auth/2fa/challenge'), {'challenge': 'challenge-1', 'code': '123456'});
      expect(session(h).isSignedIn, isTrue);
    });

    test('registering shows the confirm-email prompt once', () async {
      final h = await started(signedIn: false);
      h.api.json('POST /auth/register', authResultJson(user: userJson(verified: false)), status: 201);

      await h.container
          .read(sessionProvider.notifier)
          .register(name: 'Sara', email: 'sara@example.com', password: 'pass-word');

      expect(session(h).confirmEmailPrompt, isTrue);
      h.container.read(sessionProvider.notifier).dismissConfirmEmailPrompt();
      expect(session(h).confirmEmailPrompt, isFalse);
    });

    test('registering tells the API where the phone is', () async {
      final h = await started(signedIn: false);
      h.api.json('POST /auth/register', authResultJson(), status: 201);
      h.timezone.name = 'Asia/Calcutta';
      final controller = h.container.read(sessionProvider.notifier);
      await controller.register(name: 'Sara', email: 'sara@example.com', password: 'pass-word');
      expect(h.api.lastBody('POST /auth/register'), containsPair('timezone', 'Asia/Kolkata'));
      expect(h.api.lastBody('POST /auth/register'), containsPair('display_currency', 'INR'));
    });

    test('a timezone the API refuses stops nobody from registering', () async {
      final h = await started(signedIn: false);
      h.timezone.name = 'Mars/Base';
      h.api.on(
        'POST /auth/register',
        (request) => request.body.contains('Mars/Base')
            ? FakeApi.error(422, 'validation_failed', 'Check.', {
                'fields': {
                  'timezone': ['Unknown.'],
                },
              })
            : FakeApi.jsonResponse(authResultJson(), 201),
      );
      await h.container
          .read(sessionProvider.notifier)
          .register(name: 'Sara', email: 'sara@example.com', password: 'pass-word');
      expect(session(h).isSignedIn, isTrue);
      expect(h.api.sent('POST /auth/register'), hasLength(2));
      expect(h.api.lastBody('POST /auth/register'), isNot(contains('timezone')));
    });

    test('a phone whose secure storage does not work cannot sign in', () async {
      final h = await started(signedIn: false);
      h.api.json('POST /auth/token', authResultJson());
      h.secure.broken = true;

      await expectLater(
        h.container.read(sessionProvider.notifier).signIn(email: 'a@b.c', password: 'x'),
        throwsA(isA<ServerFailure>()),
      );
      expect(session(h).isSignedIn, isFalse);
      expect(h.api.sent('POST /auth/logout'), hasLength(1), reason: 'the token nobody can keep is revoked');
    });
  });

  group('starting with a token', () {
    test('fetches the user', () async {
      final h = await started();
      expect(session(h).isSignedIn, isTrue);
      expect(session(h).user!.name, 'Sara Adel');
    });

    test('without a connection and without a known user it says so, and can try again', () async {
      final h = await started(prepare: (h) => h.api.offline = true);
      expect(session(h).status, SessionStatus.unreachable);

      h.api.offline = false;
      await h.container.read(sessionProvider.notifier).retry();
      expect(session(h).isSignedIn, isTrue);
    });

    test('without a connection it shows what it knew: the user, the workspaces, the capabilities', () async {
      final first = await started();
      final h = await started(
        prepare: (h) {
          h.secure.values.addAll(first.secure.values);
          h.prefs.values.addAll(first.prefs.values);
          h.api.offline = true;
        },
      );

      expect(session(h).isSignedIn, isTrue);
      expect(h.container.read(currentWorkspaceProvider)!.name, 'My account');
      expect(h.container.read(capabilitiesProvider).value!.fromCache, isTrue);
    });

    test('a token that was revoked signs out and leaves nothing behind', () async {
      final h = await started(prepare: (h) => h.api.fails('GET /me', 401, 'unauthenticated'));
      expect(session(h).status, SessionStatus.signedOut);
      expect(h.secure.values, isEmpty);
      expect(h.api.sent('POST /auth/logout'), isEmpty);
    });
  });

  group('signing out', () {
    test('revokes the token and removes the token, the user, the lock and the cache', () async {
      final h = await started();
      await h.container.read(appLockProvider.notifier).enable('1234');
      h.container.read(selectedWorkspaceIdProvider.notifier).set('01WSHOME');
      expect(h.prefs.values.keys.where((k) => k.startsWith('cache.')), hasLength(2));

      await h.container.read(sessionProvider.notifier).signOut();

      expect(h.api.sent('POST /auth/logout').single.headers['Authorization'], 'Bearer device-token');
      expect(session(h).status, SessionStatus.signedOut);
      expect(h.secure.values, isEmpty);
      expect(h.prefs.values, {'app.locale': 'ar'}, reason: 'only the language stays');
      expect(h.container.read(appLockProvider).enabled, isFalse);
    });

    test('works the same without a connection', () async {
      final h = await started();
      h.api.offline = true;
      await h.container.read(sessionProvider.notifier).signOut();
      expect(session(h).status, SessionStatus.signedOut);
      expect(h.secure.values, isEmpty);
    });

    test('does not wait for the API', () async {
      final h = await started();
      final answer = Completer<http.Response>();
      h.api.on('POST /auth/logout', (_) => answer.future);

      final done = h.container.read(sessionProvider.notifier).signOut();
      expect(session(h).status, SessionStatus.signedOut);
      await settle();
      expect(h.secure.values, isEmpty);

      answer.complete(http.Response('', 204));
      await done;
    });

    test('a 401 in the middle of the app signs out locally', () async {
      final h = await started();
      h.api.fails('GET /members', 401, 'unauthenticated');
      await expectLater(h.container.read(apiClientProvider).get('/members'), throwsA(isA<UnauthenticatedFailure>()));
      await settle();
      expect(session(h).status, SessionStatus.signedOut);
      expect(h.secure.values, isEmpty);
    });

    test('the next person never sees the workspaces or the rights of the last one', () async {
      final h = await started();
      expect(h.container.read(currentWorkspaceIdProvider), '01WSHOME');
      await h.container.read(sessionProvider.notifier).signOut();

      final answer = Completer<http.Response>();
      h.api
        ..json(
          'POST /auth/token',
          authResultJson(
            user: userJson(id: '02USER', name: 'Omar'),
          ),
        )
        ..on('GET /me/workspaces', (_) => answer.future);
      await h.container.read(sessionProvider.notifier).signIn(email: 'o@example.com', password: 'x');
      await settle();

      expect(session(h).user!.name, 'Omar');
      expect(h.container.read(workspacesProvider).hasValue, isFalse);
      expect(h.container.read(currentWorkspaceIdProvider), isNull);
      expect(h.container.read(capabilitiesProvider).value, isNull);
      expect(h.container.read(canProvider('tenancy.delete')), isFalse);

      answer.complete(FakeApi.jsonResponse({'data': <Object>[]}));
      await settle();
      expect(h.container.read(workspacesProvider).requireValue, isEmpty);
    });

    test('an answer that arrives after signing out is not kept', () async {
      final answer = Completer<http.Response>();
      final h = await started(prepare: (h) => h.api.on('GET /me/workspaces', (_) => answer.future));
      await h.container.read(sessionProvider.notifier).signOut();
      answer.complete(
        FakeApi.jsonResponse({
          'data': [workspaceJson()],
        }),
      );
      await settle();
      expect(h.prefs.values, {'app.locale': 'ar'}, reason: 'only the language stays');
    });
  });

  group('workspaces', () {
    final two = {
      'data': [workspaceJson(), workspaceJson(id: '01WSSHOP', type: 'business', name: 'Al Nour')],
    };

    test('switching is remembered and fetches the capabilities with the new header', () async {
      final h = await started(
        prepare: (h) => h.api
          ..json('GET /me/workspaces', two)
          ..on(
            'GET /me/capabilities',
            (r) => FakeApi.jsonResponse(capabilitiesJson(workspaceId: r.headers['X-Workspace-Id']!)),
          ),
      );
      h.container.read(selectedWorkspaceIdProvider.notifier).set('01WSSHOP');
      expect(h.container.read(capabilitiesProvider).isLoading, isTrue);
      expect(h.container.read(capabilitiesProvider).hasValue, isFalse, reason: 'never the last workspace\'s');
      await settle();

      expect(h.api.sent('GET /me/capabilities').last.headers['X-Workspace-Id'], '01WSSHOP');
      expect(h.container.read(capabilitiesProvider).value!.workspaceId, '01WSSHOP');
      expect(h.prefs.values[SessionController.selectedWorkspaceKey], '01WSSHOP');
    });

    test('without a choice on this phone the one the API says was open last is opened', () async {
      final h = await started(
        prepare: (h) => h.api
          ..json('GET /me', {'data': userJson(lastWorkspaceId: '01WSSHOP')})
          ..json('GET /me/workspaces', two),
      );
      expect(h.container.read(currentWorkspaceIdProvider), '01WSSHOP');
    });

    test('creating one switches to it', () async {
      final h = await started();
      h.api.json('POST /workspaces', {'data': workspaceJson(id: '01NEW', name: 'Trip')}, status: 201);
      await h.container
          .read(workspacesLoaderProvider.notifier)
          .create(type: 'personal', persona: 'essentials', name: 'Trip');
      expect(h.api.sent('POST /workspaces').single.headers, isNot(contains('X-Workspace-Id')));
      expect(h.container.read(currentWorkspaceProvider)!.name, 'Trip');
    });

    test('a workspace kept on the phone by an earlier version is for what its type says', () {
      Workspace old(String type) => Workspace.fromJson({...workspaceJson(type: type)}..remove('persona'));
      expect(old('personal').persona, 'essentials');
      expect(old('business').persona, 'business');
      expect(Workspace.fromJson(old('business').toJson()).persona, 'business');
    });

    test('403 module_disabled fetches the capabilities again', () async {
      final h = await started();
      expect(h.api.sent('GET /me/capabilities'), hasLength(1));
      h.api.fails('GET /goals', 403, 'module_disabled');
      await expectLater(h.container.read(apiClientProvider).get('/goals'), throwsA(isA<ForbiddenFailure>()));
      await settle();
      expect(h.api.sent('GET /me/capabilities'), hasLength(2));
    });

    test('a failed write is not kept to be sent later', () async {
      final h = await started();
      h.api.offline = true;
      await expectLater(
        h.container
            .read(workspacesLoaderProvider.notifier)
            .create(type: 'personal', persona: 'essentials', name: 'Trip'),
        throwsA(isA<NetworkFailure>()),
      );
      h.api.offline = false;
      await settle();
      expect(h.api.sent('POST /workspaces'), hasLength(1));
      expect(h.container.read(workspacesProvider).requireValue, hasLength(1));
    });
  });

  group('the lock and the session', () {
    test('a lock that cannot be read ends the session instead of opening the app', () async {
      final h = await started(prepare: (h) => h.secure.values['lock.settings'] = 'not json');
      expect(session(h).status, SessionStatus.signedOut);
      expect(h.secure.values, isEmpty);
    });

    test('a lock whose settings are gone ends the session: the phone threw them away', () async {
      final first = await started();
      await first.container.read(appLockProvider.notifier).enable('1234');
      final h = await started(
        prepare: (h) {
          h.secure.values.addAll({...first.secure.values}..remove('lock.settings'));
          h.prefs.values.addAll(first.prefs.values);
        },
      );
      expect(session(h).status, SessionStatus.signedOut);
      expect(h.secure.values, isEmpty);
    });

    test('a token that is gone leaves nothing of its session behind', () async {
      final first = await started();
      expect(first.prefs.values, contains(SessionController.markKey));
      final h = await started(
        prepare: (h) {
          h.secure.values
            ..addAll(first.secure.values)
            ..remove(SessionController.tokenKey);
          h.prefs.values.addAll(first.prefs.values);
        },
      );
      expect(session(h).status, SessionStatus.signedOut);
      expect(h.secure.values, isEmpty);
      expect(h.prefs.values, {'app.locale': 'ar'});
    });

    test('too many wrong PINs sign out at once, and stay signed out after a restart', () async {
      final h = await started(prepare: (h) => h.lockWith('1234'));
      final answer = Completer<http.Response>();
      h.api.on('POST /auth/logout', (_) => answer.future);
      final lock = h.container.read(appLockProvider.notifier);
      for (var i = 0; i < 4; i++) {
        await lock.unlockWithPin('0000');
      }
      expect(session(h).isSignedIn, isTrue);

      final last = lock.unlockWithPin('0000');
      await settle();
      expect(session(h).status, SessionStatus.signedOut, reason: 'while the API has not answered yet');
      expect(h.secure.values, isEmpty);
      answer.complete(http.Response('', 204));
      await last;
    });

    test('used-up tries end the session when the app was closed before it could', () async {
      final h = await started(prepare: (h) => h.lockWith('1234', failedAttempts: 5));
      expect(session(h).status, SessionStatus.signedOut);
      expect(h.secure.values, isEmpty);
    });
  });
}
