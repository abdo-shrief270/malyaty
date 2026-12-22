import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:lucide_icons_flutter/lucide_icons.dart';
import 'package:material_ui/material_ui.dart';

import '../../core/api/api_failure.dart';
import '../../core/session/session_providers.dart';
import '../../core/widgets/widgets.dart';
import '../app_strings.dart';

/// "Confirm your email": shown once after registering, and from the notice on the home screen until the address is
/// confirmed. The link in the email opens the web app, which confirms it; here the user can ask for the email again
/// (`POST /auth/email/resend`) and tell the app they are done (`GET /me`).
///
/// The app stays usable without it. What needs a confirmed address (accepting an invitation) says so itself.
class ConfirmEmailScreen extends ConsumerStatefulWidget {
  const ConfirmEmailScreen({super.key, this.afterRegister = false});

  /// True when it stands in front of the app right after registering; then leaving means "later".
  final bool afterRegister;

  @override
  ConsumerState<ConfirmEmailScreen> createState() => _ConfirmEmailScreenState();
}

class _ConfirmEmailScreenState extends ConsumerState<ConfirmEmailScreen> {
  bool _resending = false;
  bool _checking = false;
  bool _resent = false;
  bool _stillUnconfirmed = false;
  Object? _error;

  void _leave() {
    if (widget.afterRegister) {
      ref.read(sessionProvider.notifier).dismissConfirmEmailPrompt();
    } else {
      Navigator.of(context).maybePop();
    }
  }

  Future<void> _resend() async {
    setState(() {
      _resending = true;
      _error = null;
      _resent = false;
      _stillUnconfirmed = false;
    });
    try {
      await ref.read(authApiProvider).resendVerification();
      if (mounted) setState(() => _resent = true);
    } on ApiFailure catch (failure) {
      if (mounted) setState(() => _error = failure);
    } finally {
      if (mounted) setState(() => _resending = false);
    }
  }

  Future<void> _check() async {
    setState(() {
      _checking = true;
      _error = null;
      _resent = false;
      _stillUnconfirmed = false;
    });
    try {
      final user = await ref.read(sessionProvider.notifier).refreshUser();
      if (!mounted) return;
      if (user?.emailVerified ?? false) {
        showAppMessage(context, context.t('confirm_email.done'));
        _leave();
      } else {
        setState(() => _stillUnconfirmed = true);
      }
    } on ApiFailure catch (failure) {
      if (mounted) setState(() => _error = failure);
    } finally {
      if (mounted) setState(() => _checking = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    final user = ref.watch(currentUserProvider);
    final verified = user?.emailVerified ?? false;
    return Scaffold(
      appBar: widget.afterRegister ? null : AppBar(title: Text(context.t('confirm_email.title'))),
      body: SafeArea(
        child: ListView(
          padding: const EdgeInsetsDirectional.fromSTEB(
            AppSpacing.gutter,
            AppSpacing.xl,
            AppSpacing.gutter,
            AppSpacing.xl,
          ),
          children: [
            if (widget.afterRegister) ...[
              Semantics(header: true, child: Text(context.t('confirm_email.title'), style: AppText.pageTitle)),
              const SizedBox(height: AppSpacing.md),
            ],
            if (verified)
              NoticeCard(icon: LucideIcons.circleCheck, message: context.t('confirm_email.done'))
            else ...[
              Text(
                context.t('confirm_email.intro', {'email': user?.email ?? ''}),
                key: const Key('confirm-email-intro'),
                style: AppText.body,
              ),
              const SizedBox(height: AppSpacing.sm),
              Text(context.t('confirm_email.why'), style: AppText.caption),
              if (_resent) ...[
                const SectionGap(),
                NoticeCard(icon: LucideIcons.mail, message: context.t('confirm_email.resent')),
              ],
              if (_stillUnconfirmed) ...[
                const SectionGap(),
                Text(
                  context.t('confirm_email.not_yet'),
                  key: const Key('confirm-email-not-yet'),
                  style: AppText.status.copyWith(color: AppColors.attention),
                ),
              ],
              FormError(_error),
              const SectionGap(factor: 1.5),
              AppButton(
                key: const Key('confirm-email-check'),
                label: context.t('confirm_email.check'),
                loading: _checking,
                onPressed: _resending ? null : _check,
              ),
              const SizedBox(height: AppSpacing.sm),
              AppButton(
                key: const Key('confirm-email-resend'),
                label: context.t('confirm_email.resend'),
                kind: AppButtonKind.secondary,
                loading: _resending,
                onPressed: _checking ? null : _resend,
              ),
            ],
            const SizedBox(height: AppSpacing.sm),
            AppButton(
              key: const Key('confirm-email-later'),
              label: context.t(verified ? 'common.continue' : 'confirm_email.later'),
              kind: AppButtonKind.text,
              onPressed: _leave,
            ),
          ],
        ),
      ),
    );
  }
}
