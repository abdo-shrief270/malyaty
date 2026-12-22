import 'package:flutter/services.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';

import '../../core/api/api_failure.dart';
import '../../core/session/session_providers.dart';
import '../../core/widgets/widgets.dart';
import '../app_strings.dart';
import 'auth_scaffold.dart';
import 'forgot_password_screen.dart';
import 'register_screen.dart';

/// Sign in with `POST /auth/token`. When the account has two-factor authentication, the same screen asks for the
/// code from the authenticator app (or a recovery code) and finishes at `POST /auth/2fa/challenge`.
class SignInScreen extends ConsumerStatefulWidget {
  const SignInScreen({super.key});

  @override
  ConsumerState<SignInScreen> createState() => _SignInScreenState();
}

class _SignInScreenState extends ConsumerState<SignInScreen> {
  final _email = TextEditingController();
  final _password = TextEditingController();
  final _code = TextEditingController();

  /// Set once the password was accepted and the second factor is owed.
  String? _challenge;
  bool _useRecoveryCode = false;
  bool _busy = false;
  Object? _error;

  @override
  void dispose() {
    _email.dispose();
    _password.dispose();
    _code.dispose();
    super.dispose();
  }

  Future<void> _run(Future<void> Function() action) async {
    setState(() {
      _busy = true;
      _error = null;
    });
    try {
      await action();
    } on ApiFailure catch (failure) {
      if (!mounted) return;
      setState(() => _error = failure);
      // An expired challenge cannot be answered any more: back to the password.
      if (failure.code == 'two_factor_challenge_expired') _backToPassword(keepError: true);
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  Future<void> _signIn() async {
    final email = _email.text.trim();
    final local = <String, String>{
      if (email.isEmpty) 'email': context.t('validation.required'),
      if (_password.text.isEmpty) 'password': context.t('validation.required'),
    };
    if (local.isNotEmpty) {
      setState(() => _error = localValidation(local));
      return;
    }
    await _run(() async {
      final challenge = await ref.read(sessionProvider.notifier).signIn(email: email, password: _password.text);
      if (challenge != null && mounted) setState(() => _challenge = challenge);
    });
  }

  Future<void> _answer() async {
    final code = _code.text.trim();
    if (code.isEmpty) {
      setState(() => _error = localValidation({'code': context.t('validation.required')}));
      return;
    }
    await _run(
      () => ref
          .read(sessionProvider.notifier)
          .answerChallenge(
            _challenge!,
            code: _useRecoveryCode ? null : code,
            recoveryCode: _useRecoveryCode ? code : null,
          ),
    );
  }

  void _backToPassword({bool keepError = false}) {
    setState(() {
      _challenge = null;
      _useRecoveryCode = false;
      _code.clear();
      _password.clear();
      if (!keepError) _error = null;
    });
  }

  @override
  Widget build(BuildContext context) {
    return _challenge == null ? _passwordStep(context) : _codeStep(context);
  }

  Widget _passwordStep(BuildContext context) {
    return AuthScaffold(
      title: context.t('auth.sign_in'),
      intro: context.t('app.tagline'),
      children: [
        AutofillGroup(
          child: Column(
            children: [
              AppTextField(
                key: const Key('sign-in-email'),
                controller: _email,
                label: context.t('auth.email'),
                error: fieldError(_error, 'email'),
                keyboardType: TextInputType.emailAddress,
                textInputAction: TextInputAction.next,
                autofillHints: const [AutofillHints.username, AutofillHints.email],
                leftToRight: true,
              ),
              const SizedBox(height: AppSpacing.lg),
              AppTextField(
                key: const Key('sign-in-password'),
                controller: _password,
                label: context.t('auth.password'),
                error: fieldError(_error, 'password'),
                password: true,
                textInputAction: TextInputAction.done,
                autofillHints: const [AutofillHints.password],
                onSubmitted: (_) => _signIn(),
              ),
            ],
          ),
        ),
        FormError(_error, fields: const ['email', 'password']),
        const SizedBox(height: AppSpacing.xl),
        AppButton(
          key: const Key('sign-in-submit'),
          label: context.t('auth.sign_in'),
          loading: _busy,
          onPressed: _signIn,
        ),
        const SizedBox(height: AppSpacing.sm),
        AppButton(
          key: const Key('sign-in-forgot'),
          label: context.t('auth.forgot_link'),
          kind: AppButtonKind.text,
          onPressed: () =>
              Navigator.of(context)
                  .push(MaterialPageRoute<void>(builder: (_) => ForgotPasswordScreen(email: _email.text.trim()))),
        ),
        const SizedBox(height: AppSpacing.sm),
        AppButton(
          key: const Key('sign-in-register'),
          label: context.t('auth.register_link'),
          kind: AppButtonKind.secondary,
          onPressed: () => Navigator.of(context).push(MaterialPageRoute<void>(builder: (_) => const RegisterScreen())),
        ),
      ],
    );
  }

  Widget _codeStep(BuildContext context) {
    return AuthScaffold(
      title: context.t('auth.two_factor_title'),
      intro: context.t(_useRecoveryCode ? 'auth.two_factor_recovery_intro' : 'auth.two_factor_intro'),
      children: [
        AppTextField(
          key: const Key('sign-in-code'),
          controller: _code,
          label: context.t(_useRecoveryCode ? 'auth.recovery_code' : 'auth.code'),
          error: fieldError(_error, _useRecoveryCode ? 'recovery_code' : 'code') ?? fieldError(_error, 'code'),
          keyboardType: _useRecoveryCode ? TextInputType.text : TextInputType.number,
          inputFormatters: _useRecoveryCode ? null : [FilteringTextInputFormatter.digitsOnly],
          maxLength: _useRecoveryCode ? 64 : 6,
          autofillHints: _useRecoveryCode ? null : const [AutofillHints.oneTimeCode],
          textInputAction: TextInputAction.done,
          autofocus: true,
          leftToRight: true,
          onSubmitted: (_) => _answer(),
        ),
        FormError(_error, fields: const ['code', 'recovery_code']),
        const SizedBox(height: AppSpacing.xl),
        AppButton(
          key: const Key('sign-in-verify'),
          label: context.t('auth.verify'),
          loading: _busy,
          onPressed: _answer,
        ),
        const SizedBox(height: AppSpacing.sm),
        AppButton(
          key: const Key('sign-in-toggle-recovery'),
          label: context.t(_useRecoveryCode ? 'auth.use_code' : 'auth.use_recovery_code'),
          kind: AppButtonKind.text,
          onPressed: () => setState(() {
            _useRecoveryCode = !_useRecoveryCode;
            _code.clear();
            _error = null;
          }),
        ),
        AppButton(label: context.t('common.back'), kind: AppButtonKind.text, onPressed: _backToPassword),
      ],
    );
  }
}
