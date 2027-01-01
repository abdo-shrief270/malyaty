import 'package:lucide_icons_flutter/lucide_icons.dart';

import '../../app/feature.dart';
import 'l10n/strings_ar.dart';
import 'l10n/strings_en.dart';
import 'presentation/notifications_providers.dart';
import 'presentation/notifications_screen.dart';
import 'presentation/preferences_screen.dart';
import 'presentation/push_taps.dart';

export 'presentation/notifications_providers.dart' show unreadProvider;
export 'presentation/notifications_screen.dart' show openNotifications;

/// Notifications and reminders (WP-603): the bell on the home page with its list, what the member wants to be told about
/// (a row of the settings), and push on this phone. Always on, for everybody with a workspace, without a permission of its
/// own. After something that makes or answers a notification another feature may call
/// `ref.read(unreadProvider.notifier).refresh(now: true)`.
final notificationsFeature = Feature(
  key: 'notifications',
  strings: const {'ar': notificationsAr, 'en': notificationsEn},
  headerActions: [
    HeaderAction(
      key: 'notifications',
      icon: LucideIcons.bell,
      labelKey: 'notifications.title',
      onSelected: (context, _) => openNotifications(context),
      count: (ref) => ref.watch(unreadProvider),
      order: 10,
    ),
  ],
  settingsSections: [
    SettingsSection(
      key: 'notifications',
      group: SettingsGroup.account,
      icon: LucideIcons.bell,
      labelKey: 'notifications.title',
      builder: (_) => const PreferencesScreen(),
      order: 45,
    ),
  ],
  onStart: (ref) => ref.read(pushTapsProvider),
);
