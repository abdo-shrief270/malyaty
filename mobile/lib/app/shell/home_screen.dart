import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:lucide_icons_flutter/lucide_icons.dart';
import 'package:material_ui/material_ui.dart';

import '../../core/session/session_providers.dart';
import '../../core/widgets/widgets.dart';
import '../app_strings.dart';
import '../auth/confirm_email_screen.dart';
import '../feature.dart';
import '../settings/features_screen.dart';
import '../workspace/workspace_switcher.dart';
import 'shell_nav.dart';

/// The home screen. The layout is fixed (design system §7): header, hero, stat tiles, action tiles, lists. The
/// content is what `GET /me/capabilities` gives for the workspace: its `widgets` and `quick_actions`, each drawn by
/// the feature that registered the key. With no feature module switched on yet, it says so in one sentence.
class HomeScreen extends ConsumerWidget {
  const HomeScreen({super.key});

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final capabilities = ref.watch(capabilitiesProvider);
    final user = ref.watch(currentUserProvider);

    return Scaffold(
      body: SafeArea(
        bottom: false,
        child: RefreshIndicator(
          onRefresh: () async {
            // The user too: "Confirm your email" goes away once it is confirmed.
            final user = ref.read(sessionProvider.notifier).refreshQuietly();
            try {
              await ref.read(workspacesLoaderProvider.notifier).refresh();
              await ref.read(capabilitiesLoaderProvider.notifier).refresh();
            } on Exception {
              // The error state on the screen says what went wrong.
            }
            await user;
          },
          child: ListView(
            physics: const AlwaysScrollableScrollPhysics(),
            padding: const EdgeInsetsDirectional.fromSTEB(
              AppSpacing.gutter,
              AppSpacing.lg,
              AppSpacing.gutter,
              AppSpacing.xl,
            ),
            children: [
              const _HomeHeader(),
              if (user != null && !user.emailVerified) ...[
                const SectionGap(),
                NoticeCard(
                  icon: LucideIcons.mail,
                  message: context.t('home.confirm_email'),
                  actionLabel: context.t('home.confirm_email_action'),
                  onAction: () =>
                      Navigator.of(context).push(MaterialPageRoute<void>(builder: (_) => const ConfirmEmailScreen())),
                ),
              ],
              const SectionGap(),
              AsyncBody<Capabilities?>(
                value: capabilities,
                onRetry: () => ref.invalidate(capabilitiesLoaderProvider),
                loading: const _HomeSkeleton(),
                builder: (context, data) => data == null ? const SizedBox.shrink() : _HomeContent(capabilities: data),
              ),
            ],
          ),
        ),
      ),
    );
  }
}

/// Greeting in `muted`, the workspace switcher under it, then the features' buttons and the "hide balances" eye.
class _HomeHeader extends ConsumerWidget {
  const _HomeHeader();

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final user = ref.watch(currentUserProvider);
    final workspace = ref.watch(currentWorkspaceProvider);
    final capabilities = ref.watch(capabilitiesProvider).value;
    final actions = ref.watch(featuresProvider).headerActions((key) => capabilities?.can(key) ?? false);
    return Row(
      crossAxisAlignment: CrossAxisAlignment.center,
      children: [
        Expanded(
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [
              Text(
                context.t('home.greeting', {'name': user?.firstName ?? ''}).trim(),
                style: AppText.body.copyWith(color: AppColors.muted),
              ),
              Semantics(
                button: true,
                hint: context.t('workspace.switch'),
                child: InkWell(
                  key: const Key('workspace-switcher'),
                  borderRadius: BorderRadius.circular(AppRadius.button),
                  onTap: () => showWorkspaceSwitcher(context),
                  child: ConstrainedBox(
                    constraints: const BoxConstraints(minHeight: AppSpacing.touch),
                    child: Row(
                      mainAxisSize: MainAxisSize.min,
                      children: [
                        Flexible(
                          child: Text(
                            workspace?.name ?? context.t('workspace.none'),
                            style: AppText.workspaceName,
                            maxLines: 1,
                            overflow: TextOverflow.ellipsis,
                          ),
                        ),
                        const SizedBox(width: AppSpacing.sm),
                        const Icon(LucideIcons.chevronDown, size: 20, color: AppColors.muted),
                      ],
                    ),
                  ),
                ),
              ),
            ],
          ),
        ),
        const SizedBox(width: AppSpacing.md),
        for (final action in actions) ...[_HeaderButton(action: action), const SizedBox(width: AppSpacing.sm)],
        const BalanceToggleButton(),
      ],
    );
  }
}

/// A feature's button in the header, with its count.
class _HeaderButton extends ConsumerWidget {
  const _HeaderButton({required this.action});

  final HeaderAction action;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final count = action.count?.call(ref) ?? 0;
    return Badge(
      isLabelVisible: count > 0,
      label: Text(count > 99 ? '99+' : '$count'),
      child: AppIconButton(
        key: ValueKey('header-action-${action.key}'),
        icon: action.icon,
        label: context.t(action.labelKey),
        onPressed: () => action.onSelected(context, ref),
      ),
    );
  }
}

class _HomeContent extends ConsumerWidget {
  const _HomeContent({required this.capabilities});

  final Capabilities capabilities;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final features = ref.watch(featuresProvider);
    final sections = buildHomeLayout(capabilities, features);

    return Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        if (capabilities.fromCache) ...[
          NoticeCard(icon: LucideIcons.wifiOff, message: context.t('home.offline')),
          const SectionGap(),
        ],
        if (sections.isEmpty)
          EmptyState(
            message: context.t('home.empty'),
            // The features page needs the right to see it; without it the sentence stands alone.
            actionLabel: capabilities.can('entitlements.view') ? context.t('home.empty_action') : null,
            actionIcon: LucideIcons.layoutGrid,
            onAction: () => Navigator.of(context).push(MaterialPageRoute<void>(builder: (_) => const FeaturesScreen())),
          ),
        for (var i = 0; i < sections.length; i++) ...[
          if (i > 0) const SectionGap(),
          switch (sections[i]) {
            HomeWidgetRow(:final entries, half: false) => KeyedSubtree(
              key: ValueKey('home-widget-${entries.first.key}'),
              child: features.homeWidget(entries.first.key)!(context, entries.first),
            ),
            HomeWidgetRow(:final entries) => Row(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                for (var j = 0; j < 2; j++) ...[
                  if (j > 0) const SizedBox(width: AppSpacing.md),
                  Expanded(
                    child: j < entries.length
                        ? KeyedSubtree(
                            key: ValueKey('home-widget-${entries[j].key}'),
                            child: features.homeWidget(entries[j].key)!(context, entries[j]),
                          )
                        : const SizedBox.shrink(),
                  ),
                ],
              ],
            ),
            HomeQuickActions(:final keys) => _QuickActions(keys: keys),
          },
        ],
      ],
    );
  }
}

/// The action tiles: three per row, the very first one `primary`.
class _QuickActions extends ConsumerWidget {
  const _QuickActions({required this.keys});

  final List<String> keys;

  static const _perRow = 3;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final features = ref.watch(featuresProvider);
    return Column(
      children: [
        for (var start = 0; start < keys.length; start += _perRow) ...[
          if (start > 0) const SizedBox(height: AppSpacing.md),
          IntrinsicHeight(
            child: Row(
              crossAxisAlignment: CrossAxisAlignment.stretch,
              children: [
                for (var i = start; i < start + _perRow && i < keys.length; i++) ...[
                  if (i > start) const SizedBox(width: AppSpacing.md),
                  Expanded(
                    child: Builder(
                      builder: (context) {
                        final action = features.quickAction(keys[i])!;
                        return ActionTile(
                          key: ValueKey('quick-action-${keys[i]}'),
                          icon: action.icon,
                          label: context.t(action.labelKey),
                          primary: i == 0,
                          onPressed: () => action.onSelected(context, ref),
                        );
                      },
                    ),
                  ),
                ],
              ],
            ),
          ),
        ],
      ],
    );
  }
}

/// The shape of a home screen while the capabilities load: a hero, two stat tiles, three action tiles.
class _HomeSkeleton extends StatelessWidget {
  const _HomeSkeleton();

  @override
  Widget build(BuildContext context) {
    return Semantics(
      label: context.t('common.loading'),
      child: const Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          SkeletonBlock(height: 20, width: 120),
          SizedBox(height: AppSpacing.md),
          SkeletonBlock(height: 64, width: 220),
          SizedBox(height: AppSpacing.section),
          Row(
            children: [
              Expanded(child: SkeletonBlock(height: 64)),
              SizedBox(width: AppSpacing.md),
              Expanded(child: SkeletonBlock(height: 64)),
            ],
          ),
          SizedBox(height: AppSpacing.section),
          Row(
            children: [
              Expanded(
                child: SkeletonBlock(height: AppSpacing.actionTileMinHeight, radius: AppRadius.card),
              ),
              SizedBox(width: AppSpacing.md),
              Expanded(
                child: SkeletonBlock(height: AppSpacing.actionTileMinHeight, radius: AppRadius.card),
              ),
              SizedBox(width: AppSpacing.md),
              Expanded(
                child: SkeletonBlock(height: AppSpacing.actionTileMinHeight, radius: AppRadius.card),
              ),
            ],
          ),
        ],
      ),
    );
  }
}
