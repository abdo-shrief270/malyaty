import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';

import '../../core/widgets/widgets.dart';
import '../app_strings.dart';
import 'data/settings_api.dart';
import 'data/settings_models.dart';
import 'module_names.dart';

/// The activity log of the workspace: who changed what, newest first, a page at a time (`GET /activity`, for members
/// with `tenancy.manage`).
class ActivityScreen extends ConsumerWidget {
  const ActivityScreen({super.key});

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    return AppPage(
      title: context.t('activity.title'),
      onRefresh: () async => ref.invalidate(activityLogProvider),
      children: [
        Text(context.t('activity.intro'), style: AppText.caption),
        const SectionGap(),
        AsyncBody<ActivityFeed>(
          value: ref.watch(activityLogProvider),
          onRetry: () => ref.invalidate(activityLogProvider),
          builder: (context, feed) => feed.entries.isEmpty
              ? EmptyState(message: context.t('activity.empty'))
              : Column(
                  crossAxisAlignment: CrossAxisAlignment.stretch,
                  children: [
                    AppListCard(children: [for (final entry in feed.entries) _row(context, entry)]),
                    FormError(feed.moreError),
                    if (feed.nextCursor != null) ...[
                      const SizedBox(height: AppSpacing.lg),
                      AppButton(
                        key: const Key('activity-more'),
                        label: context.t(feed.moreError == null ? 'common.show_more' : 'common.try_again'),
                        kind: AppButtonKind.secondary,
                        loading: feed.loadingMore,
                        onPressed: () => ref.read(activityLogProvider.notifier).loadMore(),
                      ),
                    ],
                  ],
                ),
        ),
      ],
    );
  }

  Widget _row(BuildContext context, Activity entry) {
    // Nobody is named either when a member paid an amount owed from a private account.
    final nobody = entry.action.startsWith('due.') ? 'activity.unnamed' : 'activity.system';
    final who = entry.bySystem ? context.t(nobody) : entry.userName ?? context.t('activity.someone');
    return AppListRow(
      key: ValueKey('activity-${entry.id}'),
      title: activityName(context.strings, entry.action),
      caption: entry.createdAt == null ? who : '$who · ${formatMoment(context.strings, entry.createdAt!)}',
      status: entry.viaSupport ? context.t('activity.via_support', {'app': context.t('app.name')}) : null,
    );
  }
}
