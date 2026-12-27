import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:lucide_icons_flutter/lucide_icons.dart';
import 'package:material_ui/material_ui.dart';

import '../../../app/app_strings.dart';
import '../../../core/session/session_providers.dart';
import '../../../core/widgets/widgets.dart';
import '../domain/transaction.dart';
import 'entry_form_screen.dart';
import 'parts.dart';
import 'transaction_screen.dart';
import 'transactions_providers.dart';
import 'transactions_screen.dart';

/// The home widget `recent_transactions`: the last few, or the way to the first one.
class RecentTransactions extends ConsumerWidget {
  const RecentTransactions({super.key});

  static const _count = 5;
  static const _all = TransactionQuery();

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    // Pulling the home screen down loads the capabilities again: the list follows.
    ref.listen(capabilitiesProvider, (before, now) {
      if (before?.value != null && now.value != null && !identical(before!.value, now.value)) {
        ref.invalidate(transactionFeedLoaderProvider(_all));
      }
    });
    final feed = ref.watch(transactionFeedProvider(_all));
    final isEmpty = feed.value?.items.isEmpty ?? true;
    final canCreate = ref.watch(canProvider('transactions.create'));
    return Column(
      key: const Key('recent-transactions'),
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        SectionTitle(
          title: context.t('transactions.recent'),
          actionLabel: isEmpty ? null : context.t('transactions.recent_all'),
          onAction: isEmpty ? null : () => openTransactions(context),
        ),
        const SizedBox(height: AppSpacing.sm),
        Loading<Feed<Transaction>>(
          value: feed,
          rows: 3,
          onRetry: () => ref.invalidate(transactionFeedLoaderProvider(_all)),
          builder: (context, feed) => feed.items.isEmpty
              ? EmptyState(
                  message: context.t(canCreate ? 'transactions.recent_empty' : 'transactions.empty_read_only'),
                  actionLabel: canCreate ? context.t('transactions.add') : null,
                  actionIcon: LucideIcons.plus,
                  onAction: canCreate ? () => addTransaction(context) : null,
                )
              : AppListCard(
                  children: [
                    for (final entry in feed.items.take(_count))
                      EntryRow(
                        key: ValueKey('recent-${entry.id}'),
                        entry: entry,
                        withDay: true,
                        onTap: () => openTransaction(context, entry.id),
                      ),
                  ],
                ),
        ),
      ],
    );
  }
}
