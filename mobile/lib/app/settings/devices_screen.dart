import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:lucide_icons_flutter/lucide_icons.dart';
import 'package:material_ui/material_ui.dart';

import '../../core/api/api_failure.dart';
import '../../core/session/session_providers.dart';
import '../../core/widgets/widgets.dart';
import '../app_strings.dart';
import 'data/settings_api.dart';

/// Browser sessions and phones that are signed in (`GET /me/devices`), latest seen first. Any of them can be signed
/// out from here (`DELETE /me/devices/{id}`); signing this phone out is the ordinary sign-out.
class DevicesScreen extends ConsumerWidget {
  const DevicesScreen({super.key});

  Future<void> _revoke(BuildContext context, WidgetRef ref, Device device) async {
    final confirmed = await showAppConfirm(
      context,
      title: context.t('devices.revoke'),
      message: context.t(device.current ? 'auth.sign_out_confirm' : 'devices.revoke_confirm', {'name': device.name}),
      confirmLabel: context.t('devices.revoke'),
      danger: true,
    );
    if (!confirmed) return;
    if (device.current) {
      await ref.read(sessionProvider.notifier).signOut();
      return;
    }
    try {
      await ref.read(authApiProvider).revokeDevice(device.id);
      ref.invalidate(devicesProvider);
      if (context.mounted) showAppMessage(context, context.t('devices.revoked', {'name': device.name}));
    } on ApiFailure catch (failure) {
      if (context.mounted) showAppMessage(context, failureMessage(context.strings, failure));
    }
  }

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final devices = ref.watch(devicesProvider);
    return AppPage(
      title: context.t('devices.title'),
      onRefresh: () async => ref.invalidate(devicesProvider),
      children: [
        Text(context.t('devices.intro'), style: AppText.caption),
        const SectionGap(),
        AsyncBody<List<Device>>(
          value: devices,
          onRetry: () => ref.invalidate(devicesProvider),
          builder: (context, list) {
            if (list.isEmpty) return EmptyState(message: context.t('devices.empty'));
            return AppListCard(
              children: [
                for (final device in list)
                  AppListRow(
                    key: ValueKey('device-${device.id}'),
                    leading: Icon(device.platform == 'web' ? LucideIcons.monitor : LucideIcons.smartphone),
                    title: device.name,
                    caption: device.lastSeenAt == null
                        ? context.strings.maybe('devices.platform.${device.platform}') ?? device.platform
                        : context.t('devices.last_seen', {
                            'platform':
                                context.strings.maybe('devices.platform.${device.platform}') ?? device.platform,
                            'when': formatMoment(context.strings, device.lastSeenAt!),
                          }),
                    status: device.current ? context.t('devices.current') : null,
                    statusColor: AppColors.positive,
                    trailing: AppButton(
                      key: ValueKey('device-revoke-${device.id}'),
                      label: context.t('devices.revoke'),
                      kind: AppButtonKind.text,
                      expand: false,
                      onPressed: () => _revoke(context, ref, device),
                    ),
                  ),
              ],
            );
          },
        ),
      ],
    );
  }
}
