import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:lucide_icons_flutter/lucide_icons.dart';
import 'package:material_ui/material_ui.dart';

import '../../../app/app_strings.dart';
import '../../../core/session/session_providers.dart';
import '../../../core/widgets/widgets.dart';
import '../../projects/projects_feature.dart' show ChosenMark, MoreButton, WorkFeed;
import '../../transactions/transactions_feature.dart' show LoadError, OfflineNotice, OwnerGuard;
import '../domain/cost_center.dart';
import 'asset_form_screen.dart';
import 'asset_words.dart';
import 'cost_centers_providers.dart';

/// Picks a car or another thing in a sheet, or a new one. [currentId] is the one the record has already, and is marked.
/// With [type] only the ones of that type. What is archived takes no new records, so it is not offered. Returns null when the
/// sheet was closed without a choice, and when the workspace changed.
///
/// It needs `cost_centers.view`: ask `canProvider` before offering it.
Future<CostCenter?> pickCostCenter(BuildContext context, {String? currentId, CostCenterType? type}) =>
    showModalBottomSheet<CostCenter>(
      context: context,
      isScrollControlled: true,
      useSafeArea: true,
      builder: (_) => OwnerGuard(
        isSheet: true,
        child: _CostCenterPicker(query: (type: type, isArchived: false), currentId: currentId),
      ),
    );

class _CostCenterPicker extends ConsumerWidget {
  const _CostCenterPicker({required this.query, required this.currentId});

  final CostCenterQuery query;
  final String? currentId;

  @override
  Widget build(BuildContext context, WidgetRef ref) => SizedBox(
    height: MediaQuery.sizeOf(context).height * 0.7,
    child: Column(
      crossAxisAlignment: CrossAxisAlignment.start,
      children: [
        Padding(
          padding: const EdgeInsetsDirectional.symmetric(horizontal: AppSpacing.gutter),
          child: Semantics(header: true, child: Text(context.t('cost_centers.title'), style: AppText.sectionTitle)),
        ),
        const SizedBox(height: AppSpacing.sm),
        Expanded(
          child: ListView(
            padding: const EdgeInsetsDirectional.only(bottom: AppSpacing.lg),
            children: _rows(context, ref),
          ),
        ),
      ],
    ),
  );

  List<Widget> _rows(BuildContext context, WidgetRef ref) {
    Widget inset(Widget child) => Padding(
      padding: const EdgeInsetsDirectional.symmetric(horizontal: AppSpacing.gutter),
      child: child,
    );
    final loader = costCenterFeedLoaderProvider(query);
    final AsyncValue<WorkFeed<CostCenter>> feed = ref.watch(costCenterFeedProvider(query));
    void retry() => ref.invalidate(loader);
    final value = feed.value;
    if (value == null) {
      return [inset(feed.hasError ? LoadError(feed.error!, onRetry: retry) : const LoadingBlocks(rows: 3))];
    }
    final words = AssetWords.of(context, ref);
    final canAdd = ref.watch(canProvider('cost_centers.create'));
    return [
      if (value.fromCache) inset(OfflineNotice(onRetry: retry)),
      for (final one in value.items)
        AppListRow(
          key: ValueKey('pick-asset-${one.id}'),
          leading: Icon(costCenterIcon(one.type), color: AppColors.primaryStrong),
          title: one.name,
          caption: words.about(one),
          trailing: one.id == currentId ? const ChosenMark() : null,
          onTap: () => Navigator.of(context).pop(one),
        ),
      if (value.items.isEmpty)
        inset(EmptyState(message: context.t(canAdd ? 'cost_centers.empty' : 'cost_centers.empty_viewer'))),
      if (canAdd)
        inset(
          AppButton(
            key: const Key('asset-picker-add'),
            label: context.t('cost_centers.add'),
            kind: AppButtonKind.text,
            icon: LucideIcons.plus,
            onPressed: () async {
              // A new one is the one that was wanted.
              final added = await addCostCenter(context);
              if (added != null && context.mounted) Navigator.of(context).pop(added);
            },
          ),
        ),
      inset(MoreButton(feed: value, onMore: ref.read(loader.notifier).loadMore)),
    ];
  }
}
