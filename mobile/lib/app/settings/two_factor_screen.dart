import 'package:flutter/services.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:lucide_icons_flutter/lucide_icons.dart';
import 'package:material_ui/material_ui.dart';

import '../../core/api/api_failure.dart';
import '../../core/session/session_providers.dart';
import '../../core/text/digits.dart';
import '../../core/widgets/widgets.dart';
import '../app_strings.dart';

/// Two-factor authentication (TOTP). Turning it on: `POST /auth/2fa/enable` returns a secret for an authenticator
/// app, a first code confirms it (`/auth/2fa/confirm`), and the recovery codes are shown once. Turning it off needs
/// a code or a recovery code (`/auth/2fa/disable`).
///
/// The secret and the recovery codes live only in this screen's memory: they are never stored on the phone and are
/// gone when the screen is left.
class TwoFactorScreen extends ConsumerStatefulWidget {
  const TwoFactorScreen({super.key});

  @override
  ConsumerState<TwoFactorScreen> createState() => _TwoFactorScreenState();
}

class _TwoFactorScreenState extends ConsumerState<TwoFactorScreen> {
  final _code = TextEditingController();
  TwoFactorSetup? _setup;
  List<String>? _recoveryCodes;
  bool _useRecoveryCode = false;
  bool _busy = false;
  Object? _error;

  @override
  void dispose() {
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
      // Already on (switched on from another device): show the account as it is.
      if (failure.code == 'two_factor_already_enabled') {
        await ref.read(sessionProvider.notifier).setTwoFactorEnabled(true);
        if (mounted) setState(() => _setup = null);
      }
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  bool _codeMissing() {
    if (_code.text.trim().isNotEmpty) return false;
    setState(() => _error = localValidation({'code': context.t('validation.required')}));
    return true;
  }

  Future<void> _start() => _run(() async {
    final setup = await ref.read(authApiProvider).enableTwoFactor();
    if (mounted) setState(() => _setup = setup);
  });

  Future<void> _confirm() async {
    if (_codeMissing()) return;
    await _run(() async {
      final codes = await ref.read(authApiProvider).confirmTwoFactor(_code.text.trim());
      await ref.read(sessionProvider.notifier).setTwoFactorEnabled(true);
      if (!mounted) return;
      setState(() {
        _recoveryCodes = codes;
        _setup = null;
        _code.clear();
      });
    });
  }

  Future<void> _disable() async {
    if (_codeMissing()) return;
    await _run(() async {
      final code = _code.text.trim();
      await ref
          .read(authApiProvider)
          .disableTwoFactor(code: _useRecoveryCode ? null : code, recoveryCode: _useRecoveryCode ? code : null);
      await ref.read(sessionProvider.notifier).setTwoFactorEnabled(false);
      if (!mounted) return;
      _code.clear();
      showAppMessage(context, context.t('two_factor.turned_off'));
    });
  }

  Future<void> _copy(String text) async {
    await Clipboard.setData(ClipboardData(text: text));
    if (mounted) showAppMessage(context, context.t('common.copied'));
  }

  @override
  Widget build(BuildContext context) {
    final enabled = ref.watch(currentUserProvider.select((user) => user?.twoFactorEnabled ?? false));
    final codes = _recoveryCodes;
    final setup = _setup;
    return AppPage(
      title: context.t('two_factor.title'),
      children: codes != null
          ? _recoveryStep(context, codes)
          : setup != null
          ? _confirmStep(context, setup)
          : enabled
          ? _enabledState(context)
          : _disabledState(context),
    );
  }

  List<Widget> _disabledState(BuildContext context) => [
    Text(context.t('two_factor.intro'), style: AppText.body),
    FormError(_error),
    const SectionGap(),
    AppButton(
      key: const Key('two-factor-start'),
      label: context.t('two_factor.turn_on'),
      icon: LucideIcons.shieldCheck,
      loading: _busy,
      onPressed: _start,
    ),
  ];

  List<Widget> _confirmStep(BuildContext context, TwoFactorSetup setup) => [
    Text(context.t('two_factor.secret_intro'), style: AppText.body),
    const SizedBox(height: AppSpacing.md),
    AppCard(
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Text(context.t('two_factor.secret'), style: AppText.caption),
          SelectableText(
            setup.secret,
            key: const Key('two-factor-secret'),
            style: AppText.rowAmount,
            textDirection: TextDirection.ltr,
          ),
          const SizedBox(height: AppSpacing.sm),
          AppButton(
            label: context.t('common.copy'),
            kind: AppButtonKind.secondary,
            icon: LucideIcons.copy,
            expand: false,
            onPressed: () => _copy(setup.secret),
          ),
        ],
      ),
    ),
    const SizedBox(height: AppSpacing.sm),
    Text(context.t('two_factor.secret_once'), style: AppText.caption),
    const SectionGap(),
    _codeField(context, label: context.t('auth.code'), digits: true, onSubmitted: _confirm),
    FormError(_error, fields: const ['code', 'recovery_code']),
    const SizedBox(height: AppSpacing.lg),
    AppButton(
      key: const Key('two-factor-confirm'),
      label: context.t('two_factor.confirm'),
      loading: _busy,
      onPressed: _confirm,
    ),
  ];

  List<Widget> _recoveryStep(BuildContext context, List<String> codes) => [
    NoticeCard(icon: LucideIcons.circleCheck, message: context.t('two_factor.turned_on')),
    const SectionGap(),
    Text(context.t('two_factor.recovery_intro'), style: AppText.body),
    const SizedBox(height: AppSpacing.md),
    AppCard(
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          for (final code in codes) SelectableText(code, style: AppText.rowAmount, textDirection: TextDirection.ltr),
          const SizedBox(height: AppSpacing.sm),
          AppButton(
            key: const Key('two-factor-copy-codes'),
            label: context.t('common.copy'),
            kind: AppButtonKind.secondary,
            icon: LucideIcons.copy,
            expand: false,
            onPressed: () => _copy(codes.join('\n')),
          ),
        ],
      ),
    ),
    const SizedBox(height: AppSpacing.sm),
    Text(context.t('two_factor.recovery_once'), style: AppText.status.copyWith(color: AppColors.attention)),
    const SectionGap(),
    AppButton(
      key: const Key('two-factor-done'),
      label: context.t('two_factor.saved_codes'),
      onPressed: () => setState(() => _recoveryCodes = null),
    ),
  ];

  List<Widget> _enabledState(BuildContext context) => [
    NoticeCard(icon: LucideIcons.shieldCheck, message: context.t('two_factor.is_on')),
    const SectionGap(),
    SectionTitle(title: context.t('two_factor.turn_off')),
    Text(context.t('two_factor.turn_off_help'), style: AppText.caption),
    const SizedBox(height: AppSpacing.md),
    _codeField(
      context,
      label: context.t(_useRecoveryCode ? 'auth.recovery_code' : 'auth.code'),
      digits: !_useRecoveryCode,
      onSubmitted: _disable,
    ),
    FormError(_error, fields: const ['code', 'recovery_code']),
    const SizedBox(height: AppSpacing.lg),
    AppButton(
      key: const Key('two-factor-disable'),
      label: context.t('two_factor.turn_off'),
      kind: AppButtonKind.danger,
      loading: _busy,
      onPressed: _disable,
    ),
    AppButton(
      label: context.t(_useRecoveryCode ? 'auth.use_code' : 'auth.use_recovery_code'),
      kind: AppButtonKind.text,
      onPressed: () => setState(() {
        _useRecoveryCode = !_useRecoveryCode;
        _code.clear();
        _error = null;
      }),
    ),
  ];

  Widget _codeField(
    BuildContext context, {
    required String label,
    required bool digits,
    required VoidCallback onSubmitted,
  }) {
    return AppTextField(
      key: const Key('two-factor-code'),
      controller: _code,
      label: label,
      error: fieldError(_error, 'code') ?? fieldError(_error, 'recovery_code'),
      keyboardType: digits ? TextInputType.number : TextInputType.text,
      inputFormatters: digits ? const [CodeDigitsFormatter()] : null,
      maxLength: digits ? 6 : 64,
      leftToRight: true,
      textInputAction: TextInputAction.done,
      onSubmitted: (_) => onSubmitted(),
    );
  }
}
