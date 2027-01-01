import 'dart:async';

import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:lucide_icons_flutter/lucide_icons.dart';
import 'package:material_ui/material_ui.dart';

import '../../../app/app_strings.dart';
import '../../../core/widgets/widgets.dart';
import '../../transactions/transactions_feature.dart' show EyeAction, Feed, LoadError, OfflineNotice, OwnerGuard;
import '../data/scheduled_api.dart';
import '../domain/scheduled_item.dart';
import 'answers.dart';
import 'parts.dart';
import 'scheduled_form_screen.dart';
import 'scheduled_item_screen.dart';
import 'scheduled_providers.dart';

/// Opens the list of what repeats, with what waits for an answer first. It needs `scheduled.view`.
Future<void> openScheduled(BuildContext context) =>
    Navigator.of(context).push(MaterialPageRoute<void>(builder: (_) => const OwnerGuard(child: ScheduledScreen())));

/// The `scheduled` entry of the navigation: what waits for an answer, then what repeats, money out and money in.
class ScheduledScreen extends ConsumerWidget {
  const ScheduledScreen({super.key});

  static const OccurrenceQuery _waiting = (part: OccurrencePart.waiting, itemId: null);

  static Future<void> _refresh(WidgetRef ref) => Future.wait([
    ref.read(occurrencesLoaderProvider(_waiting).notifier).refresh(),
    for (final direction in FlowDirection.values) ref.read(scheduledItemsLoaderProvider(direction).notifier).refresh(),
  ]);

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final waiting = ref.watch(occurrencesProvider(_waiting));
    final lists = {
      for (final direction in FlowDirection.values) direction: ref.watch(scheduledItemsProvider(direction)),
    };
    final canAdd = ref.watch(canAddScheduledProvider);
    final all = [waiting, ...lists.values];
    final failed = lists.values.where((list) => !list.hasValue && list.hasError).firstOrNull?.error;
    final isLoading = all.any((list) => !list.hasValue && !list.hasError);
    final isEmpty = failed == null && !isLoading && all.every((list) => list.value?.items.isEmpty ?? false);
    return AppPage(
      title: context.t('scheduled.title'),
      onRefresh: () => _refresh(ref),
      actions: [if (!isEmpty) const EyeAction()],
      // The empty list has the button in its middle.
      bottom: canAdd && failed == null && !isLoading && !isEmpty
          ? AppButton(
              key: const Key('scheduled-add'),
              label: context.t('scheduled.add'),
              icon: LucideIcons.plus,
              onPressed: () => addScheduled(context),
            )
          : null,
      children: failed != null
          ? [LoadError(failed, onRetry: () => unawaited(_refresh(ref)))]
          : isLoading
          ? const [LoadingBlocks(rows: 5)]
          : isEmpty
          ? [
              EmptyState(
                message: context.t(canAdd ? 'scheduled.empty' : 'scheduled.empty_viewer'),
                actionLabel: canAdd ? context.t('scheduled.add') : null,
                actionIcon: LucideIcons.plus,
                onAction: canAdd ? () => addScheduled(context) : null,
              ),
            ]
          : [
              if (all.any((list) => list.value?.fromCache ?? false))
                OfflineNotice(onRetry: () => unawaited(_refresh(ref))),
              ..._waitingPart(context, ref, waiting),
              for (final MapEntry(key: direction, value: list) in lists.entries)
                if (list.value case final feed? when feed.items.isNotEmpty) ...[
                  SectionTitle(title: context.t('scheduled.directions.${direction.name}')),
                  const SizedBox(height: AppSpacing.sm),
                  AppListCard(
                    children: [
                      for (final item in feed.items)
                        ScheduledRow(
                          key: ValueKey('item-${item.id}'),
                          item: item,
                          onTap: () => openScheduledItem(context, item.id),
                        ),
                    ],
                  ),
                  MoreButton(
                    key: ValueKey('more-${direction.name}'),
                    feed: feed,
                    onMore: ref.read(scheduledItemsLoaderProvider(direction).notifier).loadMore,
                  ),
                  const SectionGap(),
                ],
            ],
    );
  }

  List<Widget> _waitingPart(BuildContext context, WidgetRef ref, AsyncValue<Feed<Occurrence>> waiting) {
    final feed = waiting.value;
    if (feed != null && feed.items.isEmpty) return const [];
    return [
      SectionTitle(title: context.t('scheduled.waiting.title')),
      if (feed == null)
        LoadError(waiting.error!, onRetry: () => ref.invalidate(occurrencesLoaderProvider(_waiting)))
      else ...[
        Text(context.t('scheduled.waiting.text'), style: AppText.caption),
        const SizedBox(height: AppSpacing.sm),
        AppListCard(
          key: const Key('scheduled-waiting'),
          children: [
            for (final occurrence in feed.items)
              OccurrenceRow(key: ValueKey('day-${occurrence.id}'), occurrence: occurrence),
          ],
        ),
        MoreButton(
          key: const Key('more-waiting'),
          feed: feed,
          onMore: ref.read(occurrencesLoaderProvider(_waiting).notifier).loadMore,
        ),
      ],
      const SectionGap(),
    ];
  }
}
