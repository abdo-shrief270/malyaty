import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:lucide_icons_flutter/lucide_icons.dart';
import 'package:material_ui/material_ui.dart';

import '../../../app/app_strings.dart';
import '../../../core/api/api_failure.dart';
import '../../../core/money/money_formatter.dart';
import '../../../core/widgets/widgets.dart';
import '../../contacts/contacts_feature.dart' show DueDirection, DueTotals;
import '../../projects/projects_feature.dart' show ConversionNote, MoreButton;
import '../../transactions/transactions_feature.dart' show EyeAction, LoadError, Loading, OfflineNotice, OwnerGuard;
import '../domain/people.dart';
import 'lend_screen.dart';
import 'parts.dart';
import 'people_providers.dart';

/// Opens who owes whom. It needs `people_ledger.view` and `dues.view`.
Future<void> openPeople(BuildContext context) =>
    Navigator.of(context).push(MaterialPageRoute<void>(builder: (_) => const OwnerGuard(child: PeopleScreen())));

/// The `people` entry of the navigation: what everybody owes you and what you owe, the most first. Whoever owes and is
/// owed stands in both lists.
class PeopleScreen extends ConsumerWidget {
  const PeopleScreen({super.key});

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    if (!ref.watch(seesPeopleProvider)) {
      return AppPage(
        title: context.t('people.title'),
        children: [LoadError(const ForbiddenFailure(code: 'forbidden'), onRetry: () {})],
      );
    }
    final feed = ref.watch(peopleProvider);
    final mayLend = ref.watch(mayLendProvider);
    final split = ref.watch(maySplitCostProvider);
    void retry() => ref.invalidate(peopleLoaderProvider);
    return AppPage(
      title: context.t('people.title'),
      actions: const [EyeAction()],
      onRefresh: ref.read(peopleLoaderProvider.notifier).refresh,
      bottom: mayLend || split != null
          ? Column(
              mainAxisSize: MainAxisSize.min,
              spacing: AppSpacing.sm,
              children: [
                if (split != null)
                  AppButton(
                    key: const Key('people-split'),
                    label: context.t('people.split'),
                    kind: mayLend ? AppButtonKind.secondary : AppButtonKind.primary,
                    icon: LucideIcons.split,
                    onPressed: () => split(context),
                  ),
                if (mayLend)
                  AppButton(
                    key: const Key('people-lend'),
                    label: context.t('people.lend.open'),
                    icon: LucideIcons.plus,
                    onPressed: () => lendMoney(context),
                  ),
              ],
            )
          : null,
      children: [
        Loading<PeopleFeed>(
          value: feed,
          onRetry: retry,
          rows: 6,
          builder: (context, feed) => Column(
            crossAxisAlignment: CrossAxisAlignment.stretch,
            children: [
              if (feed.fromCache) OfflineNotice(onRetry: retry),
              _Totals(feed),
              if (feed.items.isEmpty)
                EmptyState(message: context.t(mayLend ? 'people.empty.add' : 'people.empty.all'))
              else
                for (final direction in DueDirection.values) _Side(direction, feed),
              MoreButton(feed: feed, onMore: ref.read(peopleLoaderProvider.notifier).loadMore),
              QuietLine(
                key: const Key('people-not-counted'),
                icon: LucideIcons.info,
                text: context.t('people.not_counted'),
              ),
            ],
          ),
        ),
      ],
    );
  }
}

/// What everybody owes together, each way, as the API adds it up.
class _Totals extends ConsumerWidget {
  const _Totals(this.feed);

  final PeopleFeed feed;

  /// The currencies without a rate of one side. The totals name those of both together, so the people say which it is,
  /// as far as they are loaded.
  Set<String> _unconverted(DueTotals totals, DueDirection direction) => feed.nextCursor != null
      ? totals.unconverted.toSet()
      : {
          for (final balance in feed.items)
            for (final (person: _, direction: way, :side) in balance.sides)
              if (way == direction) ...side.unconverted,
        };

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final totals = totalsOf(feed.meta);
    if (totals == null) return const SizedBox.shrink();
    // Nothing of a side could be converted: that is no zero. The home page says it in the same words.
    final without = {
      for (final direction in DueDirection.values)
        if (_unconverted(totals, direction) case final missing
            when missing.isNotEmpty && totals.remaining[direction]!.amount == 0)
          direction: missing,
    };
    final others = totals.unconverted.where(
      (code) => without.length < 2 && !without.values.any((it) => it.contains(code)),
    );
    final label = ref.watch(moneyFormatterProvider).currencyLabel;
    return Padding(
      key: const Key('people-totals'),
      padding: const EdgeInsetsDirectional.only(bottom: AppSpacing.section),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          IntrinsicHeight(
            child: Row(
              crossAxisAlignment: CrossAxisAlignment.stretch,
              spacing: AppSpacing.md,
              children: [
                for (final direction in DueDirection.values)
                  Expanded(
                    child: StatTile(
                      key: ValueKey('people-total-${direction.name}'),
                      label: context.t('people.sides.${direction.name}'),
                      child: switch (without[direction]) {
                        null => MoneyText(
                          totals.remaining[direction]!,
                          sign: MoneySign.none,
                          style: AppText.statFigure,
                        ),
                        final missing => StatusText(
                          context.t('dues.tile.no_total', {
                            'currencies': missing.map(label).join(context.t('common.list_separator')),
                          }),
                        ),
                      },
                    ),
                  ),
              ],
            ),
          ),
          if (totals.isConverted || others.isNotEmpty)
            Padding(
              padding: const EdgeInsetsDirectional.only(top: AppSpacing.sm, start: AppSpacing.xs),
              child: ConversionNote(isConverted: totals.isConverted, unconverted: others.toList()),
            ),
        ],
      ),
    );
  }
}

class _Side extends StatelessWidget {
  const _Side(this.direction, this.feed);

  final DueDirection direction;
  final PeopleFeed feed;

  @override
  Widget build(BuildContext context) {
    final rows = [
      for (final balance in feed.items)
        for (final side in balance.sides)
          if (side.direction == direction) side,
    ];
    return Padding(
      key: ValueKey('people-${direction.name}'),
      padding: const EdgeInsetsDirectional.only(bottom: AppSpacing.section),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          SectionTitle(title: context.t('people.sides.${direction.name}')),
          const SizedBox(height: AppSpacing.sm),
          if (rows.isEmpty)
            Text(
              context.t(feed.nextCursor == null ? 'people.none.${direction.name}' : 'people.empty.further'),
              style: AppText.body.copyWith(color: AppColors.muted),
            )
          else
            AppListCard(
              children: [
                for (final row in rows) PersonRow(row, key: ValueKey('person-${row.person.id}-${direction.name}')),
              ],
            ),
        ],
      ),
    );
  }
}
