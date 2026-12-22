import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:lucide_icons_flutter/lucide_icons.dart';
import 'package:material_ui/material_ui.dart';

import '../../core/privacy/balance_visibility.dart';
import '../../core/session/session_providers.dart';
import '../../core/widgets/widgets.dart';
import '../app_config.dart';
import '../app_strings.dart';
import '../feature.dart';
import '../lock/lock_settings_screen.dart';
import '../settings/accept_invitation_screen.dart';
import '../settings/devices_screen.dart';
import '../settings/features_screen.dart';
import '../settings/language_sheet.dart';
import '../settings/members_screen.dart';
import '../settings/module_names.dart';
import '../settings/profile_screen.dart';
import '../settings/roles_screen.dart';
import '../settings/two_factor_screen.dart';
import '../settings/usage_screen.dart';
import '../workspace/workspace_settings_screen.dart';
import 'shell_screen.dart';

/// "More": the `nav` entries that did not fit in the bar, then the modules that could be switched on (faded and
/// collapsed, docs/04 §5), then the workspace's settings and the user's own.
///
/// Which workspace settings are listed follows the member's permissions in the capabilities, never the role name.
class MoreScreen extends ConsumerStatefulWidget {
  const MoreScreen({super.key});

  @override
  ConsumerState<MoreScreen> createState() => _MoreScreenState();
}

class _MoreScreenState extends ConsumerState<MoreScreen> {
  bool _availableOpen = false;

  void _push(Widget screen) => Navigator.of(context).push(MaterialPageRoute<void>(builder: (_) => screen));

  @override
  Widget build(BuildContext context) {
    final nav = ref.watch(shellNavProvider);
    final features = ref.watch(featuresProvider);
    final capabilities = ref.watch(capabilitiesProvider).value;
    final user = ref.watch(currentUserProvider);
    final workspace = ref.watch(currentWorkspaceProvider);
    final hidden = ref.watch(balanceHiddenProvider);
    final lock = ref.watch(appLockProvider);
    bool can(String permission) => capabilities?.can(permission) ?? false;

    final workspaceRows = <Widget>[
      if (can('tenancy.view'))
        AppListRow(
          key: const Key('more-workspace'),
          leading: const Icon(LucideIcons.settings),
          title: context.t('workspace.settings'),
          chevron: true,
          onTap: () => _push(const WorkspaceSettingsScreen()),
        ),
      if (can('tenancy.view'))
        AppListRow(
          key: const Key('more-members'),
          leading: const Icon(LucideIcons.users),
          title: context.t('members.title'),
          chevron: true,
          onTap: () => _push(const MembersScreen()),
        ),
      if (can('tenancy.view'))
        AppListRow(
          key: const Key('more-roles'),
          leading: const Icon(LucideIcons.shield),
          title: context.t('roles.title'),
          chevron: true,
          onTap: () => _push(const RolesScreen()),
        ),
      if (can('entitlements.view'))
        AppListRow(
          key: const Key('more-features'),
          leading: const Icon(LucideIcons.layoutGrid),
          title: context.t('features.title'),
          chevron: true,
          onTap: () => _push(const FeaturesScreen()),
        ),
      if (can('entitlements.view'))
        AppListRow(
          key: const Key('more-usage'),
          leading: const Icon(LucideIcons.gauge),
          title: context.t('usage.title'),
          chevron: true,
          onTap: () => _push(const UsageScreen()),
        ),
      AppListRow(
        key: const Key('more-invitation'),
        leading: const Icon(LucideIcons.mailCheck),
        title: context.t('invite.title'),
        chevron: true,
        onTap: () => _push(const AcceptInvitationScreen()),
      ),
    ];

    return Scaffold(
      body: SafeArea(
        bottom: false,
        child: ListView(
          padding: const EdgeInsetsDirectional.fromSTEB(
            AppSpacing.gutter,
            AppSpacing.lg,
            AppSpacing.gutter,
            AppSpacing.xl,
          ),
          children: [
            Semantics(header: true, child: Text(context.t('shell.more'), style: AppText.pageTitle)),
            if (nav.more.isNotEmpty) ...[
              const SectionGap(),
              AppListCard(
                children: [
                  for (final destination in nav.more)
                    AppListRow(
                      key: ValueKey('more-nav-${destination.key}'),
                      leading: Icon(features.icon(destination.icon)),
                      title: destinationLabel(context, destination),
                      chevron: true,
                      onTap: () => _push(destinationScreen(context, ref, destination)),
                    ),
                ],
              ),
            ],
            if (nav.available.isNotEmpty) ...[
              const SectionGap(),
              _AvailableModules(
                entries: nav.available,
                open: _availableOpen,
                onToggle: () => setState(() => _availableOpen = !_availableOpen),
                // Switching a module on happens on the features page, for those who may see it.
                onOpen: can('entitlements.view')
                    ? () => _push(const FeaturesScreen())
                    : () => showAppMessage(context, context.t('more.available_ask')),
              ),
            ],
            const SectionGap(),
            SectionTitle(title: workspace?.name ?? context.t('more.workspace')),
            const SizedBox(height: AppSpacing.sm),
            AppListCard(children: workspaceRows),
            const SectionGap(),
            SectionTitle(title: context.t('more.you')),
            const SizedBox(height: AppSpacing.sm),
            AppListCard(
              children: [
                AppListRow(
                  key: const Key('more-profile'),
                  leading: InitialsAvatar(name: user?.name ?? ''),
                  title: user?.name ?? '',
                  caption: user?.email,
                  chevron: true,
                  onTap: () => _push(const ProfileScreen()),
                ),
                AppListRow(
                  key: const Key('more-two-factor'),
                  leading: const Icon(LucideIcons.shieldCheck),
                  title: context.t('two_factor.title'),
                  caption: context.t(user?.twoFactorEnabled ?? false ? 'common.on' : 'common.off'),
                  chevron: true,
                  onTap: () => _push(const TwoFactorScreen()),
                ),
                AppListRow(
                  key: const Key('more-devices'),
                  leading: const Icon(LucideIcons.smartphone),
                  title: context.t('devices.title'),
                  chevron: true,
                  onTap: () => _push(const DevicesScreen()),
                ),
                AppListRow(
                  key: const Key('more-lock'),
                  leading: const Icon(LucideIcons.lock),
                  title: context.t('lock.title'),
                  caption: context.t(lock.enabled ? 'common.on' : 'common.off'),
                  chevron: true,
                  onTap: () => _push(const LockSettingsScreen()),
                ),
                AppSwitchRow(
                  key: const Key('more-hide-balances'),
                  title: context.t('privacy.hide_balances'),
                  caption: context.t('privacy.hide_balances_help'),
                  value: hidden,
                  onChanged: (value) => ref.read(balanceHiddenProvider.notifier).set(value),
                ),
                AppListRow(
                  key: const Key('more-language'),
                  leading: const Icon(LucideIcons.languages),
                  title: context.t('language.title'),
                  caption: context.t('language.${context.strings.languageCode}'),
                  chevron: true,
                  onTap: () => showLanguageSheet(context),
                ),
              ],
            ),
            const SectionGap(),
            AppButton(
              key: const Key('more-sign-out'),
              label: context.t('auth.sign_out'),
              kind: AppButtonKind.secondary,
              icon: LucideIcons.logOut,
              onPressed: () async {
                final confirmed = await showAppConfirm(
                  context,
                  title: context.t('auth.sign_out'),
                  message: context.t('auth.sign_out_confirm'),
                  confirmLabel: context.t('auth.sign_out'),
                );
                if (confirmed) await ref.read(sessionProvider.notifier).signOut();
              },
            ),
            if (AppConfig.environment != 'production') ...[
              const SizedBox(height: AppSpacing.lg),
              Text(
                '${AppConfig.environment} · ${AppConfig.version}',
                style: AppText.caption,
                textAlign: TextAlign.center,
              ),
            ],
          ],
        ),
      ),
    );
  }
}

/// `nav_more`: modules that are off but could be switched on. Collapsed by default and faded.
class _AvailableModules extends StatelessWidget {
  const _AvailableModules({required this.entries, required this.open, required this.onToggle, required this.onOpen});

  final List<NavMoreEntry> entries;
  final bool open;
  final VoidCallback onToggle;
  final VoidCallback onOpen;

  @override
  Widget build(BuildContext context) {
    return AppListCard(
      children: [
        AppListRow(
          key: const Key('more-available'),
          title: context.t('more.available'),
          caption: context.t('more.available_help'),
          faded: true,
          trailing: Icon(open ? LucideIcons.chevronUp : LucideIcons.chevronDown, color: AppColors.muted),
          onTap: onToggle,
        ),
        if (open)
          for (final entry in entries)
            AppListRow(
              key: ValueKey('more-available-${entry.key}'),
              title: context.strings.maybe('nav.${entry.key}') ?? moduleName(context.strings, entry.module),
              faded: true,
              chevron: true,
              onTap: onOpen,
            ),
      ],
    );
  }
}
