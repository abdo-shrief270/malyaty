import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:lucide_icons_flutter/lucide_icons.dart';
import 'package:material_ui/material_ui.dart';

import '../../../app/app_strings.dart';
import '../../../core/session/session_providers.dart';
import '../../../core/widgets/widgets.dart';
import '../../transactions/transactions_feature.dart' show Loading;
import '../domain/holding.dart';
import 'holding_words.dart';
import 'holdings_providers.dart';
import 'worth_chart.dart';
import 'worth_screen.dart';

/// The home widget `net_worth`: all somebody owns less what they owe, and where it went in a year.
class NetWorthWidget extends ConsumerWidget {
  const NetWorthWidget({super.key});

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final loaded = ref.watch(netWorthWidgetProvider);
    // The API has nothing for it: the member may not see it any more.
    if (loaded.hasValue && loaded.value == null) return const SizedBox.shrink();
    return Column(
      key: const Key('net-worth-widget'),
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        SectionTitle(
          title: context.t('worth.title'),
          actionLabel: loaded.hasValue ? context.t('worth.see_all') : null,
          onAction: () => openWorth(context),
        ),
        const SizedBox(height: AppSpacing.sm),
        Loading<NetWorth?>(
          value: loaded,
          rows: 2,
          onRetry: () => ref.invalidate(netWorthWidgetLoaderProvider),
          builder: (context, worth) => _content(context, ref, worth!),
        ),
      ],
    );
  }

  Widget _content(BuildContext context, WidgetRef ref, NetWorth worth) {
    final NetWorth(:net, :points, :missingCurrencies, :withoutPrice) = worth;
    final canAdd = ref.watch(canProvider('holdings.create'));
    final isNothing =
        worth.assets.amount == 0 && worth.liabilities.amount == 0 && withoutPrice.isEmpty && missingCurrencies.isEmpty;
    if (isNothing) {
      return EmptyState(
        message: context.t(canAdd ? 'worth.widget_empty' : 'worth.empty_viewer'),
        actionLabel: canAdd ? context.t('worth.add') : null,
        actionIcon: LucideIcons.plus,
        onAction: canAdd ? () => addOwned(context) : null,
      );
    }
    final words = HoldingWords.of(context, ref);
    final changed = words.changed(worth.change);
    return Material(
      color: AppColors.surface,
      borderRadius: BorderRadius.circular(AppRadius.card),
      clipBehavior: Clip.antiAlias,
      child: MergeSemantics(
        child: InkWell(
          key: const Key('home-net-worth'),
          onTap: () => openWorth(context),
          child: Padding(
            padding: const EdgeInsetsDirectional.all(AppSpacing.cardPadding),
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.stretch,
              children: [
                Text(context.t('worth.net'), style: AppText.caption),
                MoneyText(net, style: AppText.pageTitle),
                if (changed != null) Text(changed, style: AppText.caption),
                if (points.length > 1) ...[
                  const SizedBox(height: AppSpacing.md),
                  WorthSpark(
                    points: [for (final point in points) (day: point.day, amount: point.net.amount)],
                    currency: net.currency,
                  ),
                ],
                for (final gap in [
                  if (missingCurrencies.isNotEmpty)
                    context.t('worth.missing.currency', {'currencies': words.join(missingCurrencies)}),
                  if (withoutPrice.isNotEmpty) context.t('worth.missing.price', {'names': words.names(withoutPrice)}),
                ])
                  Padding(
                    padding: const EdgeInsetsDirectional.only(top: AppSpacing.sm),
                    child: Text(gap, style: AppText.caption),
                  ),
              ],
            ),
          ),
        ),
      ),
    );
  }
}
