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
  Object? _error;

  /// The accounts whose field holds text that is no amount. It goes with the field.
  final _unreadable = <int>{};

  void _show(OnboardingStep step) => setState(() {
    _wanted = step;
    _unreadable.clear();
    _checked = false;
    _error = null;
  });

  void _goOn() => _show(ref.read(onboardingProvider).open);

  void _goBack() {
    // What was sent cannot be taken back.
    if (_busy) return;
    final draft = ref.read(onboardingProvider);
    if (draft.before(_shown(draft)) case final before?) _show(before);
  }

  /// The question on the screen: an answer that was changed can put another one before it.
  OnboardingStep _shown(Draft draft) => draft.canShow(_wanted) ? _wanted : draft.open;

  Future<void> _start() async {
    setState(() {
      _busy = true;
      _error = null;
    });
    try {
      await ref.read(onboardingProvider.notifier).complete(context.strings);
    } on ApiFailure catch (failure) {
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

    final (Widget question, List<Widget> bottom) = switch (step) {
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
          FormError(_error),
          if (_error != null && answers.isUnsure)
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
      canPop: at == 0,
      onPopInvokedWithResult: (didPop, _) => didPop ? null : _goBack(),
      child: Scaffold(
        body: SafeArea(
          child: Column(
            children: [
              Padding(
                padding: const EdgeInsetsDirectional.fromSTEB(AppSpacing.gutter, AppSpacing.sm, AppSpacing.sm, 0),
                child: Row(
                  children: [
                    if (at == 0) const AppMark() else BackButton(onPressed: _goBack),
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
                  key: ValueKey('welcome-${step.name}'),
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
                        context.t('onboarding.${step.name}.text'),
                        style: AppText.body.copyWith(color: AppColors.muted),
                      ),
                      const SectionGap(),
                      question,
                      if (at == 0) ...[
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
