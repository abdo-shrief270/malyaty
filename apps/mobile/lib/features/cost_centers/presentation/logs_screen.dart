import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:lucide_icons_flutter/lucide_icons.dart';
import 'package:material_ui/material_ui.dart';

import '../../../app/app_strings.dart';
import '../../../core/api/api_failure.dart';
import '../../../core/session/session_providers.dart';
import '../../../core/widgets/widgets.dart';
import '../../holdings/holdings_feature.dart' show openOwned;
import '../../projects/projects_feature.dart' show MoreButton, WorkFeed;
import '../../transactions/transactions_feature.dart' show EyeAction, Loading, OfflineNotice;
import '../domain/cost_center.dart';
import 'cost_centers_providers.dart';
import 'log_form_screen.dart';
import 'parts.dart';

/// Opens all fuel and readings of the odometer of [id], the latest day first.
Future<void> openLogs(BuildContext context, String id) => openOwned<void>(context, _LogsScreen(id));

class _LogsScreen extends ConsumerWidget {
  const _LogsScreen(this.id);

  final String id;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final page = ref.watch(assetPageProvider(id));
    final logs = ref.watch(assetLogsProvider(id));
    final one = page.value?.value.one;
    final isGone = page.error is NotFoundFailure || logs.error is NotFoundFailure;
    final isStale = (page.value?.stale ?? true) || (logs.value?.fromCache ?? true);
    final mayLog = !isGone && !isStale && !one!.isArchived && ref.watch(canProvider('cost_centers.create'));
    void retry() => ref
      ..invalidate(assetPageLoaderProvider(id))
      ..invalidate(assetLogsLoaderProvider(id));
    return AppPage(
      title: context.t('cost_centers.log.all'),
      actions: const [EyeAction()],
      onRefresh: () => Future.wait([
        ref.read(assetPageLoaderProvider(id).notifier).refresh(),
        ref.read(assetLogsLoaderProvider(id).notifier).refresh(),
      ]),
      bottom: mayLog
          ? AppButton(
              key: const Key('logs-add'),
              label: context.t('cost_centers.log.action'),
              icon: LucideIcons.fuel,
              onPressed: () => addLog(
                context,
                one,
                wasFull: logs.value!.items.where((log) => log.litres != null).firstOrNull?.isFull ?? true,
              ),
            )
          : null,
      children: [
        if (isGone)
          EmptyState(message: context.t('cost_centers.gone'))
        else
          Loading<WorkFeed<AssetLog>>(
            value: logs,
            onRetry: retry,
            builder: (context, feed) => Column(
              crossAxisAlignment: CrossAxisAlignment.stretch,
              children: [
                if (feed.fromCache) OfflineNotice(onRetry: retry),
                if (one != null)
                  Padding(
                    padding: const EdgeInsetsDirectional.only(bottom: AppSpacing.md),
                    child: Text(one.name, style: AppText.body.copyWith(color: AppColors.muted)),
                  ),
                if (feed.items.isEmpty)
                  EmptyState(message: context.t('cost_centers.log.empty_all'))
                else
                  AppListCard(
                    children: [
                      for (final log in feed.items)
                        LogRow(
                          log,
                          key: ValueKey('log-${log.id}'),
                          isDetailed: true,
                          onTap: one != null && !isStale && (log.canUpdate || log.canDelete)
                              ? () => openLog(context, one, log)
                              : null,
                        ),
                    ],
                  ),
                MoreButton(feed: feed, onMore: ref.read(assetLogsLoaderProvider(id).notifier).loadMore),
              ],
            ),
          ),
      ],
    );
  }
}
