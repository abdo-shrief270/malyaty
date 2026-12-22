import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:lucide_icons_flutter/lucide_icons.dart';
import 'package:material_ui/material_ui.dart';

import '../../core/lock/app_lock.dart';
import '../../core/lock/biometric_authenticator.dart';
import '../../core/session/session_providers.dart';
import '../../core/widgets/widgets.dart';
import '../app_strings.dart';
import 'pin_entry.dart';

/// The texts of the system's biometric dialog in the app's language.
BiometricPrompt biometricPrompt(BuildContext context) => BiometricPrompt(
  reason: context.t('lock.biometric_reason'),
  title: context.t('lock.biometric_title'),
  cancel: context.t('lock.use_pin'),
);

/// The lock screen: biometrics first where they are on, the PIN as the fallback and as the only way where the
/// phone has none. Wrong PINs are counted; at the limit the user is signed out. "Forgot your PIN" also signs out:
/// signing in again is the way back.
class LockScreen extends ConsumerStatefulWidget {
  const LockScreen({super.key});

  @override
  ConsumerState<LockScreen> createState() => _LockScreenState();
}

class _LockScreenState extends ConsumerState<LockScreen> {
  String? _error;
  bool _confirmSignOut = false;

  @override
  void initState() {
    super.initState();
    // Ask for the fingerprint or face straight away; the pad is underneath for whoever cancels.
    WidgetsBinding.instance.addPostFrameCallback((_) {
      if (mounted && ref.read(appLockProvider).canUseBiometrics) _biometrics();
    });
  }

  Future<void> _biometrics() => ref.read(appLockProvider.notifier).unlockWithBiometrics(biometricPrompt(context));

  Future<void> _submit(String pin) async {
    final check = await ref.read(appLockProvider.notifier).unlockWithPin(pin);
    if (!mounted || check != PinCheck.wrong) return;
    setState(() => _error = context.t('lock.wrong_pin', {'count': ref.read(appLockProvider).remainingAttempts}));
  }

  @override
  Widget build(BuildContext context) {
    final lock = ref.watch(appLockProvider);
    return Material(
      key: const Key('lock-screen'),
      color: AppColors.ground,
      child: SafeArea(
        child: Center(
          child: SingleChildScrollView(
            padding: const EdgeInsetsDirectional.all(AppSpacing.gutter),
            child: _confirmSignOut ? _signOutQuestion(context) : _pad(context, lock),
          ),
        ),
      ),
    );
  }

  Widget _pad(BuildContext context, LockSnapshot lock) {
    return Column(
      mainAxisSize: MainAxisSize.min,
      children: [
        const AppMark(),
        const SizedBox(height: AppSpacing.lg),
        Semantics(header: true, child: Text(context.t('lock.enter_pin'), style: AppText.sectionTitle)),
        const SizedBox(height: AppSpacing.xl),
        PinEntry(
          onCompleted: _submit,
          error: _error,
          extraKey: lock.canUseBiometrics
              ? PinPadKey(
                  key: const Key('pin-biometrics'),
                  label: context.t('lock.use_biometrics'),
                  onPressed: _biometrics,
                  child: const Icon(LucideIcons.fingerprint, color: AppColors.primary),
                )
              : null,
        ),
        const SizedBox(height: AppSpacing.lg),
        AppButton(
          key: const Key('lock-forgot'),
          label: context.t('lock.forgot'),
          kind: AppButtonKind.text,
          expand: false,
          onPressed: () => setState(() => _confirmSignOut = true),
        ),
      ],
    );
  }

  Widget _signOutQuestion(BuildContext context) {
    return Column(
      mainAxisSize: MainAxisSize.min,
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        Semantics(header: true, child: Text(context.t('lock.forgot_title'), style: AppText.sectionTitle)),
        const SizedBox(height: AppSpacing.sm),
        Text(context.t('lock.forgot_message'), style: AppText.body),
        const SizedBox(height: AppSpacing.xl),
        AppButton(
          key: const Key('lock-sign-out'),
          label: context.t('auth.sign_out'),
          kind: AppButtonKind.danger,
          onPressed: () => ref.read(sessionProvider.notifier).signOut(),
        ),
        const SizedBox(height: AppSpacing.sm),
        AppButton(
          label: context.t('common.cancel'),
          kind: AppButtonKind.text,
          onPressed: () => setState(() => _confirmSignOut = false),
        ),
      ],
    );
  }
}
