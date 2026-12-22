import 'package:flutter/widgets.dart';
import 'package:flutter_test/flutter_test.dart';

import '../support/fixtures.dart';
import '../support/harness.dart';

void main() {
  for (final language in ['ar', 'en']) {
    String t(String key, [Map<String, Object?> params = const {}]) => text(key, language: language, params: params);

    // On a small phone with enlarged text: an overflow fails the test.
    testWidgets('sign in with the second factor ($language)', (tester) async {
      final h = Harness(signedIn: false, language: language);
      h.api
        ..json('POST /auth/token', challengeJson)
        ..fails('POST /auth/2fa/challenge', 422, 'two_factor_invalid', message: 'Wrong code.');
      await h.pump(tester, small: true);
      expect(
        Directionality.of(tester.element(find.byKey(const Key('app-name')))),
        language == 'ar' ? TextDirection.rtl : TextDirection.ltr,
      );

      await type(tester, 'sign-in-email', ' sara@example.com ');
      await type(tester, 'sign-in-password', 'pass-word');
      await tapVisible(tester, find.byKey(const Key('sign-in-submit')));
      expect(h.api.lastBody('POST /auth/token')['email'], 'sara@example.com');
      expect(h.api.sent('POST /auth/token').single.headers['Accept-Language'], language);
      expect(find.text(t('auth.two_factor_title')), findsOneWidget);

      await type(tester, 'sign-in-code', '000000');
      await tapVisible(tester, find.byKey(const Key('sign-in-verify')));
      expect(find.text('Wrong code.'), findsOneWidget);
      // Pasted from another app, or typed on an Arabic keyboard.
      for (final written in ['123 456', '١٢٣٤٥٦', '۱۲۳۴۵۶']) {
        await type(tester, 'sign-in-code', written);
        await tapVisible(tester, find.byKey(const Key('sign-in-verify')));
        expect(h.api.lastBody('POST /auth/2fa/challenge')['code'], '123456', reason: written);
        h.api.requests.clear();
      }

      h.api.json('POST /auth/2fa/challenge', authResultJson(user: userJson(locale: language, twoFactor: true)));
      await tapVisible(tester, find.byKey(const Key('sign-in-toggle-recovery')));
      await type(tester, 'sign-in-code', 'abcd-efgh');
      await tapVisible(tester, find.byKey(const Key('sign-in-verify')));
      expect(h.api.lastBody('POST /auth/2fa/challenge'), {'challenge': 'challenge-1', 'recovery_code': 'abcd-efgh'});
      expect(find.byKey(const Key('workspace-switcher')), findsOneWidget);
    });

    testWidgets('register, then confirm the email ($language)', (tester) async {
      final h = Harness(signedIn: false, language: language, user: userJson(verified: false));
      h.api
        ..json('POST /auth/register', authResultJson(user: userJson(verified: false)), status: 201)
        ..noContent('POST /auth/email/resend');
      await h.pump(tester, small: true);
      await tapVisible(tester, find.byKey(const Key('sign-in-register')));
      await tapVisible(tester, find.byKey(const Key('register-submit')));
      expect(find.text(t('validation.password_min')), findsOneWidget);
      expect(h.api.sent('POST /auth/register'), isEmpty);

      await type(tester, 'register-name', 'Sara Adel');
      await type(tester, 'register-email', 'sara@example.com');
      await type(tester, 'register-password', 'pass-word');
      await tapVisible(tester, find.byKey(const Key('register-submit')));
      expect(h.api.lastBody('POST /auth/register')['locale'], language);
      expect(find.text(t('confirm_email.intro', {'email': 'sara@example.com'})), findsOneWidget);

      await tapVisible(tester, find.byKey(const Key('confirm-email-resend')));
      expect(find.text(t('confirm_email.resent')), findsOneWidget);
      await tapVisible(tester, find.byKey(const Key('confirm-email-check')));
      expect(find.byKey(const Key('confirm-email-not-yet')), findsOneWidget);

      h.api.json('GET /me', {'data': userJson()});
      await tapVisible(tester, find.byKey(const Key('confirm-email-check')));
      expect(find.byKey(const Key('workspace-switcher')), findsOneWidget);
    });

    testWidgets('forgot password says the same for every address ($language)', (tester) async {
      final h = Harness(signedIn: false, language: language)..api.noContent('POST /auth/password/forgot');
      await h.pump(tester, small: true);
      await tapVisible(tester, find.byKey(const Key('sign-in-forgot')));
      await type(tester, 'forgot-email', 'sara@example.com');
      await tapVisible(tester, find.byKey(const Key('forgot-submit')));
      expect(find.text(t('auth.forgot_sent', {'email': 'sara@example.com'})), findsOneWidget);
      await tapVisible(tester, find.byKey(const Key('forgot-back')));
      expect(find.byKey(const Key('sign-in-submit')), findsOneWidget);
    });
  }

  testWidgets('wrong password and messages by field are shown', (tester) async {
    final h = Harness(signedIn: false);
    h.api.fails('POST /auth/token', 422, 'invalid_credentials', message: 'Wrong email or password.');
    await h.pump(tester);
    await type(tester, 'sign-in-email', 'sara@example.com');
    await type(tester, 'sign-in-password', 'nope');
    await tapVisible(tester, find.byKey(const Key('sign-in-submit')));
    expect(find.text('Wrong email or password.'), findsOneWidget);

    h.api.fails(
      'POST /auth/token',
      422,
      'validation_failed',
      details: {
        'fields': {
          'email': ['Not an email.'],
        },
      },
    );
    await tapVisible(tester, find.byKey(const Key('sign-in-submit')));
    expect(find.text('Not an email.'), findsOneWidget);
    expect(find.byKey(const Key('form-error')), findsNothing);
  });

  testWidgets('an expired challenge goes back to the password', (tester) async {
    final h = Harness(signedIn: false);
    h.api
      ..json('POST /auth/token', challengeJson)
      ..fails('POST /auth/2fa/challenge', 422, 'two_factor_challenge_expired', message: 'Sign in again.');
    await h.pump(tester);
    await type(tester, 'sign-in-email', 'sara@example.com');
    await type(tester, 'sign-in-password', 'pass-word');
    await tapVisible(tester, find.byKey(const Key('sign-in-submit')));
    await type(tester, 'sign-in-code', '123456');
    await tapVisible(tester, find.byKey(const Key('sign-in-verify')));
    expect(find.byKey(const Key('sign-in-password')), findsOneWidget);
    expect(find.text('Sign in again.'), findsOneWidget);
  });

  testWidgets('without a connection at the start the app offers to try again', (tester) async {
    final h = Harness()..api.offline = true;
    await h.pump(tester);
    expect(find.text(text('error.network')), findsOneWidget);
    h.api.offline = false;
    await tapVisible(tester, find.text(text('common.try_again')));
    expect(find.byKey(const Key('workspace-switcher')), findsOneWidget);
  });
}
