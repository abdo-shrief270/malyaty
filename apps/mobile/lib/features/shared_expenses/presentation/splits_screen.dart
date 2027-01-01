import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:lucide_icons_flutter/lucide_icons.dart';
import 'package:material_ui/material_ui.dart';

import '../../../app/app_strings.dart';
import '../../../core/api/api_failure.dart';
import '../../../core/widgets/widgets.dart';
import '../../people_ledger/people_ledger_feature.dart' show maySplitCostProvider;
import '../../projects/projects_feature.dart' show MoreButton, workOwnerProvider;
import '../../transactions/transactions_feature.dart'
    show EyeAction, FilterChips, FilterChoice, LoadError, Loading, OfflineNotice, OwnerGuard;
import '../domain/shared_expense.dart';
import 'parts.dart';
import 'split_screen.dart';
import 'splits_providers.dart';

/// Opens the costs that were split. It needs `shared_expenses.view`, `transactions.view` and `dues.view`.
Future<void> openSplits(BuildContext context) =>
    Navigator.of(context).push(MaterialPageRoute<void>(builder: (_) => const OwnerGuard(child: SplitsScreen())));

/// The `shared_expenses` entry of the navigation: the costs that were split, the newest first, and who still owes of them.
class SplitsScreen extends ConsumerWidget {
  const SplitsScreen({super.key});

  // Another workspace starts anew, with all of them.
  @override
  Widget build(BuildContext context, WidgetRef ref) => _Splits(key: ValueKey(ref.watch(workOwnerProvider)));
}

class _Splits extends ConsumerStatefulWidget {
  const _Splits({super.key});

  @override
  ConsumerState<_Splits> createState() => _SplitsState();
}

class _SplitsState extends ConsumerState<_Splits> {
  SplitShow _show = SplitShow.all;

  void _retry() => ref.invalidate(splitFeedLoaderProvider(_show));

  @override
  Widget build(BuildContext context) {
    if (!ref.watch(seesSplitsProvider)) {
      return AppPage(
        title: context.t('splits.title'),
        children: [LoadError(const ForbiddenFailure(code: 'forbidden'), onRetry: () {})],
      );
    }
    final add = ref.watch(maySplitCostProvider);
    return AppPage(
      title: context.t('splits.title'),
      actions: const [EyeAction()],
      onRefresh: () => ref.read(splitFeedLoaderProvider(_show).notifier).refresh(),
      bottom: add == null
          ? null
          : AppButton(
              key: const Key('splits-add'),
              label: context.t('splits.add'),
              icon: LucideIcons.plus,
              onPressed: () => add(context),
            ),
      children: [
        FilterChips(
          label: context.t('splits.chips.label'),
          children: [
            for (final show in SplitShow.values)
              FilterChoice(
                key: ValueKey('splits-${show.name}'),
                label: context.t('splits.chips.${show.name}'),
                selected: show == _show,
                onTap: () => setState(() => _show = show),
              ),
          ],
        ),
        const SizedBox(height: AppSpacing.md),
        Loading<SplitFeed>(
          value: ref.watch(splitFeedProvider(_show)),
          onRetry: _retry,
          rows: 5,
          builder: (context, feed) => Column(
            crossAxisAlignment: CrossAxisAlignment.stretch,
            children: [
              if (feed.fromCache) OfflineNotice(onRetry: _retry),
              if (feed.items.isEmpty)
                EmptyState(
                  message: context.t('splits.empty.${_show == SplitShow.all && add != null ? 'add' : _show.name}'),
                )
              else
                AppListCard(
                  children: [
                    for (final split in feed.items)
                      SplitRow(split, key: ValueKey('split-${split.id}'), onTap: () => openSplit(context, split.id)),
                  ],
                ),
              MoreButton(feed: feed, onMore: ref.read(splitFeedLoaderProvider(_show).notifier).loadMore),
            ],
          ),
        ),
      ],
    );
  }
}
