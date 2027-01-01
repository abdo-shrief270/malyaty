import 'dart:async';

import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';

import '../../../app/app_strings.dart';
import '../../../app/locale_controller.dart';
import '../../../app/settings/accept_invitation_screen.dart';
import '../../../core/api/api_failure.dart';
import '../../../core/privacy/balance_visibility.dart';
import '../../../core/session/session_providers.dart';
import '../../../core/widgets/widgets.dart';
import '../../ai/ai_feature.dart';
import '../domain/draft.dart';
import 'onboarding_controller.dart';
import 'parts.dart';
import 'questions.dart';
import 'review.dart';

/// The first minute of somebody without a workspace: one question at a time, and one approval at the end. A tap asks
/// nothing of the API. The phone's back button goes to the question before; the answers wait in [onboardingProvider].
/// Once the workspace is there, the root of the app shows its home page in the place of this one.
class WelcomeScreen extends ConsumerStatefulWidget {
  const WelcomeScreen({super.key});

  @override
  ConsumerState<WelcomeScreen> createState() => _WelcomeScreenState();
}

class _WelcomeScreenState extends ConsumerState<WelcomeScreen> {
  late OnboardingStep _wanted = ref.read(onboardingProvider).open;

  /// The answers are on their way.
  bool _busy = false;

  /// Somebody pressed "next": what is missing says so.
  bool _checked = false;

  /// A failure, or [TooSoonToChange].
  Object? _error;

  final _words = TextEditingController();
  final _boxKey = GlobalKey();

  /// What was typed and is being read by Claude, or waits for the agreement to that.
  String? _sent;
  bool _reading = false;

  /// A failure, or the key of what to say about the answer.
  Object? _wordsError;

  /// Counts what was sent, so that an answer nobody waits for any more is left alone.
  int _readings = 0;

  /// The accounts whose field holds text that is no amount. It goes with the field.
  final _unreadable = <int>{};

  @override
  void dispose() {
    _words.dispose();
    super.dispose();
  }

  void _show(OnboardingStep step) => setState(() {
    _wanted = step;
    _wordsError = null;
    _unreadable.clear();
    _checked = false;
    _error = null;
  });

  void _goOn() => _show(ref.read(onboardingProvider).open);

  void _goBack() {
    // What was sent cannot be taken back.
    if (_busy) return;
    if (_sent != null) return _takeBack();
    final draft = ref.read(onboardingProvider);
    if (draft.before(_shown(draft)) case final before?) _show(before);
  }

  /// The question on the screen: an answer that was changed can put another one before it.
  OnboardingStep _shown(Draft draft) => draft.canShow(_wanted) ? _wanted : draft.open;

  /// The words go to Claude, once the user has agreed to that.
  void _send(String words) {
    setState(() {
      _sent = words;
      _wordsError = null;
    });
    _words.clear();
    if (ref.read(claudeProvider).value?.hasAgreed ?? false) unawaited(_read());
  }

  /// The words are in their box again, and what Claude makes of them does not count any more.
  void _takeBack([Object? error]) {
    _words.text = _sent ?? _words.text;
    setState(() {
      _readings++;
      _sent = null;
      _reading = false;
      _wordsError = error;
    });
    _showBox();
  }

  /// The box is far down on a small phone, and what went wrong stands under it.
  void _showBox() => WidgetsBinding.instance.addPostFrameCallback((_) {
    final box = _boxKey.currentContext;
    if (box != null) unawaited(Scrollable.ensureVisible(box, alignment: 0.5));
  });

  Future<void> _read() async {
    final answers = ref.read(onboardingProvider.notifier);
    final strings = context.strings;
    final question = _shown(ref.read(onboardingProvider));
    final reading = ++_readings;
    bool isWanted() => mounted && reading == _readings;
    setState(() => _reading = true);
    try {
      final found = await answers.interpret(strings, question, _sent!);
      if (!isWanted()) return;
      final isNew = answers.fill(strings, found);
      final isOpen = ref.read(onboardingProvider).open == question;
      if (isOpen && !isNew) return _takeBack('onboarding.nothing_found');
      setState(() {
        _sent = null;
        _reading = false;
      });
      _goOn();
      // Something was said, but about other questions.
      if (isOpen) {
        setState(() => _wordsError = 'onboarding.still_open');
        _showBox();
      }
    } on ApiFailure catch (failure) {
      if (!isWanted()) return;
      if (failure.code != 'ai_consent_required') return _takeBack(failure);
      ref.read(claudeLoaderProvider.notifier).forget();
      setState(() => _reading = false);
    }
  }

  Future<void> _start() async {
    setState(() {
      _busy = true;
      _error = null;
    });
    try {
      await ref.read(onboardingProvider.notifier).complete(context.strings);
    } on Exception catch (failure) {
      if (mounted) setState(() => _error = failure);
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  Future<void> _switchLanguage(String code) async {
    ref.read(localeProvider.notifier).set(Locale(code));
    try {
      // The account speaks it too: the workspace takes its language from there.
      await ref.read(sessionProvider.notifier).updateProfile(locale: code);
    } on ApiFailure {
      // The app speaks it already; the account follows the next time this is saved.
    }
  }

  void _openInvitation() =>
      unawaited(Navigator.of(context).push(MaterialPageRoute<void>(builder: (_) => const AcceptInvitationScreen())));

  @override
  Widget build(BuildContext context) {
    final draft = ref.watch(onboardingProvider);
    final answers = ref.read(onboardingProvider.notifier);
    final step = _shown(draft);
    final at = draft.steps.indexOf(step);
    final other = context.strings.languageCode == 'ar' ? 'en' : 'ar';

    final canType =
        (step == OnboardingStep.purpose || step == OnboardingStep.accounts) && ref.watch(claudeAvailableProvider);

    final (Widget question, List<Widget> bottom) = switch (step) {
      _ when _sent != null => (_reads(context), const <Widget>[]),
      OnboardingStep.purpose => (
        PurposeQuestion(
          onPicked: (purpose) {
            answers.choosePurpose(purpose);
            _goOn();
          },
        ),
        const <Widget>[],
      ),
      OnboardingStep.name => (NameQuestion(checked: _checked, onSubmitted: _saveName), [_next(_saveName)]),
      OnboardingStep.accounts => (
        const AccountsQuestion(),
        [
          AppButton(
            key: const Key('welcome-next'),
            label: context.t(draft.accounts.isEmpty ? 'onboarding.accounts.none' : 'onboarding.next'),
            kind: draft.accounts.isEmpty ? AppButtonKind.secondary : AppButtonKind.primary,
            onPressed: () {
              answers.accountsDone();
              _goOn();
            },
          ),
        ],
      ),
      OnboardingStep.currency => (
        CurrencyQuestion(
          onPicked: (code) {
            answers.chooseCurrency(code);
            _goOn();
          },
        ),
        const <Widget>[],
      ),
      OnboardingStep.balances => (
        BalancesQuestion(
          checked: _checked,
          unreadable: _unreadable,
          onSkip: () {
            answers.balancesDone(skip: true);
            _goOn();
          },
        ),
        [_next(_saveBalances)],
      ),
      OnboardingStep.review => (
        Review(onChange: _busy ? null : _show),
        [
          if (_error is TooSoonToChange)
            Semantics(liveRegion: true, child: StatusText(context.t('onboarding.review.wait')))
          else
            FormError(_error),
          if (_error is ApiFailure && answers.isUnsure)
            Text(context.t('onboarding.review.uncertain'), style: AppText.caption),
          if (_error != null) const SizedBox(height: AppSpacing.md),
          AppButton(
            key: const Key('welcome-start'),
            label: context.t('onboarding.review.start'),
            loading: _busy,
            onPressed: _start,
          ),
        ],
      ),
    };

    return PopScope(
      canPop: at == 0 && _sent == null,
      onPopInvokedWithResult: (didPop, _) => didPop ? null : _goBack(),
      child: Scaffold(
        body: SafeArea(
          child: Column(
            children: [
              Padding(
                padding: const EdgeInsetsDirectional.fromSTEB(AppSpacing.gutter, AppSpacing.sm, AppSpacing.sm, 0),
                child: Row(
                  children: [
                    if (at == 0 && _sent == null)
                      const AppMark(size: AppSpacing.touch)
                    else
                      BackButton(onPressed: _goBack),
                    const Spacer(),
                    if (step == OnboardingStep.review && ref.watch(balanceHiddenProvider)) const BalanceToggleButton(),
                    // Each language is named in its own words, so it is found by someone who cannot read the other.
                    AppButton(
                      key: const Key('language-switch'),
                      label: context.t('language.$other'),
                      kind: AppButtonKind.text,
                      expand: false,
                      onPressed: () => _switchLanguage(other),
                    ),
                  ],
                ),
              ),
              Expanded(
                // Not a lazy list: a field that scrolls out of sight keeps what is typed in it.
                child: SingleChildScrollView(
                  key: ValueKey('welcome-${_sent == null ? step.name : 'words'}'),
                  padding: const EdgeInsetsDirectional.fromSTEB(
                    AppSpacing.gutter,
                    AppSpacing.md,
                    AppSpacing.gutter,
                    AppSpacing.xl,
                  ),
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.stretch,
                    children: [
                      QuestionProgress(
                        at: at,
                        of: draft.steps.length,
                        label: context.t('onboarding.progress', {'at': at + 1, 'of': draft.steps.length}),
                      ),
                      const SectionGap(),
                      Semantics(
                        header: true,
                        // Another question is read out when it comes.
                        liveRegion: true,
                        child: Text(context.t('onboarding.${step.name}.title'), style: AppText.pageTitle),
                      ),
                      Text(
                        context.t(
                          step == OnboardingStep.review && draft.wasTyped
                              ? 'onboarding.review.typed'
                              : 'onboarding.${step.name}.text',
                        ),
                        style: AppText.body.copyWith(color: AppColors.muted),
                      ),
                      const SectionGap(),
                      question,
                      if (canType && _sent == null) ..._box(context, step),
                      if (at == 0 && _sent == null) ...[
                        const SectionGap(),
                        AppButton(
                          key: const Key('welcome-invitation'),
                          label: context.t('invite.have_one'),
                          kind: AppButtonKind.text,
                          onPressed: _openInvitation,
                        ),
                        AppButton(
                          key: const Key('welcome-sign-out'),
                          label: context.t('auth.sign_out'),
                          kind: AppButtonKind.text,
                          onPressed: () => ref.read(sessionProvider.notifier).signOut(),
                        ),
                      ],
                    ],
                  ),
                ),
              ),
              if (bottom.isNotEmpty)
                Padding(
                  padding: const EdgeInsetsDirectional.fromSTEB(
                    AppSpacing.gutter,
                    AppSpacing.sm,
                    AppSpacing.gutter,
                    AppSpacing.lg,
                  ),
                  child: Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: bottom),
                ),
            ],
          ),
        ),
      ),
    );
  }

  List<Widget> _box(BuildContext context, OnboardingStep step) => [
    const SectionGap(),
    if (step == OnboardingStep.purpose) ...[
      Text(context.t('onboarding.or'), style: AppText.caption),
      const SizedBox(height: AppSpacing.sm),
    ],
    KeyedSubtree(
      key: _boxKey,
      child: ClaudeBox(
        // One for each question: another question closes the microphone. The words stay.
        key: ValueKey(step),
        controller: _words,
        placeholder: context.t('onboarding.${step.name}.placeholder'),
        label: context.t('onboarding.or'),
        maxLength: 1000,
        withVoice: true,
        onSend: _send,
      ),
    ),
    if (_wordsError case final String said)
      Padding(
        padding: const EdgeInsetsDirectional.only(top: AppSpacing.md),
        child: Semantics(liveRegion: true, child: StatusText(context.t(said), key: const Key('welcome-said'))),
      )
    else
      FormError(_wordsError),
  ];

  Widget _reads(BuildContext context) => Column(
    crossAxisAlignment: CrossAxisAlignment.stretch,
    children: [
      ClaudeBubble(text: _sent!),
      const SizedBox(height: AppSpacing.lg),
      if (_reading)
        ClaudeThinking(text: context.t('onboarding.reading'))
      else
        ClaudeConsentCard(
          agreeLabel: context.t('onboarding.agree'),
          refuseLabel: context.t('onboarding.use_buttons'),
          onAgreed: _read,
          onRefused: _takeBack,
        ),
    ],
  );

  Widget _next(VoidCallback onPressed) =>
      AppButton(key: const Key('welcome-next'), label: context.t('onboarding.next'), onPressed: onPressed);

  void _saveName() {
    if (ref.read(onboardingProvider).name.trim().isEmpty) return setState(() => _checked = true);
    _goOn();
  }

  void _saveBalances() {
    if (_unreadable.isNotEmpty) return setState(() => _checked = true);
    ref.read(onboardingProvider.notifier).balancesDone(skip: false);
    _goOn();
  }
}
