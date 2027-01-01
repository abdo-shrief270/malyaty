import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:lucide_icons_flutter/lucide_icons.dart';
import 'package:material_ui/material_ui.dart';

import '../../../app/app_strings.dart';
import '../../../core/api/api_failure.dart';
import '../../../core/session/session_providers.dart';
import '../../../core/widgets/widgets.dart';
import '../../holdings/holdings_feature.dart' show openOwned;
import '../../projects/projects_feature.dart' show MoreButton, WorkFeed, workOwnerProvider;
import '../../transactions/transactions_feature.dart' show LoadError, Loading, OfflineNotice;
import '../domain/cost_center.dart';
import 'asset_form_screen.dart';
import 'asset_screen.dart';
import 'cost_centers_providers.dart';
import 'parts.dart';

/// Opens the list of all of them, or the archive, also when there is only one. It needs `cost_centers.view`.
Future<void> openCostCenters(BuildContext context, {bool isArchived = false}) =>
    openOwned<void>(context, _Assets((type: null, isArchived: isArchived)));

/// The `cost_centers` entry of the navigation: the cars and other things that cost money to run. With only one, this is
/// its page.
class AssetsScreen extends ConsumerWidget {
  const AssetsScreen({super.key});

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final feed = ref.watch(costCenterFeedProvider(costCentersInUse)).value;
    // Another workspace starts anew.
    final owner = ref.watch(workOwnerProvider);
    if (feed != null && feed.nextCursor == null && feed.items.length == 1) {
      final id = feed.items.single.id;
      return AssetScreen(id, key: ValueKey('$owner.$id'), isAlone: true);
    }
    return _Assets(costCentersInUse, key: ValueKey(owner));
  }
}

class _Assets extends ConsumerWidget {
  const _Assets(this.query, {super.key});

  final CostCenterQuery query;

  Future<void> _add(BuildContext context, WidgetRef ref, {required bool isFirst}) async {
    final added = await addCostCenter(context);
    // The first one takes the place of this list.
    if (added != null && !isFirst && context.mounted) await openAsset(context, added.id);
  }

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final feed = ref.watch(costCenterFeedProvider(query));
    final isArchive = query.isArchived;
    final title = context.t(isArchive ? 'cost_centers.archive.title' : 'cost_centers.title');
    void retry() => ref.invalidate(costCenterFeedLoaderProvider(query));
    if (!feed.hasValue && feed.error is ForbiddenFailure) {
      return AppPage(
        title: title,
        children: [LoadError(feed.error!, onRetry: retry)],
      );
    }
    final canAdd = !isArchive && ref.watch(canProvider('cost_centers.create'));
    final isFirst = feed.value?.items.isEmpty ?? false;
    return AppPage(
      title: title,
      onRefresh: () => ref.read(costCenterFeedLoaderProvider(query).notifier).refresh(),
      bottom: canAdd
          ? AppButton(
              key: const Key('assets-add'),
              label: context.t('cost_centers.add'),
              icon: LucideIcons.plus,
              onPressed: () => _add(context, ref, isFirst: isFirst),
            )
          : null,
      children: [
        Loading<WorkFeed<CostCenter>>(
          value: feed,
          onRetry: retry,
          builder: (context, feed) => Column(
            crossAxisAlignment: CrossAxisAlignment.stretch,
            children: [
              if (feed.fromCache) OfflineNotice(onRetry: retry),
              if (feed.items.isEmpty)
                EmptyState(
                  message: context.t(
                    isArchive
                        ? 'cost_centers.archive.empty'
                        : canAdd
                        ? 'cost_centers.empty'
                        : 'cost_centers.empty_viewer',
                  ),
                )
              else
                AppListCard(
                  children: [
                    for (final one in feed.items)
                      CostCenterRow(one, key: ValueKey('asset-${one.id}'), onTap: () => openAsset(context, one.id)),
                  ],
                ),
              MoreButton(feed: feed, onMore: ref.read(costCenterFeedLoaderProvider(query).notifier).loadMore),
              if (!isArchive) const ArchiveLink(),
            ],
          ),
        ),
      ],
    );
  }
}

/// The way to what is put away.
class ArchiveLink extends StatelessWidget {
  const ArchiveLink({super.key});

  @override
  Widget build(BuildContext context) => Padding(
    padding: const EdgeInsetsDirectional.only(top: AppSpacing.md),
    child: Align(
      alignment: AlignmentDirectional.centerStart,
      child: AppButton(
        key: const Key('assets-archive'),
        label: context.t('cost_centers.archive.title'),
        kind: AppButtonKind.text,
        icon: LucideIcons.archive,
        expand: false,
        onPressed: () => openCostCenters(context, isArchived: true),
      ),
    ),
  );
}
