import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';

import '../../core/api/api_failure.dart';
import '../../core/session/session_providers.dart';
import '../../core/widgets/widgets.dart';
import '../app_strings.dart';
import 'auth_scaffold.dart';

/// Create an account (`POST /auth/register`). The answer signs this phone in; the API sends the email with the
/// confirmation link, and the app then shows "confirm your email".
class RegisterScreen extends ConsumerStatefulWidget {
  const RegisterScreen({super.key});

  @override
  ConsumerState<RegisterScreen> createState() => _RegisterScreenState();
}

class _RegisterScreenState extends ConsumerState<RegisterScreen> {
  final _name = TextEditingController();
  final _email = TextEditingController();
  final _password = TextEditingController();
  bool _busy = false;
  Object? _error;

  static const _fields = ['name', 'email', 'password'];

  @override
  void dispose() {
    _name.dispose();
    _email.dispose();
    _password.dispose();
    super.dispose();
  }

  Future<void> _register() async {
    final name = _name.text.trim();
    final email = _email.text.trim();
    final local = <String, String>{
      if (name.isEmpty) 'name': context.t('validation.required'),
      if (email.isEmpty)
        'email': context.t('validation.required')
      else if (!email.contains('@'))
        'email': context.t('validation.email'),
      if (_password.text.length < 8) 'password': context.t('validation.password_min'),
    };
    if (local.isNotEmpty) {
      setState(() => _error = localValidation(local));
      return;
    }
    setState(() {
      _busy = true;
      _error = null;
    });
    try {
      // On success the session changes and the app leaves this screen by itself.
      await ref.read(sessionProvider.notifier).register(name: name, email: email, password: _password.text);
    } on ApiFailure catch (failure) {
      if (mounted) setState(() => _error = failure);
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    return AuthScaffold(
      title: context.t('auth.register'),
      intro: context.t('auth.register_intro'),
      canPop: true,
      children: [
        AutofillGroup(
          child: Column(
            children: [
              AppTextField(
                key: const Key('register-name'),
                controller: _name,
                label: context.t('auth.name'),
                error: fieldError(_error, 'name'),
                textInputAction: TextInputAction.next,
                autofillHints: const [AutofillHints.name],
                maxLength: 100,
              ),
              const SizedBox(height: AppSpacing.lg),
              AppTextField(
                key: const Key('register-email'),
                controller: _email,
                label: context.t('auth.email'),
                error: fieldError(_error, 'email'),
                keyboardType: TextInputType.emailAddress,
                textInputAction: TextInputAction.next,
                autofillHints: const [AutofillHints.email],
                leftToRight: true,
              ),
              const SizedBox(height: AppSpacing.lg),
              AppTextField(
                key: const Key('register-password'),
                controller: _password,
                label: context.t('auth.password'),
                help: context.t('auth.password_help'),
                error: fieldError(_error, 'password'),
                password: true,
                textInputAction: TextInputAction.done,
                autofillHints: const [AutofillHints.newPassword],
                onSubmitted: (_) => _register(),
              ),
            ],
          ),
        ),
        FormError(_error, fields: _fields),
        const SizedBox(height: AppSpacing.xl),
        AppButton(
          key: const Key('register-submit'),
          label: context.t('auth.register_submit'),
          loading: _busy,
          onPressed: _register,
        ),
      ],
    );
  }
}
