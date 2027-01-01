import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';

import '../../../app/app_strings.dart';
import '../../../core/api/api_failure.dart';
import '../../../core/money/money_formatter.dart';
import '../../../core/widgets/widgets.dart';
import '../../categories/categories_feature.dart' show CategoryIcon;
import '../../projects/projects_feature.dart' show counted, isolate;
import '../../transactions/transactions_feature.dart' show RecordRow, isLost, mayBeRecorded;
import '../domain/shared_expense.dart';

/// The sentence for [error], about a shared cost. After a lost answer to a write nobody knows what became of it.
String splitFailureMessage(AppStrings strings, Object error, {bool isWrite = false}) {
  if (isWrite && isLost(error)) return strings.t('contacts.error.maybe_done');
  // A field no form shows by itself: its own message says more than "check what you entered".
  if (error is ValidationFailure && error.fields.isNotEmpty) return error.first(error.fields.keys.first)!;
  final key = switch (error is ApiFailure ? error.code : '') {
    'split_needs_approval' => 'splits.error.needs_approval',
    'expense_already_split' => 'splits.error.already_split',
    'expense_has_several_lines' => 'splits.error.several_lines',
    'expense_is_not_spending' => 'splits.error.not_spending',
    'expense_pays_due' => 'splits.error.pays_due',
    'transaction_needs_approval' => 'transactions.error.needs_approval',
    'due_has_payments' => 'splits.remove.not',
    'due_busy' => 'dues.error.busy',
    'exchange_rate_missing' => 'transactions.rate_needed',
    'amount_out_of_range' => 'amount.too_large',
    'balance_out_of_range' => 'transactions.error.balance',
    'idempotency_in_progress' => 'dues.error.in_progress',
    'idempotency_key_reused' => 'splits.unsure.stuck',
    _ => null,
  };
  return key == null ? failureMessage(strings, error) : strings.t(key);
}

/// What to tell somebody who left the form before [failure] came. The next form sends anew, so it never promises that a
/// second try is safe.
String leftSplitMessage(AppStrings strings, ApiFailure failure, {required bool isNew}) => switch (failure) {
  _ when isNew && mayBeRecorded(failure) => strings.t('splits.unsure.stuck'),
  _ when isLost(failure) => strings.t('leave.maybe_saved'),
  _ => strings.t('leave.not_saved', {'reason': splitFailureMessage(strings, failure)}),
};

/// One shared cost in the list: what and when, with whom, and how much still comes back.
class SplitRow extends ConsumerWidget {
  const SplitRow(this.split, {super.key, required this.onTap});

  final SharedExpense split;
  final VoidCallback onTap;

  static const _names = 3;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final strings = context.strings;
    final names = [
      for (final share in split.shares)
        if (share.contact case final contact?) isolate(contact.name),
    ];
    final people = [
      ...names.take(_names),
      if (names.length > _names) counted(strings, 'people.story.more', names.length - _names),
    ].join(strings.t('common.list_separator'));
    return RecordRow(
      leading: CategoryIcon(icon: split.category?.icon ?? 'split', color: split.category?.color),
      title: split.title,
      onTap: onTap,
      lines: [
        Text(
          [
            strings.t('splits.with', {'names': people}),
            formatIsoDay(strings, split.day),
            if (split.group case final group?) isolate(group),
          ].join(' · '),
          style: AppText.caption,
        ),
      ],
      amount: split.isSettled
          ? StatusText(strings.t('splits.settled'), color: AppColors.positive)
          : Column(
              crossAxisAlignment: CrossAxisAlignment.end,
              mainAxisSize: MainAxisSize.min,
              children: [
                MoneyText(split.stillOwed, sign: MoneySign.none),
                Text(
                  strings.t('splits.still_of', {'amount': ref.watch(moneyFormatterProvider).format(split.othersPart)}),
                  style: AppText.caption,
                  textAlign: TextAlign.end,
                ),
              ],
            ),
    );
  }
}
