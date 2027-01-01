import 'dart:async';

import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:lucide_icons_flutter/lucide_icons.dart';
import 'package:material_ui/material_ui.dart';

import '../../../app/app_strings.dart';
import '../../../app/feature.dart';
import '../../../core/api/api_failure.dart';
import '../../../core/session/session_providers.dart';
import '../../../core/widgets/widgets.dart';
import '../../projects/projects_feature.dart' show MoreButton, WorkFeed;
import '../../transactions/transactions_feature.dart' show EyeAction, Loading, OfflineNotice, OwnerGuard, isLost;
import '../domain/app_notification.dart';
import 'notifications_providers.dart';
import 'parts.dart';
import 'preferences_screen.dart';
import 'targets.dart';

/// Opens the notifications of the current workspace.
Future<void> openNotifications(BuildContext context) => Navigator.of(context).push(
  MaterialPageRoute<void>(
    settings: const RouteSettings(name: NotificationsScreen.name),
    builder: (_) => const OwnerGuard(child: NotificationsScreen()),
  ),
);

/// What the member was told, the newest first: today, and earlier.
class NotificationsScreen extends ConsumerStatefulWidget {
  const NotificationsScreen({super.key});

  static const name = 'notifications';

  @override
  ConsumerState<NotificationsScreen> createState() => _NotificationsScreenState();
}

class _NotificationsScreenState extends ConsumerState<NotificationsScreen> {
  bool _markingAll = false;

  void _reload() => ref.invalidate(notificationFeedLoaderProvider);

  Future<void> Function(BuildContext context)? _targetOf(AppNotification item) =>
      targetOf(ref.read(featuresProvider), item.target?.kind, item.target?.id);

  Future<void> _open(AppNotification item) async {
    final messages = LateMessages(context);
    final open = _targetOf(item);
    final marking = ref.read(notificationMarksProvider).read(item);
    if (open != null) {
      // When it cannot be marked it shows again as unread: what was asked for is on the screen.
      unawaited(marking);
      await open(context);
      // Something may have been done there that answers it.
      if (mounted) _reload();
      return;
    }
    final failure = await marking;
    if (failure != null) {
      messages.say(
        isLost(failure) ? messages.strings.t('notifications.not_read') : failureMessage(messages.strings, failure),
      );
    }
  }

  Future<void> _readAll(List<AppNotification> items) async {
    final messages = LateMessages(context);
    setState(() => _markingAll = true);
    try {
      await ref.read(notificationMarksProvider).readAll(items);
    } on ApiFailure catch (failure) {
      messages.say(
        isLost(failure)
            ? messages.strings.t('notifications.read_all_failed')
            : failureMessage(messages.strings, failure),
      );
      // Without an answer it may be done.
      if (mounted && isLost(failure)) _reload();
    } finally {
      if (mounted) setState(() => _markingAll = false);
    }
  }

  Widget _card(List<AppNotification> items, DateTime now) => AppListCard(
    children: [
      for (final item in items)
        NotificationRow(
          key: ValueKey('notification-${item.id}'),
          item: item,
          icon: _iconOf(item.icon),
          when: momentWords(context.strings, item.createdAt, now),
          onTap: item.isRead && _targetOf(item) == null ? null : () => unawaited(_open(item)),
        ),
    ],
  );

  /// The bell stands for a name this version does not know.
  IconData _iconOf(String name) {
    final icon = ref.watch(featuresProvider).icon(name);
    return icon == LucideIcons.circle ? LucideIcons.bell : icon;
  }

  List<Widget> _list(BuildContext context, WorkFeed<AppNotification> feed) {
    if (feed.items.isEmpty) return [EmptyState(message: context.t('notifications.empty'))];
    final now = ref.watch(clockProvider)();
    final midnight = DateTime(now.toLocal().year, now.toLocal().month, now.toLocal().day);
    final today = [
      for (final item in feed.items)
        if (!item.createdAt.toLocal().isBefore(midnight)) item,
    ];
    final earlier = [
      for (final item in feed.items)
        if (item.createdAt.toLocal().isBefore(midnight)) item,
    ];
    return [
      if (today.isNotEmpty) ...[
        SectionTitle(title: context.t('notifications.today')),
        const SizedBox(height: AppSpacing.sm),
        _card(today, now),
      ],
      if (today.isNotEmpty && earlier.isNotEmpty) const SectionGap(),
      if (earlier.isNotEmpty) ...[
        SectionTitle(title: context.t('notifications.earlier')),
        const SizedBox(height: AppSpacing.sm),
        _card(earlier, now),
      ],
      MoreButton(feed: feed, onMore: ref.read(notificationFeedLoaderProvider.notifier).loadMore),
    ];
  }

  /// Marks all as read, when there is something to mark, and leads to what the member gets.
  Widget _buttons(BuildContext context) {
    final items = ref.watch(notificationFeedProvider).value?.items ?? const [];
    final hasUnread = items.isNotEmpty && ((ref.watch(unreadProvider) ?? 0) > 0 || items.any((item) => !item.isRead));
    return Wrap(
      spacing: AppSpacing.sm,
      crossAxisAlignment: WrapCrossAlignment.center,
      children: [
        if (hasUnread)
          AppButton(
            key: const Key('read-all'),
            label: context.t('notifications.read_all'),
            icon: LucideIcons.checkCheck,
            kind: AppButtonKind.secondary,
            expand: false,
            loading: _markingAll,
            onPressed: () => _readAll(items),
          ),
        AppIconButton(
          icon: LucideIcons.settings2,
          label: context.t('notifications.preferences.action'),
          onPressed: () => openPreferences(context),
        ),
      ],
    );
  }

  @override
  Widget build(BuildContext context) => AppPage(
    title: context.t('notifications.title'),
    actions: const [EyeAction()],
    onRefresh: () => ref.read(notificationFeedLoaderProvider.notifier).refresh(),
    children: [
      _buttons(context),
      const SectionGap(),
      const PushCard(),
      Loading<WorkFeed<AppNotification>>(
        value: ref.watch(notificationFeedProvider),
        onRetry: _reload,
        builder: (context, feed) => Column(
          crossAxisAlignment: CrossAxisAlignment.stretch,
          children: [
            if (feed.fromCache) OfflineNotice(onRetry: _reload),
            ..._list(context, feed),
          ],
        ),
      ),
    ],
  );
}
