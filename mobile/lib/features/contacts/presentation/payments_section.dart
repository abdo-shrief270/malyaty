import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:lucide_icons_flutter/lucide_icons.dart';
import 'package:material_ui/material_ui.dart';

import '../../../app/app_strings.dart';
import '../../../core/session/session_providers.dart';
import '../../../core/widgets/widgets.dart';
import '../../transactions/transactions_feature.dart' show TransactionStatus, openTransaction;
import '../domain/due.dart';
import 'parts.dart';

/// The payments of a due: the day, the amount and what became of each, with the way to its transaction. One that is
/// private to somebody else says only that, and so does each for a role that does not show transactions. [onRemove] takes one off, where its `can.remove` allows it.
class PaymentsSection extends ConsumerWidget {
  const PaymentsSection({super.key, required this.due, required this.onRemove});

  final Due due;

  /// Null while something else is on its way.
  final ValueChanged<DuePayment>? onRemove;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final sees = ref.watch(canProvider('transactions.view'));
    return Column(
      key: const Key('due-payments'),
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        SectionTitle(title: context.t('dues.payments')),
        const SizedBox(height: AppSpacing.sm),
        AppListCard(
          children: [
            for (final payment in due.payments)
              Row(
                children: [
                  Expanded(child: _row(context, payment, sees: sees)),
                  if (payment.canRemove)
                    Padding(
                      padding: const EdgeInsetsDirectional.only(end: AppSpacing.sm),
                      child: IconButton(
                        key: ValueKey('payment-remove-${payment.id}'),
                        tooltip: context.t('dues.payment.remove'),
                        constraints: const BoxConstraints.tightFor(
                          width: AppSpacing.iconButton,
                          height: AppSpacing.iconButton,
                        ),
                        icon: const Icon(LucideIcons.x, size: 20, color: AppColors.muted),
                        onPressed: onRemove == null ? null : () => onRemove!(payment),
                      ),
                    ),
                ],
              ),
          ],
        ),
      ],
    );
  }

  Widget _row(BuildContext context, DuePayment payment, {required bool sees}) {
    final id = payment.transactionId;
    final isCancelled = payment.status == TransactionStatus.cancelled;
    return RecordRow(
      key: ValueKey('payment-${payment.id}'),
      title: formatIsoDay(context.strings, payment.day),
      faded: isCancelled,
      onTap: id == null || !sees ? null : () => openTransaction(context, id),
      amount: MoneyText(
        payment.amount,
        sign: MoneySign.none,
        style: isCancelled ? AppText.rowAmount.copyWith(color: AppColors.muted) : AppText.rowAmount,
      ),
      lines: [
        // Without the right to see transactions the API hides them all, private or not.
        if (payment.isHidden)
          Text(
            context.t(
              !sees
                  ? 'dues.payment.not_shown'
                  : due.direction == DueDirection.receivable
                  ? 'dues.payment.hidden_in'
                  : 'dues.payment.hidden_out',
            ),
            style: AppText.caption,
          ),
        if (isCancelled)
          StatusText(context.t('dues.payment.cancelled'), color: AppColors.muted)
        else if (payment.status != TransactionStatus.recorded)
          StatusText(context.t('dues.payment.waiting'), color: AppColors.attention),
      ],
    );
  }
}
