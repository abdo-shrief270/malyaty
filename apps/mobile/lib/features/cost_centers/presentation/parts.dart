import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:lucide_icons_flutter/lucide_icons.dart';
import 'package:material_ui/material_ui.dart';

import '../../../app/app_strings.dart';
import '../../../core/session/session_providers.dart';
import '../../../core/widgets/widgets.dart';
import '../../projects/projects_feature.dart' show isolate;
import '../../transactions/transactions_feature.dart' show RecordRow, RoundIcon, pickedCostCentersProvider;
import '../domain/cost_center.dart';
import 'asset_words.dart';

/// The refusals of cost_centers.yaml in the words of the app.
const costCenterCodes = {
  'cost_center_in_use': 'cost_centers.error.in_use',
  'cost_center_is_archived': 'cost_centers.error.is_archived',
  'reminder_limit_reached': 'cost_centers.error.reminder_limit',
  'reminder_is_done': 'cost_centers.error.reminder_is_done',
  'transaction_has_log': 'cost_centers.error.has_log',
};

/// May record an expense for one of them, in the form for all expenses.
final maySpendOnItProvider = Provider<bool>(
  (ref) =>
      ref.watch(canProvider('transactions.view')) &&
      ref.watch(canProvider('transactions.create')) &&
      ref.watch(pickedCostCentersProvider) != null,
);

/// One of them in a list.
class CostCenterRow extends ConsumerWidget {
  const CostCenterRow(this.one, {super.key, required this.onTap});

  final CostCenter one;
  final VoidCallback onTap;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final words = AssetWords.of(context, ref);
    return RecordRow(
      leading: RoundIcon(costCenterIcon(one.type)),
      title: one.name,
      lines: [Text(words.about(one), style: AppText.caption)],
      amount: one.odometer == null
          ? null
          : Text(words.km(one.odometer!.value), style: AppText.body.copyWith(color: AppColors.muted)),
      onTap: onTap,
    );
  }
}

/// Fuel or a reading of the odometer. On the page of all of them it also says what is rarely asked for.
class LogRow extends ConsumerWidget {
  const LogRow(this.log, {super.key, this.isDetailed = false, required this.onTap});

  final AssetLog log;
  final bool isDetailed;
  final VoidCallback? onTap;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final words = AssetWords.of(context, ref);
    final AssetLog(:expense, :note) = log;
    return RecordRow(
      leading: RoundIcon(log.litres == null ? LucideIcons.gauge : LucideIcons.fuel),
      title: words.logTitle(log),
      lines: [
        Text(
          [words.logCaption(log), if (isDetailed && log.isFull) context.t('cost_centers.log.was_full')].join(' · '),
          style: AppText.caption,
        ),
        if (expense != null && expense.isPart)
          Text(context.t('cost_centers.log.part_of', {'total': words.money(expense.total)}), style: AppText.caption),
        if (isDetailed && note != null && note.isNotEmpty) Text(note, style: AppText.caption),
        if (expense?.isPending ?? false) StatusText(context.t('cost_centers.log.waiting')),
      ],
      amount: expense == null ? null : MoneyText(expense.amount),
      onTap: onTap,
    );
  }
}

/// Something to remember: when it is due, and how long that is or what it may cost. On the home page it says [ofWhat] too.
class ReminderRow extends ConsumerWidget {
  const ReminderRow(this.reminder, {super.key, this.ofWhat = false, required this.onTap});

  final AssetReminder reminder;
  final bool ofWhat;
  final VoidCallback? onTap;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final words = AssetWords.of(context, ref);
    final AssetReminder(:amount, :isMarked, :isDone) = reminder;
    final left = words.left(reminder);
    final Widget? leftText = isDone
        ? StatusText(context.t('cost_centers.reminder.is_done'), color: AppColors.positive)
        : left == null
        ? null
        : isMarked
        ? StatusText(left)
        : Text(left, style: AppText.caption);
    return RecordRow(
      leading: RoundIcon(reminderIcon(reminder.title)),
      title: reminder.title,
      faded: isDone,
      lines: [
        Text(
          [if (ofWhat) isolate(reminder.assetName), words.due(reminder)].where((part) => part.isNotEmpty).join(' · '),
          style: AppText.caption,
        ),
        // Beside an amount only what matters now.
        if (amount != null && (isMarked || isDone || reminder.state == ReminderState.snoozed)) ?leftText,
      ],
      amount: amount == null ? leftText : MoneyText(amount),
      onTap: onTap,
    );
  }
}
