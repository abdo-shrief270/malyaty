import 'dart:async';
import 'dart:io';

import 'package:flutter_test/flutter_test.dart';
import 'package:malyaty/app/app_strings.dart';
import 'package:malyaty/app/feature.dart';
import 'package:malyaty/app/feature_registry.dart';
import 'package:malyaty/core/widgets/widgets.dart';
import 'package:malyaty/features/ai/ai_feature.dart';
import 'package:malyaty/features/ai/l10n/strings_ar.dart';
import 'package:malyaty/features/ai/l10n/strings_en.dart';
import 'package:material_ui/material_ui.dart';

import '../../support/harness.dart';
import 'support.dart';

final _more = find.byKey(const ValueKey('nav-\u0000more'));
final _row = find.byKey(const Key('more-claude'));

Future<(Harness, FakeClaude)> _openMore(
  WidgetTester tester, {
  bool available = true,
  bool agreed = false,
  bool agreedBefore = false,
  int version = claudeTextVersion,
  String language = 'ar',
}) async {
  final h = Harness(features: [aiFeature], language: language);
  final claude = FakeClaude(h.api, available: available, agreed: agreed, agreedBefore: agreedBefore, version: version);
  await h.pump(tester, small: true);
  await tester.tap(_more);
  await tester.pumpAndSettle();
  return (h, claude);
}

/// A page with a box, as a feature uses it.
class _Page extends StatefulWidget {
  const _Page({this.pending = false, this.onPhoto, this.photo, this.withVoice = false});

  final bool pending;
  final VoidCallback? onPhoto;
  final Widget? photo;
  final bool withVoice;

  @override
  State<_Page> createState() => _PageState();
}

class _PageState extends State<_Page> {
  final text = TextEditingController();
  final sent = <String>[];

  @override
  Widget build(BuildContext context) => Scaffold(
    body: Center(
      child: ClaudeBox(
        controller: text,
        placeholder: 'Tell Claude',
        pending: widget.pending,
        onPhoto: widget.onPhoto,
        photo: widget.photo,
        withVoice: widget.withVoice,
        onSend: sent.add,
      ),
    ),
  );
}

Future<_PageState> _box(WidgetTester tester, _Page page, {FakeSpeech? speech, String language = 'ar'}) async {
  final h = AiHarness(speech: speech, language: language);
  await h.pump(tester, small: true);
  unawaited(Navigator.of(tester.element(_more)).push(MaterialPageRoute<void>(builder: (_) => page)));
  await tester.pumpAndSettle();
  return tester.state(find.byType(_Page));
}

void main() {
  test('is registered with the same keys and placeholders in both languages', () {
    expect(featureRegistry, contains(aiFeature));
    Set<String> placeholders(String text) => RegExp(r'\{(\w+)\}').allMatches(text).map((m) => m.group(1)!).toSet();
    expect(aiAr.keys.toSet(), aiEn.keys.toSet());
    final sources = Directory('lib/features/ai')
        .listSync(recursive: true)
        .whereType<File>()
        .where((f) => !f.path.contains('l10n'))
        .map((f) => f.readAsStringSync())
        .join('\n');
    final used = RegExp(r"'(claude(?:\.[a-z0-9_]+)+)'").allMatches(sources).map((m) => m.group(1)!).toSet();
    // Put together from what went wrong.
    expect(
      {...used, for (final problem in SpeechProblem.values) 'claude.voice.${problem.name}'},
      {
        ...aiAr.keys,
        // What this phone remembers, and no string.
        'claude.voice_told',
      },
    );
    for (final key in aiAr.keys) {
      expect(placeholders(aiAr[key]!), placeholders(aiEn[key]!), reason: key);
      expect(AppStrings.values['ar'], isNot(contains(key)));
    }
  });

  test('has the words of the version the API asks for', () {
    final config = File('../api/app/Modules/Ai/config/ai.php').readAsStringSync();
    expect(config, contains("'consent_version' => $claudeTextVersion,"));
  });

  test('a text is read the way its first letter is', () {
    expect(writtenDirection('500 للإنترنت'), TextDirection.rtl);
    expect(writtenDirection('500 for النت'), TextDirection.ltr);
    expect(writtenDirection('500'), isNull);
  });

  group('the page under "More"', () {
    testWidgets('asks for the agreement, and takes it back after a question', (tester) async {
      final (h, _) = await _openMore(tester);
      await tapVisible(tester, _row);
      expect(find.text(c('claude.settings.not_agreed')), findsOneWidget);
      await tapVisible(tester, find.byKey(const Key('claude-agree')));
      expect(h.api.lastBody('PUT /me/ai/consent'), {'version': claudeTextVersion});
      expect(h.api.sent('PUT /me/ai/consent').single.headers, isNot(contains('X-Workspace-Id')));
      expect(find.byKey(const Key('claude-agreed')), findsOneWidget);
      expect(find.textContaining('20 ديسمبر 2026'), findsOneWidget);

      await tapVisible(tester, find.byKey(const Key('claude-stop')));
      expect(h.api.sent('DELETE /me/ai/consent'), isEmpty);
      await tester.tap(find.widgetWithText(AppButton, c('claude.settings.stop')).last);
      await tester.pumpAndSettle();
      expect(h.api.sent('DELETE /me/ai/consent'), hasLength(1));
      expect(find.text(c('claude.settings.stopped')), findsOneWidget);
      expect(find.byKey(const Key('claude-consent')), findsOneWidget);
    });

    testWidgets('"Not now" leaves it', (tester) async {
      final (h, _) = await _openMore(tester, language: 'en');
      await tapVisible(tester, _row);
      await tapVisible(tester, find.byKey(const Key('claude-refuse')));
      expect(find.byKey(const Key('claude-consent')), findsNothing);
      expect(h.api.sent('PUT /me/ai/consent'), isEmpty);
    });

    testWidgets('is not there without a key', (tester) async {
      await _openMore(tester, available: false);
      await scrollTo(tester, find.byKey(const Key('more-language')));
      expect(_row, findsNothing);
    });

    testWidgets('asks again who agreed to an older text', (tester) async {
      final (h, _) = await _openMore(tester, agreedBefore: true);
      await tapVisible(tester, _row);
      expect(find.text(c('claude.consent.again')), findsOneWidget);
      expect(find.text(c('claude.settings.not_agreed')), findsNothing);
      await tapVisible(tester, find.byKey(const Key('claude-agree')));
      expect(h.api.lastBody('PUT /me/ai/consent'), {'version': claudeTextVersion});
      expect(find.byKey(const Key('claude-agreed')), findsOneWidget);
    });

    testWidgets('lets who agreed to an older text delete their chats instead', (tester) async {
      final (h, _) = await _openMore(tester, agreedBefore: true, language: 'en');
      await tapVisible(tester, _row);
      await tapVisible(tester, find.byKey(const Key('claude-stop')));
      await tester.tap(find.widgetWithText(AppButton, c('claude.settings.stop', language: 'en')).last);
      await tester.pumpAndSettle();
      expect(h.api.sent('DELETE /me/ai/consent'), hasLength(1));
      expect(find.byKey(const Key('claude-again')), findsNothing);
      expect(find.byKey(const Key('claude-stop')), findsNothing);
      expect(find.text(c('claude.settings.not_agreed', language: 'en')), findsOneWidget);
    });

    testWidgets('does not let anybody agree to words this app does not have', (tester) async {
      await _openMore(tester, agreedBefore: true, version: claudeTextVersion + 1);
      await tapVisible(tester, _row);
      expect(find.byKey(const Key('claude-text-old')), findsOneWidget);
      expect(find.byKey(const Key('claude-agree')), findsNothing);
    });

    testWidgets('learns of a newer text when it is refused', (tester) async {
      final (h, claude) = await _openMore(tester);
      await tapVisible(tester, _row);
      claude.consent = consentJson(version: claudeTextVersion + 1);
      h.api.fails('PUT /me/ai/consent', 409, 'ai_consent_outdated', details: {'version': claudeTextVersion + 1});
      await tapVisible(tester, find.byKey(const Key('claude-agree')));
      expect(find.byKey(const Key('claude-text-old')), findsOneWidget);
    });
  });

  testWidgets('the agreement is forgotten when the API says so, and Claude stays offered', (tester) async {
    final h = Harness(features: [aiFeature]);
    FakeClaude(h.api, agreed: true);
    await h.pump(tester);
    final states = <bool?>[];
    h.container.listen(claudeProvider, (_, now) => states.add(now.value?.hasAgreed), fireImmediately: true);
    await tester.pumpAndSettle();
    expect(states.last, isTrue);
    h.container.read(claudeLoaderProvider.notifier).forget();
    await tester.pump();
    expect(states.last, isFalse);
    expect(h.container.read(claudeAvailableProvider), isTrue);
  });

  group('the box', () {
    testWidgets('sends the words with the button and with the keyboard, and nothing empty', (tester) async {
      final page = await _box(tester, const _Page());
      await tester.tap(find.byKey(const Key('claude-send')));
      expect(page.sent, isEmpty);
      await tester.enterText(find.byKey(const Key('claude-text')), '  دفعت 500  ');
      await tester.tap(find.byKey(const Key('claude-send')));
      await tester.testTextInput.receiveAction(TextInputAction.send);
      expect(page.sent, ['دفعت 500', 'دفعت 500']);
      expect(find.byKey(const Key('claude-photo')), findsNothing);
    });

    testWidgets('sends nothing while an answer is on its way', (tester) async {
      final page = await _box(tester, const _Page(pending: true));
      await tester.enterText(find.byKey(const Key('claude-text')), 'And taxi');
      await tester.testTextInput.receiveAction(TextInputAction.send);
      await tester.tap(find.byKey(const Key('claude-send')));
      expect(page.sent, isEmpty);
    });

    testWidgets('sends a photo without words', (tester) async {
      final page = await _box(tester, _Page(onPhoto: () {}, photo: const SizedBox.square(dimension: 40)));
      expect(find.byKey(const Key('claude-photo')), findsOneWidget);
      await tester.tap(find.byKey(const Key('claude-send')));
      expect(page.sent, ['']);
    });
  });

  group('speaking', () {
    final voice = find.byKey(const Key('claude-voice'));
    final stop = find.byKey(const Key('claude-voice-stop'));

    Future<_PageState> start(WidgetTester tester, FakeSpeech speech, {String language = 'ar', String? typed}) async {
      final page = await _box(tester, const _Page(withVoice: true), speech: speech, language: language);
      if (typed != null) page.text.text = typed;
      await tester.tap(voice);
      await tester.pumpAndSettle();
      if (find.text(c('claude.voice.first', language: language)).evaluate().isNotEmpty) {
        expect(speech.isOpen, isFalse);
        await tester.tap(find.text(c('claude.voice.first_go', language: language)));
        await tester.pumpAndSettle();
      }
      return page;
    }

    testWidgets('says once who may process the sound, then fills the box and sends nothing', (tester) async {
      final speech = FakeSpeech();
      final page = await start(tester, speech, typed: 'اليوم');
      expect(speech.languages, ['ar']);
      expect(find.text(c('claude.voice.listening')), findsOneWidget);
      speech.hear('دفعت');
      await tester.pump();
      speech.hear('دفعت خمسين للتاكسي');
      await tester.pump();
      expect(page.text.text, 'اليوم دفعت خمسين للتاكسي');
      await tester.tap(stop);
      await tester.pumpAndSettle();
      expect(speech.stopped, 1);
      expect(find.byKey(const Key('claude-voice-note')), findsNothing);
      expect(page.sent, isEmpty);

      // The second time it listens at once.
      await tester.tap(voice);
      await tester.pumpAndSettle();
      expect(speech.languages, hasLength(2));
      speech.hear('وقهوة');
      await tester.pump();
      expect(page.text.text, 'اليوم دفعت خمسين للتاكسي وقهوة');
    });

    testWidgets('"Cancel" at the first question opens nothing, and it asks again', (tester) async {
      final speech = FakeSpeech();
      await _box(tester, const _Page(withVoice: true), speech: speech);
      for (var i = 0; i < 2; i++) {
        await tester.tap(voice);
        await tester.pumpAndSettle();
        await tester.tap(find.text(text('common.cancel')));
        await tester.pumpAndSettle();
      }
      expect(speech.languages, isEmpty);
    });

    testWidgets('typing or leaving the app closes the microphone and keeps the words', (tester) async {
      final speech = FakeSpeech();
      final page = await start(tester, speech, language: 'en');
      speech.hear('Taxi 50');
      await tester.pump();
      await tester.enterText(find.byKey(const Key('claude-text')), 'Taxi 60');
      await tester.pumpAndSettle();
      expect(speech.isOpen, isFalse);
      expect(voice, findsOneWidget);
      expect(page.text.text, 'Taxi 60');

      await tester.tap(voice);
      await tester.pumpAndSettle();
      expect(speech.isOpen, isTrue);
      await background(tester);
      await tester.pump();
      expect(speech.isOpen, isFalse);
      await foreground(tester);
      expect(page.text.text, 'Taxi 60');
      expect(voice, findsOneWidget);
    });

    testWidgets('says why there are no words', (tester) async {
      final speech = FakeSpeech();
      await start(tester, speech);
      await speech.end();
      await tester.pumpAndSettle();
      expect(find.text(c('claude.voice.nothing')), findsOneWidget);
      for (final problem in SpeechProblem.values) {
        await tester.tap(voice);
        await tester.pumpAndSettle();
        speech.fail(problem);
        await tester.pumpAndSettle();
        expect(find.text(c('claude.voice.${problem.name}')), findsOneWidget);
        expect(voice, findsOneWidget);
      }
    });

    testWidgets('is not offered where the phone cannot', (tester) async {
      await _box(tester, const _Page(withVoice: true));
      expect(voice, findsNothing);
    });
  });

  test('the row belongs to the user, not to the workspace', () {
    expect(aiFeature.settingsSections.single.group, SettingsGroup.account);
    expect(aiFeature.settingsSections.single.permission, isNull);
  });
}
