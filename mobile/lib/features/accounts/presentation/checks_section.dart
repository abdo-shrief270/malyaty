import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:lucide_icons_flutter/lucide_icons.dart';
import 'package:material_ui/material_ui.dart';

import '../../../app/app_strings.dart';
import '../../../core/money/money_formatter.dart';
import '../../../core/privacy/balance_visibility.dart';
import '../../../core/session/session_providers.dart';
import '../../../core/widgets/widgets.dart';
import '../../transactions/transactions_feature.dart' show TransactionStatus;
import '../domain/account.dart';
import '../domain/reconciliation.dart';
import 'parts.dart';
import 'reconcile_providers.dart';
import 'reconcile_screen.dart';

/// The earlier checks of [account]: the day, what there really was, and what came of the difference. For somebody who
/// cannot check the balance it shows only when there are any.
class ChecksSection extends ConsumerWidget {
  const ChecksSection(this.account, {super.key});

  final Account account;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final loaded = ref.watch(checksLoaderProvider(account.id));
    void retry() => ref.invalidate(checksLoaderProvider(account.id));
    final Widget content;
    if (loaded.hasError) {
      content = AccountsLoadError(loaded.error!, onRetry: retry);
    } else if (loaded.value case final checks?) {
      if (checks.items.isEmpty) {
        if (!account.canReconcile) return const SizedBox.shrink();
        content = Text(context.t('accounts.checks.empty'), style: AppText.caption);
      } else {
        content = Column(
          crossAxisAlignment: CrossAxisAlignment.stretch,
          children: [
            if (checks.stale)
              Padding(
                padding: const EdgeInsetsDirectional.only(bottom: AppSpacing.md),
                child: NoticeCard(
                  message: context.t('home.offline'),
                  actionLabel: context.t('common.try_again'),
                  onAction: retry,
                ),
              ),
            AppListCard(children: [for (final check in checks.items) _CheckRow(account, check)]),
            if (checks.nextCursor != null) ...[
              const SizedBox(height: AppSpacing.md),
              if (checks.moreError case final error?) AccountError(error),
              AppButton(
                key: const Key('checks-more'),
                label: context.t(checks.moreError == null ? 'common.show_more' : 'common.try_again'),
                kind: AppButtonKind.secondary,
                loading: checks.loadingMore,
                onPressed: () => ref.read(checksLoaderProvider(account.id).notifier).loadMore(),
              ),
            ],
          ],
        );
      }
    } else {
      content = const LoadingBlocks(rows: 1);
    }
    return Padding(
      padding: const EdgeInsetsDirectional.only(top: AppSpacing.section),
      child: Column(
        key: const Key('account-checks'),
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          SectionTitle(title: context.t('accounts.checks')),
          const SizedBox(height: AppSpacing.sm),
          content,
        ],
      ),
    );
  }
}

class _CheckRow extends ConsumerWidget {
  const _CheckRow(this.account, this.check);

  final Account account;
  final Reconciliation check;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final strings = context.strings;
    final hidden = ref.watch(balanceHiddenProvider);
    final correction = check.correction;
    final opens = correction != null && ref.watch(canProvider('transactions.view'));
    final difference = check.difference;
    final words = [
      // On a card the figure has no sign: what is no debt is said.
      if (!hidden && account.isCard && check.real.amount > 0) strings.t('accounts.paid_over'),
      if (difference.amount == 0)
        strings.t('accounts.checks.match')
      // "More" and "less" would give away what the figure hides.
      else if (hidden)
        strings.t('accounts.checks.difference')
      else
        strings.t('accounts.checks.${differenceKey(account, real: check.real, app: check.app)}', {
          'amount': ref.watch(moneyFormatterProvider).format(Money(difference.amount.abs(), difference.currency)),
        }),
      ?check.note,
    ];
    final row = Padding(
      padding: const EdgeInsetsDirectional.symmetric(horizontal: AppSpacing.cardPadding, vertical: AppSpacing.md),
      child: Row(
        children: [
          Expanded(
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                Text(formatIsoDay(strings, check.day), style: AppText.caption),
                MoneyText(check.real, sign: account.isCard ? MoneySign.none : MoneySign.auto),
                for (final line in words) Text(line, style: AppText.caption),
                if (correction != null)
                  StatusText(
                    strings.t(switch (correction.status) {
                      TransactionStatus.recorded => 'accounts.checks.correction',
                      TransactionStatus.cancelled => 'accounts.checks.correction_cancelled',
                      _ => 'accounts.checks.correction_waiting',
                    }),
                    color: switch (correction.status) {
                      TransactionStatus.recorded => AppColors.primaryStrong,
                      TransactionStatus.cancelled => AppColors.muted,
                      _ => AppColors.attention,
                    },
                  ),
              ],
            ),
          ),
          if (opens) const Icon(LucideIcons.chevronRightDir, size: 20, color: AppColors.muted),
        ],
      ),
    );
    // Read as one thing: the day, the amounts and what came of it.
    return MergeSemantics(
      key: ValueKey('check-${check.id}'),
      child: opens ? InkWell(onTap: () => openCorrection(context, correction), child: row) : row,
    );
  }
}
