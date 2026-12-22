import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:lucide_icons_flutter/lucide_icons.dart';
import 'package:material_ui/material_ui.dart';

import '../../core/lock/app_lock.dart';
import '../../core/session/session_providers.dart';
import '../../core/widgets/widgets.dart';
import '../app_config.dart';
import '../app_strings.dart';
import 'pin_entry.dart';

/// App lock settings: turning the lock on with a new PIN, fingerprint or face where the phone has it, how long the
/// app may stay in the background, changing the PIN, turning the lock off.
class LockSettingsScreen extends ConsumerWidget {
  const LockSettingsScreen({super.key});

  /// Opens the pad and returns the PIN that was entered, or null when the screen was left.
  static Future<String?> _ask(BuildContext context, String title, {String? intro}) {
    return Navigator.of(context).push<String>(
      MaterialPageRoute(
        builder: (_) => PinPromptScreen(title: title, intro: intro),
      ),
    );
  }

  /// Asks for a new PIN twice. Null when the screen was left or the two did not match.
  static Future<String?> _askNew(BuildContext context) async {
    final first = await _ask(context, context.t('lock.new_pin'), intro: context.t('lock.new_pin_intro'));
    if (first == null || !context.mounted) return null;
    final second = await _ask(context, context.t('lock.repeat_pin'));
    if (second == null || !context.mounted) return null;
    if (first != second) {
      showAppMessage(context, context.t('lock.mismatch'));
      return null;
    }
    return first;
  }

  /// Says what a PIN check ended with. After too many wrong PINs the user is already signed out.
  static bool _passed(BuildContext context, WidgetRef ref, PinCheck check) {
    if (check == PinCheck.correct) return true;
    if (check == PinCheck.wrong && context.mounted) {
      showAppMessage(context, context.t('lock.wrong_pin', {'count': ref.read(appLockProvider).remainingAttempts}));
    }
    return false;
  }

  Future<void> _turnOn(BuildContext context, WidgetRef ref) async {
    final pin = await _askNew(context);
    if (pin == null) return;
    final available = ref.read(appLockProvider).biometricAvailable;
    await ref.read(appLockProvider.notifier).enable(pin, biometric: available);
    if (context.mounted) showAppMessage(context, context.t('lock.turned_on'));
  }

  Future<void> _turnOff(BuildContext context, WidgetRef ref) async {
    final pin = await _ask(context, context.t('lock.current_pin'));
    if (pin == null) return;
    final check = await ref.read(appLockProvider.notifier).disable(pin);
    if (context.mounted && _passed(context, ref, check)) showAppMessage(context, context.t('lock.turned_off'));
  }

  Future<void> _changePin(BuildContext context, WidgetRef ref) async {
    final current = await _ask(context, context.t('lock.current_pin'));
    if (current == null || !context.mounted) return;
    final next = await _askNew(context);
    if (next == null) return;
    final check = await ref.read(appLockProvider.notifier).changePin(current, next);
    if (context.mounted && _passed(context, ref, check)) showAppMessage(context, context.t('lock.pin_changed'));
  }

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final lock = ref.watch(appLockProvider);
    if (!lock.enabled) {
      return AppPage(
        title: context.t('lock.title'),
        bottom: AppButton(
          key: const Key('lock-turn-on'),
          label: context.t('lock.turn_on'),
          icon: LucideIcons.lock,
          onPressed: () => _turnOn(context, ref),
        ),
        children: [
          Text(context.t('lock.intro'), style: AppText.body),
          const SizedBox(height: AppSpacing.md),
          Text(context.t('lock.intro_attempts', {'count': AppConfig.lockMaxAttempts}), style: AppText.caption),
        ],
      );
    }

    return AppPage(
      title: context.t('lock.title'),
      children: [
        AppListCard(
          children: [
            AppSwitchRow(
              key: const Key('lock-biometric'),
              title: context.t('lock.biometric'),
              caption: lock.biometricAvailable ? null : context.t('lock.biometric_unavailable'),
              value: lock.biometricEnabled,
              onChanged: lock.biometricAvailable || lock.biometricEnabled
                  ? (value) => ref.read(appLockProvider.notifier).setBiometric(value)
                  : null,
            ),
          ],
        ),
        const SectionGap(),
        SectionTitle(title: context.t('lock.timeout')),
        const SizedBox(height: AppSpacing.sm),
        AppListCard(
          children: [
            for (final seconds in {...AppLock.timeoutChoices, lock.timeoutSeconds}.toList()..sort())
              AppListRow(
                key: ValueKey('lock-timeout-$seconds'),
                title: seconds == 0
                    ? context.t('lock.timeout_now')
                    : seconds == 60
                    ? context.t('lock.timeout_minute')
                    : seconds % 60 == 0
                    ? context.t('lock.timeout_minutes', {'count': seconds ~/ 60})
                    : context.t('lock.timeout_seconds', {'count': seconds}),
                trailing: seconds == lock.timeoutSeconds
                    ? Semantics(
                        label: context.t('common.selected'),
                        child: const Icon(LucideIcons.check, color: AppColors.primary),
                      )
                    : null,
                onTap: () => ref.read(appLockProvider.notifier).setTimeoutSeconds(seconds),
              ),
          ],
        ),
        const SectionGap(),
        AppButton(
          key: const Key('lock-change-pin'),
          label: context.t('lock.change_pin'),
          kind: AppButtonKind.secondary,
          onPressed: () => _changePin(context, ref),
        ),
        const SizedBox(height: AppSpacing.sm),
        AppButton(
          key: const Key('lock-turn-off'),
          label: context.t('lock.turn_off'),
          kind: AppButtonKind.danger,
          onPressed: () => _turnOff(context, ref),
        ),
      ],
    );
  }
}

/// A screen with the PIN pad that returns the four digits entered.
class PinPromptScreen extends StatelessWidget {
  const PinPromptScreen({super.key, required this.title, this.intro});

  final String title;
  final String? intro;

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      appBar: AppBar(),
      body: SafeArea(
        child: Center(
          child: SingleChildScrollView(
            padding: const EdgeInsetsDirectional.all(AppSpacing.gutter),
            child: Column(
              mainAxisSize: MainAxisSize.min,
              children: [
                Semantics(
                  header: true,
                  child: Text(title, style: AppText.sectionTitle, textAlign: TextAlign.center),
                ),
                if (intro != null) ...[
                  const SizedBox(height: AppSpacing.sm),
                  Text(intro!, style: AppText.caption, textAlign: TextAlign.center),
                ],
                const SizedBox(height: AppSpacing.xl),
                PinEntry(onCompleted: (pin) async => Navigator.of(context).pop(pin)),
              ],
            ),
          ),
        ),
      ),
    );
  }
}
