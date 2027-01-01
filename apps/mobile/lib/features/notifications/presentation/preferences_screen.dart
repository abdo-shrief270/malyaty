import 'dart:async';

import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:lucide_icons_flutter/lucide_icons.dart';
import 'package:material_ui/material_ui.dart';

import '../../../app/app_strings.dart';
import '../../../app/auth/confirm_email_screen.dart';
import '../../../core/api/api_failure.dart';
import '../../../core/session/session_providers.dart';
import '../../../core/widgets/widgets.dart';
import '../../projects/projects_feature.dart' show Loaded, isolate;
import '../../transactions/transactions_feature.dart' show Loading, OfflineNotice, OwnerGuard, isLost;
import '../data/notifications_api.dart';
import '../domain/preferences.dart';
import '../domain/push_device.dart';
import 'parts.dart';
import 'preferences_providers.dart';
import 'push_controller.dart';

Future<void> openPreferences(BuildContext context) =>
    Navigator.of(context).push(MaterialPageRoute<void>(builder: (_) => const PreferencesScreen()));

/// What the member is told about in this workspace, and how. Everything is saved when it is touched.
class PreferencesScreen extends StatelessWidget {
  const PreferencesScreen({super.key});

  @override
  Widget build(BuildContext context) => const OwnerGuard(child: _Preferences());
}

class _Preferences extends ConsumerWidget {
  const _Preferences();

  void _change(BuildContext context, WidgetRef ref, PreferenceKey key, Object value) {
    final messages = LateMessages(context);
    ref
        .read(preferencesSaverProvider.notifier)
        .change(
          key,
          value,
          tell: (failure) => messages.say(
            isLost(failure)
                ? messages.strings.t('notifications.preferences.unsure')
                : messages.strings.t('notifications.preferences.not_saved', {
                    'reason': failureMessage(messages.strings, failure),
                  }),
          ),
        );
  }

  Future<void> _confirmEmail(BuildContext context, WidgetRef ref) async {
    await Navigator.of(context).push(MaterialPageRoute<void>(builder: (_) => const ConfirmEmailScreen()));
    if (context.mounted) ref.invalidate(preferencesLoaderProvider);
  }

  Future<void> _pickDays(BuildContext context, WidgetRef ref, int now) async {
    final picked = await showAppSheet<int>(
      context,
      title: context.t('notifications.preferences.remind_me'),
      builder: (sheet) => AppListCard(
        children: [
          for (final days in NotificationPreferences.daysToChoose)
            Semantics(
              selected: days == now,
              child: AppListRow(
                key: ValueKey('days-$days'),
                title: sheet.t('notifications.preferences.days.$days'),
                trailing: days == now ? const Icon(LucideIcons.check, color: AppColors.primary) : null,
                onTap: () => Navigator.of(sheet).pop(days),
              ),
            ),
        ],
      ),
    );
    if (picked != null && picked != now && context.mounted) _change(context, ref, const DaysBefore(), picked);
  }

  List<Widget> _sections(BuildContext context, WidgetRef ref, NotificationPreferences saved) {
    void change(PreferenceKey key, Object value) => _change(context, ref, key, value);
    final hasDevice = ref.watch(pushControllerProvider.select((push) => push.isAnyOffered));
    final workspace = ref.watch(currentWorkspaceProvider);
    return [
      if (workspace != null && (ref.watch(workspacesProvider).value?.length ?? 0) > 1) ...[
        Text(
          context.t('notifications.preferences.for_workspace', {'name': isolate(workspace.name)}),
          style: AppText.caption,
        ),
        const SectionGap(),
      ],
      if (!saved.isEmailVerified) ...[
        NoticeCard(
          key: const Key('email-unconfirmed'),
          icon: LucideIcons.mailWarning,
          message: context.t('notifications.preferences.unverified'),
          actionLabel: context.t('notifications.preferences.verify'),
          onAction: () => _confirmEmail(context, ref),
        ),
        const SectionGap(),
      ],
      if (saved.groups.isNotEmpty) ...[
        SectionTitle(title: context.t('notifications.preferences.what')),
        Text(context.t('notifications.preferences.in_app'), style: AppText.caption),
        const SizedBox(height: AppSpacing.sm),
        _Groups(groups: saved.groups, hasDevice: hasDevice, onChanged: change),
        const SectionGap(),
      ],
      SectionTitle(title: context.t('notifications.preferences.when')),
      const SizedBox(height: AppSpacing.sm),
      AppListCard(
        children: [
          AppListRow(
            key: const Key('days-before'),
            title: context.t('notifications.preferences.remind_me'),
            caption: context.t('notifications.preferences.days.${saved.daysBefore}'),
            chevron: true,
            onTap: () => _pickDays(context, ref, saved.daysBefore),
          ),
        ],
      ),
      const SizedBox(height: AppSpacing.sm),
      Text(
        context.t('notifications.preferences.hours', {
          'from': hourWords(context.strings, saved.from),
          'to': hourWords(context.strings, saved.to),
        }),
        style: AppText.caption,
      ),
      const SectionGap(),
      SectionTitle(title: context.t('notifications.preferences.digests.title')),
      const SizedBox(height: AppSpacing.sm),
      AppListCard(
        children: [
          AppSwitchRow(
            key: const Key('digest-weekly'),
            title: context.t('notifications.preferences.digests.weekly'),
            caption: context.t('notifications.preferences.digests.text'),
            value: saved.weekly,
            onChanged: (value) => change(const Digest('weekly'), value),
          ),
          AppSwitchRow(
            key: const Key('digest-monthly'),
            title: context.t('notifications.preferences.digests.monthly'),
            value: saved.monthly,
            onChanged: (value) => change(const Digest('monthly'), value),
          ),
        ],
      ),
      if (hasDevice) ...[const SectionGap(), const _Devices()],
    ];
  }

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    void retry() => ref.invalidate(preferencesLoaderProvider);
    return AppPage(
      title: context.t('notifications.title'),
      onRefresh: () async {
        ref.invalidate(pushDevicesLoaderProvider);
        await ref.read(preferencesLoaderProvider.notifier).refresh();
      },
      children: [
        Loading<Loaded<NotificationPreferences>>(
          value: ref.watch(preferencesProvider),
          onRetry: retry,
          rows: 6,
          builder: (context, loaded) => Column(
            crossAxisAlignment: CrossAxisAlignment.stretch,
            children: [
              if (loaded.stale) OfflineNotice(onRetry: retry),
              ..._sections(context, ref, loaded.value),
            ],
          ),
        ),
      ],
    );
  }
}

/// The kinds with a tick for each way. With large letters the ticks stand under the words, each with its own.
class _Groups extends StatelessWidget {
  const _Groups({required this.groups, required this.hasDevice, required this.onChanged});

  final List<NotificationGroup> groups;
  final bool hasDevice;
  final void Function(PreferenceKey key, Object value) onChanged;

  static const double _column = 60;

  @override
  Widget build(BuildContext context) => LayoutBuilder(
    builder: (context, constraints) {
      final beside = constraints.maxWidth / MediaQuery.textScalerOf(context).scale(1) >= 300;
      final ways = [if (hasDevice) 'push', 'email'];
      (bool, PreferenceKey) of(NotificationGroup group, String way) =>
          way == 'push' ? (group.push, GroupPush(group.key)) : (group.email, GroupEmail(group.key));

      Widget tick(NotificationGroup group, String way) {
        final (value, key) = of(group, way);
        return Checkbox(
          key: ValueKey('$way-${group.key}'),
          value: value,
          semanticLabel: context.t(
            way == 'push' ? 'notifications.preferences.on_device' : 'notifications.preferences.by_email',
            {'name': group.name},
          ),
          onChanged: (now) => onChanged(key, now ?? false),
        );
      }

      Widget row(NotificationGroup group) {
        final words = Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          mainAxisSize: MainAxisSize.min,
          children: [
            Text(group.name, style: AppText.rowTitle),
            if (group.description.isNotEmpty) Text(group.description, style: AppText.caption),
          ],
        );
        return Padding(
          key: ValueKey('group-${group.key}'),
          padding: const EdgeInsetsDirectional.fromSTEB(
            AppSpacing.cardPadding,
            AppSpacing.md,
            AppSpacing.md,
            AppSpacing.md,
          ),
          child: beside
              ? Row(
                  children: [
                    Expanded(child: words),
                    for (final way in ways)
                      SizedBox(
                        width: _column,
                        child: Center(child: tick(group, way)),
                      ),
                  ],
                )
              : Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    words,
                    for (final way in ways)
                      InkWell(
                        excludeFromSemantics: true,
                        onTap: () => onChanged(of(group, way).$2, !of(group, way).$1),
                        child: Row(
                          children: [
                            tick(group, way),
                            Flexible(
                              child: ExcludeSemantics(
                                child: Text(context.t('notifications.preferences.$way'), style: AppText.body),
                              ),
                            ),
                          ],
                        ),
                      ),
                  ],
                ),
        );
      }

      return Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          if (beside)
            // Each tick says the same by itself.
            ExcludeSemantics(
              child: Padding(
                padding: const EdgeInsetsDirectional.only(end: AppSpacing.md, bottom: AppSpacing.xs),
                child: Row(
                  children: [
                    const Spacer(),
                    for (final way in ways)
                      SizedBox(
                        width: _column,
                        child: FittedBox(
                          fit: BoxFit.scaleDown,
                          child: Text(context.t('notifications.preferences.$way'), style: AppText.caption),
                        ),
                      ),
                  ],
                ),
              ),
            ),
          AppListCard(children: [for (final group in groups) row(group)]),
        ],
      );
    },
  );
}

/// Where push arrives: this phone first, then the other phones and browsers of the user.
class _Devices extends ConsumerStatefulWidget {
  const _Devices();

  @override
  ConsumerState<_Devices> createState() => _DevicesState();
}

class _DevicesState extends ConsumerState<_Devices> {
  /// The device something is being done with.
  String? _busy;

  void _reload() => ref.invalidate(pushDevicesLoaderProvider);

  String _name(PushDevice device) => device.isCurrent ? context.t('notifications.devices.this_phone') : device.name;

  Future<void> _try(PushDevice device) async {
    final messages = LateMessages(context);
    final sent = device.isCurrent
        ? context.t('notifications.devices.sent_here')
        : context.t('notifications.devices.sent');
    setState(() => _busy = device.id);
    try {
      await ref.read(notificationsApiProvider).tryDevice(device.id);
      messages.say(sent);
    } on ApiFailure catch (failure) {
      messages.say(switch (failure) {
        NotFoundFailure() => messages.strings.t('notifications.devices.gone'),
        RateLimitedFailure() => messages.strings.t('notifications.devices.too_many'),
        _ when isLost(failure) => messages.strings.t('notifications.devices.sent_unsure'),
        _ => failureMessage(messages.strings, failure),
      });
      if (mounted && failure is NotFoundFailure) _reload();
    } finally {
      if (mounted) setState(() => _busy = null);
    }
  }

  Future<void> _remove(PushDevice device) async {
    final messages = LateMessages(context);
    final name = _name(device);
    final sure = await showAppConfirm(
      context,
      title: context.t('notifications.devices.remove_title', {'name': isolate(name)}),
      message: context.t('notifications.devices.remove_help'),
      confirmLabel: context.t('notifications.devices.remove'),
      danger: true,
    );
    if (!sure || !mounted) return;
    final push = ref.read(pushControllerProvider.notifier);
    setState(() => _busy = device.id);
    try {
      try {
        await ref.read(notificationsApiProvider).removeDevice(device.id);
      } on NotFoundFailure {
        // Gone already: that is what was wanted.
      }
      if (device.isCurrent) await push.turnedOff();
      messages.say(messages.strings.t('notifications.devices.removed'));
    } on ApiFailure catch (failure) {
      messages.say(
        isLost(failure)
            ? messages.strings.t('notifications.devices.remove_unsure')
            : failureMessage(messages.strings, failure),
      );
    } finally {
      if (mounted) {
        setState(() => _busy = null);
        _reload();
      }
    }
  }

  Widget _row(PushDevice device) {
    final kind = context.t(device.isPhone ? 'notifications.devices.app' : 'notifications.devices.browser');
    final name = _name(device);
    final busy = _busy == device.id;
    Widget action(String key, String words, IconData icon, VoidCallback onPressed) => Semantics(
      // Several devices have the same two buttons.
      label: context.t('notifications.devices.of', {'action': words, 'name': name}),
      button: true,
      excludeSemantics: true,
      onTap: busy ? null : onPressed,
      child: AppButton(
        key: ValueKey('$key-${device.id}'),
        label: words,
        icon: icon,
        kind: AppButtonKind.text,
        expand: false,
        onPressed: busy ? null : onPressed,
      ),
    );
    return Padding(
      key: ValueKey('device-${device.id}'),
      // The buttons have room of their own before their words.
      padding: const EdgeInsetsDirectional.fromSTEB(AppSpacing.sm, AppSpacing.md, AppSpacing.sm, AppSpacing.xs),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          Padding(
            padding: const EdgeInsetsDirectional.symmetric(horizontal: AppSpacing.md),
            child: Text(name, style: AppText.rowTitle),
          ),
          Padding(
            padding: const EdgeInsetsDirectional.symmetric(horizontal: AppSpacing.md),
            child: Text(device.isCurrent && device.name.isNotEmpty ? device.name : kind, style: AppText.caption),
          ),
          Wrap(
            spacing: AppSpacing.lg,
            children: [
              action('try', context.t('notifications.devices.send'), LucideIcons.send, () => unawaited(_try(device))),
              action(
                'remove',
                context.t('notifications.devices.remove'),
                LucideIcons.trash2,
                () => unawaited(_remove(device)),
              ),
            ],
          ),
        ],
      ),
    );
  }

  @override
  Widget build(BuildContext context) => Column(
    crossAxisAlignment: CrossAxisAlignment.stretch,
    children: [
      SectionTitle(title: context.t('notifications.devices.title')),
      const SizedBox(height: AppSpacing.sm),
      const PushCard(),
      Loading<Loaded<List<PushDevice>>>(
        value: ref.watch(pushDevicesProvider),
        onRetry: _reload,
        rows: 1,
        builder: (context, loaded) => loaded.value.isEmpty
            ? Text(context.t('notifications.devices.none'), style: AppText.body.copyWith(color: AppColors.muted))
            : AppListCard(children: [for (final device in loaded.value) _row(device)]),
      ),
    ],
  );
}
