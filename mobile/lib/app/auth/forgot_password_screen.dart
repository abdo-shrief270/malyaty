import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:lucide_icons_flutter/lucide_icons.dart';
import 'package:material_ui/material_ui.dart';

import '../../core/api/api_failure.dart';
import '../../core/session/session_providers.dart';
import '../../core/widgets/widgets.dart';
import '../app_strings.dart';
import 'auth_scaffold.dart';

/// Forgot password (`POST /auth/password/forgot`). The API answers the same whether or not the address has an
/// account, and so does this screen. The new password is set on the web page the emailed link opens; afterwards
/// the user signs in here again.
class ForgotPasswordScreen extends ConsumerStatefulWidget {
  const ForgotPasswordScreen({super.key, this.email = ''});

  /// What was already typed on the sign-in screen.
  final String email;

  @override
  ConsumerState<ForgotPasswordScreen> createState() => _ForgotPasswordScreenState();
}

class _ForgotPasswordScreenState extends ConsumerState<ForgotPasswordScreen> {
  late final _email = TextEditingController(text: widget.email);
  bool _busy = false;
  bool _sent = false;
  Object? _error;

  @override
  void dispose() {
    _email.dispose();
    super.dispose();
  }

  Future<void> _send() async {
    final email = _email.text.trim();
    if (email.isEmpty) {
      setState(() => _error = localValidation({'email': context.t('validation.required')}));
      return;
    }
    setState(() {
      _busy = true;
      _error = null;
    });
    try {
      await ref.read(authApiProvider).forgotPassword(email);
      if (mounted) setState(() => _sent = true);
    } on ApiFailure catch (failure) {
      if (mounted) setState(() => _error = failure);
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    if (_sent) {
      return AuthScaffold(
        title: context.t('auth.forgot_sent_title'),
        canPop: true,
        children: [
          NoticeCard(icon: LucideIcons.mail, message: context.t('auth.forgot_sent', {'email': _email.text.trim()})),
          const SizedBox(height: AppSpacing.xl),
          AppButton(
            key: const Key('forgot-back'),
            label: context.t('auth.back_to_sign_in'),
            onPressed: () => Navigator.of(context).pop(),
          ),
        ],
      );
    }
    return AuthScaffold(
      title: context.t('auth.forgot_title'),
      intro: context.t('auth.forgot_intro'),
      canPop: true,
      children: [
        AppTextField(
          key: const Key('forgot-email'),
          controller: _email,
          label: context.t('auth.email'),
          error: fieldError(_error, 'email'),
          keyboardType: TextInputType.emailAddress,
          textInputAction: TextInputAction.done,
          autofillHints: const [AutofillHints.email],
          leftToRight: true,
          onSubmitted: (_) => _send(),
        ),
        FormError(_error, fields: const ['email']),
        const SizedBox(height: AppSpacing.xl),
        AppButton(
          key: const Key('forgot-submit'),
          label: context.t('auth.forgot_submit'),
          loading: _busy,
          onPressed: _send,
        ),
      ],
    );
  }
}
