import 'dart:async';
import 'dart:convert';

import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:malyaty/app/app_strings.dart';
import 'package:malyaty/app/locale_controller.dart';
import 'package:malyaty/app/shell/shell_screen.dart';
import 'package:malyaty/app/workspace/create_workspace_screen.dart';
import 'package:malyaty/core/widgets/widgets.dart';
import 'package:malyaty/features/accounts/accounts_feature.dart';
import 'package:malyaty/features/ai/ai_feature.dart';
import 'package:malyaty/features/accounts/presentation/first_accounts_screen.dart';
import 'package:malyaty/features/currency/currency_feature.dart';
import 'package:malyaty/features/onboarding/l10n/strings_ar.dart';
import 'package:malyaty/features/onboarding/l10n/strings_en.dart';
import 'package:malyaty/features/onboarding/onboarding_feature.dart';
import 'package:malyaty/features/onboarding/presentation/welcome_screen.dart';
import 'package:material_ui/material_ui.dart';

import '../../support/fakes.dart';
import '../../support/fixtures.dart';
import '../../support/harness.dart';
import '../ai/support.dart';

const _complete = 'POST /onboarding/complete';
const _interpret = 'POST /onboarding/interpret';

String o(String key, {String language = 'ar', Map<String, Object?> params = const {}}) =>
    AppStrings(Locale(language), const {'ar': onboardingAr, 'en': onboardingEn}).t('onboarding.$key', params);

final _welcome = find.byType(WelcomeScreen);
Finder _key(String key) =>
    find.byWidgetPredicate((w) => w.key is ValueKey<String> && (w.key! as ValueKey).value == key);
Finder _step(String step) => _key('welcome-$step');

/// Somebody without a workspace. The API makes one when it is asked to.
Harness newcomer({
  String language = 'ar',
  bool claude = false,
  bool agreed = false,
  Map<String, dynamic>? user,
  FakeSpeech? speech,
}) {
  final h = AiHarness(
    language: language,
    speech: speech,
    features: [currencyFeature, accountsFeature, aiFeature, onboardingFeature],
  );
  if (user != null) h.api.json('GET /me', {'data': user});
  FakeClaude(h.api, available: claude, agreed: agreed);
  h.api
    ..json('GET /me/workspaces', {'data': <Object>[]})
    ..json('PATCH /me', {'data': userJson()})
    ..json('GET /currencies', {
      'data': [
        for (final code in ['EGP', 'USD', 'EUR', 'GBP', 'QAR'])
          {'code': code, 'name': 'name of $code', 'symbol': code, 'minor_unit': 2},
      ],
    })
    ..on(_complete, (_) {
      return FakeApi.jsonResponse({
        'data': workspaceJson(name: 'Mine'),
        'meta': {'modules_enabled': <String>[]},
      }, 201);
    });
  return h;
}

Future<void> tapKey(WidgetTester tester, String key) => tapVisible(tester, _key(key));

Future<void> enter(WidgetTester tester, Finder field, String value) async {
  await tester.ensureVisible(field);
  await tester.enterText(find.descendant(of: field, matching: find.byType(TextField)), value);
  await tester.pumpAndSettle();
}

/// The phone's own back button.
Future<void> systemBack(WidgetTester tester) async {
  await tester.binding.handlePopRoute();
  await tester.pumpAndSettle();
}

/// From the first question to the review, with cash and a bank account.
Future<void> toReview(WidgetTester tester) async {
  await tapKey(tester, 'purpose-personal');
  await tapKey(tester, 'account-cash');
  await tapKey(tester, 'account-bank');
  await tapKey(tester, 'welcome-next');
  await tapKey(tester, 'currency-EGP');
  await enter(tester, find.byType(AmountField).first, '1500');
  await tapKey(tester, 'welcome-next');
  expect(_step('review'), findsOneWidget);
}

void main() {
  for (final language in ['ar', 'en']) {
    testWidgets('the whole way by taps, on a small phone with large text ($language)', (tester) async {
      final h = newcomer(language: language);
      await h.pump(tester, small: true);
      expect(_step('purpose'), findsOneWidget);
      expect(_key('claude-box'), findsNothing, reason: 'there is no key for Claude');
      expect(find.text(o('progress', language: language, params: {'at': 1, 'of': 5})), findsOneWidget);
      await tapKey(tester, 'purpose-business');

      expect(_step('name'), findsOneWidget);
      await tapKey(tester, 'welcome-next');
      expect(find.text(o('name.missing', language: language)), findsOneWidget);
      await enter(tester, _key('company-name'), ' Studio ');
      await tapKey(tester, 'welcome-next');

      for (final tile in ['foreign', 'credit_card', 'cash', 'wallet', 'wallet']) {
        await tapKey(tester, 'account-$tile');
      }
      await tapKey(tester, 'welcome-next');
      await tapKey(tester, 'currency-EGP');

      expect(_step('balances'), findsOneWidget);
      final fields = find.byType(AmountField);
      expect(fields, findsNWidgets(3));
      await enter(tester, fields.at(0), '1500');
      await enter(tester, fields.at(1), '٩٩٫٥٠');
      await enter(tester, fields.at(2), '20');
      // The account in another currency can be in any other.
      await tester.ensureVisible(find.byKey(const Key('amount-currency')));
      await tester.tap(find.byKey(const Key('amount-currency')));
      await tester.pumpAndSettle();
      expect(_key('pick-EGP'), findsNothing);
      await tester.tap(_key('pick-GBP'));
      await tester.pumpAndSettle();
      await tapKey(tester, 'welcome-next');

      expect(_step('review'), findsOneWidget);
      expect(find.text('Studio'), findsOneWidget);
      expect(find.text('99.50'), findsOneWidget, reason: 'what is owed has a word and no minus');
      expect(find.text(o('review.owed', language: language)), findsOneWidget);
      expect(find.text(o('review.other_currencies', language: language)), findsOneWidget);
      expect(tester.takeException(), isNull);
      expect(h.api.requests.where((r) => r.method != 'GET'), isEmpty, reason: 'a tap asks nothing of the API');

      await tapKey(tester, 'welcome-start');
      final sent = h.api.sent(_complete).single;
      expect(jsonDecode(sent.body), {
        'purpose': 'business',
        'name': 'Studio',
        'currency': 'EGP',
        'accounts': [
          {
            'type': 'cash',
            'name': o('accounts.cash', language: language),
            'currency': 'EGP',
            'balance': {'amount': 150000, 'currency': 'EGP'},
          },
          {
            'type': 'credit_card',
            'name': o('accounts.credit_card', language: language),
            'currency': 'EGP',
            'balance': {'amount': -9950, 'currency': 'EGP'},
          },
          {
            'type': 'bank',
            'name': o(
              'accounts.foreign_name',
              language: language,
              params: {'currency': text('currency.GBP', language: language)},
            ),
            'currency': 'GBP',
            'balance': {'amount': 2000, 'currency': 'GBP'},
          },
        ],
        'was_typed': false,
      });
      expect(sent.headers['Idempotency-Key'], isNotEmpty);
      expect(sent.headers, isNot(contains('X-Workspace-Id')));
      expect(find.byType(ShellScreen), findsOneWidget);
      expect(find.text('Mine'), findsOneWidget);
      expect(find.byType(FirstAccountsScreen), findsNothing, reason: 'the amounts are not asked twice');
    });
  }

  testWidgets('nothing in it is fine, and so is starting from zero', (tester) async {
    final h = newcomer();
    await h.pump(tester);
    await tapKey(tester, 'purpose-freelance');
    await tapKey(tester, 'welcome-next');
    await tapKey(tester, 'currency-SAR');
    expect(_step('review'), findsOneWidget);
    expect(find.text(o('review.no_accounts')), findsOneWidget);
    // From the review to a question and back to it.
    await tapKey(tester, 'review-change');
    await tapKey(tester, 'review-accounts');
    await tapKey(tester, 'account-bank');
    await tapKey(tester, 'welcome-next');
    expect(_step('balances'), findsOneWidget);
    await tapKey(tester, 'welcome-skip');
    await tapKey(tester, 'welcome-start');
    expect(
      h.api.lastBody(_complete),
      allOf(
        containsPair('purpose', 'freelance'),
        containsPair('name', null),
        containsPair('currency', 'SAR'),
        containsPair('accounts', [
          {'type': 'bank', 'name': o('accounts.bank'), 'currency': 'SAR'},
        ]),
      ),
    );
  });

  testWidgets('back goes to the question before, with every answer still there', (tester) async {
    final h = newcomer();
    await h.pump(tester);
    await toReview(tester);
    for (final step in ['balances', 'currency', 'accounts', 'purpose']) {
      step == 'currency' ? await goBack(tester) : await systemBack(tester);
      expect(_step(step), findsOneWidget);
    }
    // Everything has its answer, so one tap leads to the end again.
    await tapKey(tester, 'purpose-personal');
    expect(_step('review'), findsOneWidget);
    expect(find.text('1,500'), findsOneWidget);
    await systemBack(tester);
    expect(find.text('1,500'), findsOneWidget, reason: 'the field has it too');
  });

  testWidgets('text that is no amount stops at its question', (tester) async {
    final h = newcomer();
    await h.pump(tester);
    await toReview(tester);
    await systemBack(tester);
    await enter(tester, find.byType(AmountField).first, '1.234');
    await tapKey(tester, 'welcome-next');
    expect(_step('balances'), findsOneWidget);
    // Leaving it does not bring an older number back.
    await systemBack(tester);
    await tapKey(tester, 'currency-EGP');
    expect(_step('balances'), findsOneWidget);
    await tapKey(tester, 'welcome-next');
    await tapKey(tester, 'welcome-start');
    expect((h.api.lastBody(_complete)['accounts'] as List).first, isNot(contains('balance')));
  });

  testWidgets('an amount stays the same number in a currency with other decimals', (tester) async {
    final h = newcomer();
    await h.pump(tester);
    await toReview(tester);
    await tapKey(tester, 'review-change');
    await tapKey(tester, 'review-currency');
    await tapKey(tester, 'currency-KWD');
    expect(find.text('1,500'), findsOneWidget);
    await tapKey(tester, 'welcome-start');
    expect(((h.api.lastBody(_complete)['accounts'] as List).first as Map)['balance'], {
      'amount': 1500000,
      'currency': 'KWD',
    });
  });

  testWidgets('the currency of the own country comes first, and any other can be found', (tester) async {
    final h = newcomer(user: {...userJson(), 'display_currency': 'QAR'});
    await h.pump(tester);
    await tapKey(tester, 'purpose-personal');
    await tapKey(tester, 'welcome-next');
    expect(_key('currency-QAR'), findsOneWidget);
    await tapKey(tester, 'currency-other');
    expect(_key('pick-QAR'), findsNothing);
    await tester.tap(_key('pick-GBP'));
    await tester.pumpAndSettle();
    await tapKey(tester, 'welcome-start');
    expect(h.api.lastBody(_complete)['currency'], 'GBP');
  });

  testWidgets('the language changes on the way, for the names and the account too', (tester) async {
    final h = newcomer();
    await h.pump(tester);
    await toReview(tester);
    await tester.tap(find.byKey(const Key('language-switch')));
    await tester.pumpAndSettle();
    expect(h.container.read(localeProvider), const Locale('en'));
    expect(h.api.lastBody('PATCH /me'), {'locale': 'en'});
    expect(_step('review'), findsOneWidget);
    expect(find.text(o('accounts.cash', language: 'en')), findsOneWidget);
    expect(find.text('1,500'), findsOneWidget);
  });

  testWidgets('hidden amounts can be shown before they are approved', (tester) async {
    final h = newcomer();
    h.prefs.values['privacy.hide_balances'] = '1';
    await h.pump(tester);
    await toReview(tester);
    expect(find.text('1,500'), findsNothing);
    await tester.tap(find.byType(BalanceToggleButton));
    await tester.pumpAndSettle();
    expect(find.text('1,500'), findsOneWidget);
  });

  testWidgets('signing out and an invitation are on the first page, and another user starts again', (tester) async {
    final h = newcomer();
    await h.pump(tester, small: true);
    await tapKey(tester, 'purpose-business');
    expect(_key('welcome-sign-out'), findsNothing);
    await systemBack(tester);
    await tapKey(tester, 'welcome-invitation');
    expect(find.text(text('invite.title')), findsWidgets);
    await goBack(tester);
    await tapKey(tester, 'welcome-sign-out');
    expect(_welcome, findsNothing);
    h.api.json('POST /auth/token', authResultJson(user: userJson(id: '01OTHER')));
    await type(tester, 'sign-in-email', 'other@example.com');
    await type(tester, 'sign-in-password', 'secret-password');
    await tapVisible(tester, find.byKey(const Key('sign-in-submit')));
    expect(_step('purpose'), findsOneWidget);
    expect(find.text(o('progress', params: {'at': 1, 'of': 5})), findsOneWidget, reason: 'not a company any more');
  });

  testWidgets('somebody who has a workspace does not see it, and makes another one in the form', (tester) async {
    final h = newcomer();
    h.api
      ..json('GET /me/workspaces', {
        'data': [workspaceJson()],
      })
      ..json('GET /accounts', {'data': <Object>[]});
    await h.pump(tester);
    expect(_welcome, findsNothing);
    await tester.tap(find.byKey(const Key('workspace-switcher')));
    await tester.pumpAndSettle();
    await tapVisible(tester, find.byKey(const Key('workspace-new')));
    expect(find.byType(CreateWorkspaceScreen), findsOneWidget);
  });

  group('when it goes wrong', () {
    /// What the API made, whether or not its answer arrived.
    late List<Map<String, dynamic>> made;

    Harness lossy(FutureOr<http.Response> Function(http.Request request, int attempt) answer) {
      made = [];
      final h = newcomer();
      final keys = <String>{};
      var attempt = 0;
      h.api
        ..on('GET /me/workspaces', (_) => FakeApi.jsonResponse({'data': made}))
        ..on(_complete, (request) {
          final response = answer(request, ++attempt);
          // As the API does: the same key makes nothing new.
          if (response is http.Response &&
              response.statusCode == 201 &&
              keys.add(request.headers['Idempotency-Key']!)) {
            made.add(workspaceJson(id: '01WS${made.length}', name: 'Mine'));
          }
          return response;
        });
      return h;
    }

    final ok = FakeApi.jsonResponse({'data': workspaceJson(id: '01WS0', name: 'Mine')}, 201);
    List<String?> keys(Harness h) => [for (final r in h.api.sent(_complete)) r.headers['Idempotency-Key']];

    testWidgets('what the API refuses is said, and can be corrected', (tester) async {
      final h = lossy((_, attempt) {
        return attempt > 1 ? ok : FakeApi.error(422, 'validation_failed', 'That name is not allowed.');
      });
      await h.pump(tester, small: true);
      await toReview(tester);
      await tapKey(tester, 'welcome-start');
      expect(find.text('That name is not allowed.'), findsOneWidget);
      expect(find.text(o('review.uncertain')), findsNothing);
      await tapKey(tester, 'welcome-start');
      expect(find.byType(ShellScreen), findsOneWidget);
    });

    testWidgets('an answer that is lost: the workspace is found, and not made twice', (tester) async {
      late final Harness h;
      h = lossy((_, _) {
        made.add(workspaceJson(id: '01WS0', name: 'Mine'));
        throw http.ClientException('the connection is gone');
      });
      await h.pump(tester);
      await toReview(tester);
      await tapKey(tester, 'welcome-start');
      expect(find.byType(ShellScreen), findsOneWidget);
      expect(find.text('Mine'), findsOneWidget);
      expect(h.api.sent(_complete), hasLength(1));
    });

    testWidgets('no connection at all: it says so, and finds the workspace at the next try', (tester) async {
      late final Harness h;
      h = lossy((_, _) {
        made.add(workspaceJson(id: '01WS0', name: 'Mine'));
        h.api.offline = true;
        throw http.ClientException('the connection is gone');
      });
      await h.pump(tester, small: true);
      await toReview(tester);
      await tapKey(tester, 'welcome-start');
      expect(find.text(text('error.network')), findsOneWidget);
      expect(find.text(o('review.uncertain')), findsOneWidget);
      // Also after other answers, which would be sent with another key.
      h.api.offline = false;
      await tapKey(tester, 'review-change');
      await tapKey(tester, 'review-purpose');
      await tapKey(tester, 'purpose-freelance');
      await tapKey(tester, 'welcome-start');
      expect(find.byType(ShellScreen), findsOneWidget);
      expect(h.api.sent(_complete), hasLength(1));
    });

    testWidgets('the same answers go out with the same key until the first try must be over', (tester) async {
      final h = lossy((_, attempt) {
        return switch (attempt) {
          1 => throw http.ClientException('the connection is gone'),
          2 => FakeApi.error(409, 'idempotency_in_progress', 'Still running.'),
          _ => ok,
        };
      });
      await h.pump(tester);
      await toReview(tester);
      await tapKey(tester, 'welcome-start');
      expect(find.text(o('review.uncertain')), findsOneWidget);
      h.now = h.now.add(const Duration(minutes: 1));
      await tapKey(tester, 'welcome-start');
      expect(find.text('Still running.'), findsOneWidget);
      // It never ended: a new key is needed now, or nobody would get any further.
      h.now = h.now.add(const Duration(minutes: 1));
      await tapKey(tester, 'welcome-start');
      expect(find.byType(ShellScreen), findsOneWidget);
      final [first, second, last] = keys(h);
      expect(second, first);
      expect(last, isNot(first));
    });

    testWidgets('while a try may still be running, other answers wait: nobody gets two', (tester) async {
      final h = lossy((_, attempt) => attempt == 1 ? throw http.ClientException('the connection is gone') : ok);
      await h.pump(tester, small: true);
      await toReview(tester);
      await tapKey(tester, 'welcome-start');
      // The names of the accounts are other ones in another language.
      await tester.tap(find.byKey(const Key('language-switch')));
      await tester.pumpAndSettle();
      await tapKey(tester, 'welcome-start');
      expect(h.api.sent(_complete), hasLength(1));
      expect(find.text(o('review.wait', language: 'en')), findsOneWidget);
      expect(find.text(o('review.uncertain', language: 'en')), findsNothing);
      expect(tester.takeException(), isNull);

      // The first answers again can go at once.
      await tester.tap(find.byKey(const Key('language-switch')));
      await tester.pumpAndSettle();
      await tapKey(tester, 'welcome-start');
      expect(find.byType(ShellScreen), findsOneWidget);
      expect(keys(h).toSet(), hasLength(1));
    });

    testWidgets('other answers go once the try must be over, and the last try counts', (tester) async {
      final h = lossy((_, attempt) => attempt < 3 ? throw http.ClientException('the connection is gone') : ok);
      await h.pump(tester);
      await toReview(tester);
      await tapKey(tester, 'welcome-start');
      h.now = h.now.add(const Duration(seconds: 100));
      await tapKey(tester, 'welcome-start');
      await tapKey(tester, 'review-change');
      await tapKey(tester, 'review-purpose');
      await tapKey(tester, 'purpose-freelance');
      h.now = h.now.add(const Duration(seconds: 100));
      await tapKey(tester, 'welcome-start');
      expect(find.text(o('review.wait')), findsOneWidget);
      expect(h.api.sent(_complete), hasLength(2));
      h.now = h.now.add(const Duration(seconds: 20));
      await tapKey(tester, 'welcome-start');
      expect(find.byType(ShellScreen), findsOneWidget);
      expect(h.api.lastBody(_complete)['purpose'], 'freelance');
      expect(keys(h).toSet(), hasLength(2));
    });

    testWidgets('an error of the API made nothing, and is repeated for its key: the next try has another', (
      tester,
    ) async {
      final h = lossy((_, attempt) => attempt > 1 ? ok : FakeApi.error(500, 'server_error', 'Broken.'));
      await h.pump(tester);
      await toReview(tester);
      await tapKey(tester, 'welcome-start');
      expect(find.text('Broken.'), findsOneWidget);
      expect(find.text(o('review.uncertain')), findsNothing);
      await tapKey(tester, 'welcome-start');
      expect(keys(h).toSet(), hasLength(2));
      expect(made, hasLength(1));
      expect(find.byType(ShellScreen), findsOneWidget);
    });

    testWidgets('nothing is sent twice, and there is no way back, while it is on its way', (tester) async {
      final answer = Completer<http.Response>();
      final h = lossy((_, _) => answer.future);
      await h.pump(tester);
      await toReview(tester);
      await tester.tap(_key('welcome-start'));
      await tester.pump();
      await tester.tap(_key('welcome-start'));
      await tester.binding.handlePopRoute();
      await tester.pump();
      expect(_step('review'), findsOneWidget);
      answer.complete(ok);
      await tester.pumpAndSettle();
      expect(h.api.sent(_complete), hasLength(1));
      expect(find.byType(ShellScreen), findsOneWidget);
    });
  });

  group('in own words', () {
    const everything = {
      'purpose': 'freelance',
      'name': null,
      'currency': 'EGP',
      'accounts': [
        {
          'type': 'bank',
          'name': 'CIB',
          'currency': 'EGP',
          'balance': {'amount': -50000, 'currency': 'EGP'},
        },
        {
          'type': 'bank',
          'name': 'Payoneer',
          'currency': 'USD',
          'balance': {'amount': 20000, 'currency': 'USD'},
        },
      ],
    };

    Future<void> say(WidgetTester tester, String words) async {
      await enter(tester, _key('claude-box'), words);
      await tapVisible(tester, find.byKey(const Key('claude-send')));
    }

    String inTheBox(WidgetTester tester) =>
        tester.widget<TextField>(find.byKey(const Key('claude-text'))).controller!.text;

    for (final language in ['ar', 'en']) {
      testWidgets('one sentence answers everything, after the user agreed ($language)', (tester) async {
        standStill(tester);
        final h = newcomer(language: language, claude: true)..api.json(_interpret, {'data': everything});
        await h.pump(tester, small: true);
        await say(tester, 'I am a freelance designer');
        expect(find.byType(ClaudeConsentCard), findsOneWidget);
        expect(h.api.sent(_interpret), isEmpty);
        expect(find.byKey(const Key('claude-photo')), findsNothing);
        await tapKey(tester, 'claude-agree');
        expect(h.api.lastBody(_interpret), {
          'question': 'purpose',
          'text': 'I am a freelance designer',
          'answers': {'purpose': null, 'name': null, 'currency': null, 'accounts': <Object>[]},
        });
        expect(_step('review'), findsOneWidget);
        expect(find.text(o('review.typed', language: language)), findsOneWidget);
        expect(find.text('-500'), findsOneWidget);
        expect(tester.takeException(), isNull);

        // What was said to be below zero can be taken back with the amount.
        await systemBack(tester);
        expect(find.byType(Switch), findsOneWidget);
        await tapKey(tester, 'welcome-next');
        await tapKey(tester, 'welcome-start');
        expect(h.api.lastBody(_complete), {...everything, 'was_typed': true});
        expect(find.byType(ShellScreen), findsOneWidget);
      });
    }

    testWidgets('only what was not said is asked', (tester) async {
      standStill(tester);
      final h = newcomer(claude: true, agreed: true);
      await h.pump(tester);
      h.api.json(_interpret, {
        'data': {
          ...everything,
          'currency': null,
          'accounts': [
            {'type': 'bank', 'name': 'CIB', 'currency': 'EGP', 'balance': null},
          ],
        },
      });
      await say(tester, 'freelancer, with CIB');
      expect(_step('currency'), findsOneWidget);
      await tapKey(tester, 'currency-EGP');
      expect(_step('balances'), findsOneWidget);
      // The answers so far go along with the next words, the name of the bank under its tile.
      await systemBack(tester);
      await systemBack(tester);
      expect(find.text('CIB'), findsOneWidget);
      await say(tester, '500 there');
      expect((h.api.lastBody(_interpret)['answers'] as Map)['accounts'], [
        {'type': 'bank', 'name': 'CIB', 'currency': 'EGP'},
      ]);
    });

    testWidgets('can be spoken, and the microphone closes with its question', (tester) async {
      final speech = FakeSpeech();
      final h = newcomer(claude: true, speech: speech);
      h.prefs.values['claude.voice_told'] = '1';
      await h.pump(tester, small: true);
      await tapKey(tester, 'claude-voice');
      speech.hear('My salary');
      await tester.pumpAndSettle();
      expect(inTheBox(tester), 'My salary');
      expect(tester.takeException(), isNull);
      await tapKey(tester, 'purpose-personal');
      expect(_step('accounts'), findsOneWidget);
      expect(speech.isOpen, isFalse);
      expect(_key('claude-voice'), findsOneWidget);
    });

    testWidgets('whoever would rather tap has the words back', (tester) async {
      final h = newcomer(claude: true);
      await h.pump(tester, small: true);
      await say(tester, 'My salary');
      await tapKey(tester, 'claude-refuse');
      expect(inTheBox(tester), 'My salary');
      await say(tester, 'My salary');
      await systemBack(tester);
      expect(find.byType(ClaudeConsentCard), findsNothing);
      expect(inTheBox(tester), 'My salary');
      expect(h.api.requests.where((r) => r.method != 'GET'), isEmpty);
    });

    testWidgets('an answer nobody waits for any more changes nothing', (tester) async {
      standStill(tester);
      final h = newcomer(claude: true, agreed: true);
      final answer = Completer<http.Response>();
      h.api.on(_interpret, (_) => answer.future);
      await h.pump(tester);
      await say(tester, 'My salary');
      expect(find.byType(ClaudeThinking), findsOneWidget);
      await systemBack(tester);
      expect(inTheBox(tester), 'My salary');
      await tapKey(tester, 'purpose-personal');
      answer.complete(FakeApi.jsonResponse({'data': everything}));
      await tester.pumpAndSettle();
      expect(_step('accounts'), findsOneWidget);
      expect(find.text('CIB, Payoneer'), findsNothing);
    });

    testWidgets('a failure gives the words back, and a lost agreement is asked for again', (tester) async {
      standStill(tester);
      final h = newcomer(claude: true, agreed: true);
      h.api.fails(_interpret, 503, 'ai_unavailable', message: 'Claude is busy.');
      await h.pump(tester, small: true);
      await say(tester, 'My salary');
      expect(find.text('Claude is busy.'), findsOneWidget);
      expect(inTheBox(tester), 'My salary');

      h.api.fails(_interpret, 403, 'ai_consent_required');
      await say(tester, 'My salary');
      expect(find.byType(ClaudeConsentCard), findsOneWidget);
      h.api.json(_interpret, {'data': everything});
      await tapKey(tester, 'claude-agree');
      expect(_step('review'), findsOneWidget);
    });

    testWidgets('words without an answer say so, and answers to other questions are kept', (tester) async {
      standStill(tester);
      final h = newcomer(claude: true, agreed: true);
      await h.pump(tester);
      h.api.json(_interpret, {
        'data': {'purpose': null, 'name': null, 'currency': null, 'accounts': <Object>[]},
      });
      await say(tester, 'Hello');
      expect(find.text(o('nothing_found')), findsOneWidget);
      expect(inTheBox(tester), 'Hello');
      h.api.json(_interpret, {
        'data': {...everything, 'purpose': null},
      });
      await say(tester, 'CIB and Payoneer');
      expect(find.text(o('still_open')), findsOneWidget);
      expect(inTheBox(tester), isEmpty);
      await tapKey(tester, 'purpose-personal');
      expect(_step('review'), findsOneWidget);
    });
  });
}
