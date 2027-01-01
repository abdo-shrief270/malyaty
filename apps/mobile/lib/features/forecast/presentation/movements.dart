import 'dart:async';

import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:lucide_icons_flutter/lucide_icons.dart';
import 'package:material_ui/material_ui.dart';

import '../../../app/app_strings.dart';
import '../../../core/session/session_providers.dart';
import '../../../core/widgets/widgets.dart';
import '../../contacts/contacts_feature.dart' show openDue;
import '../../goals/goals_feature.dart' show openGoal;
import '../../projects/projects_feature.dart' show isolate;
import '../../scheduled/scheduled_feature.dart' show openScheduledItem;
import '../../transactions/transactions_feature.dart' show RecordRow, RoundIcon, openTransaction;
import '../domain/forecast.dart';
import 'words.dart';

/// Opens the page of a credit card by the id of its account.
typedef CardOpener = void Function(BuildContext context, String accountId);

/// Null until the cards hand their page in with `use`, from the `onStart` of their `Feature`. A statement in a list leads
/// nowhere until then.
class CardDoor extends Notifier<CardOpener?> {
  @override
  CardOpener? build() => null;

  void use(CardOpener open) => state = open;
}

final cardDoorProvider = NotifierProvider<CardDoor, CardOpener?>(CardDoor.new);

IconData movementIcon(Movement movement) => movement.isIn
    ? LucideIcons.arrowDownLeft
    : switch (movement.kind) {
        'variable_bill' => LucideIcons.plug,
        'subscription' => LucideIcons.calendarClock,
        'recurring_expense' => LucideIcons.house,
        'loan' => LucideIcons.landmark,
        'installment' || 'card_installment' || 'card_statement' => LucideIcons.creditCard,
        'gameya' => LucideIcons.users,
        'goal' => LucideIcons.target,
        'invoice' => LucideIcons.fileText,
        _ => movement.recordType == 'due' ? LucideIcons.handshake : LucideIcons.arrowUpRight,
      };

/// The way to the page of a movement, or null when there is none that the member may see. Records nobody here knows have
/// none.
VoidCallback? movementOpener(BuildContext context, WidgetRef ref, Movement movement) {
  final Movement(:recordId, :itemId) = movement;
  bool can(String permission) => ref.watch(canProvider(permission));
  final card = ref.watch(cardDoorProvider);
  return switch (movement.recordType) {
    'scheduled_occurrence' when itemId != null && can('scheduled.view') => () => unawaited(
      openScheduledItem(context, itemId),
    ),
    'transaction' when can('transactions.view') => () => unawaited(openTransaction(context, recordId)),
    'due' when can('dues.view') => () => unawaited(openDue(context, recordId)),
    'goal' when can('goals.view') => () => unawaited(openGoal(context, recordId)),
    'credit_card' when card != null && can('credit_cards.view') => () => card(context, recordId),
    _ => null,
  };
}

/// Something that comes in or goes out. [date] says the day where no heading does.
class MovementRow extends ConsumerWidget {
  const MovementRow(this.movement, {super.key, required this.words, this.date});

  final Movement movement;
  final AheadWords words;
  final String? date;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final Movement(:isIn, :isDone, :isLate, :contact) = movement;
    final name = words.nameOf(movement);
    final caption = [
      if (isLate) context.t('forecast.movement.was_due', {'day': words.day(movement.plannedOn)}) else ?date,
      if (contact != null && contact != name) isolate(contact),
    ].join(' · ');
    return RecordRow(
      leading: RoundIcon(
        isDone ? LucideIcons.check : movementIcon(movement),
        color: isDone ? AppColors.muted : AppColors.primaryStrong,
      ),
      title: name,
      onTap: movementOpener(context, ref, movement),
      lines: [
        if (caption.isNotEmpty) Text(caption, style: AppText.caption),
        if (isDone)
          StatusText(context.t('forecast.movement.done.${isIn ? 'in' : 'out'}'), color: AppColors.positive)
        else if (isLate)
          StatusText(context.t('forecast.movement.late')),
        // Never said of what is recorded: that is in the balance.
        if (!movement.counts && !isDone)
          Text(
            context.t(
              movement.kind == 'card_installment'
                  ? 'forecast.movement.on_card'
                  : movement.worth == null
                  ? 'forecast.movement.no_rate'
                  : 'forecast.movement.aside',
            ),
            style: AppText.caption,
          ),
      ],
      amount: Row(
        mainAxisSize: MainAxisSize.min,
        crossAxisAlignment: CrossAxisAlignment.baseline,
        textBaseline: TextBaseline.alphabetic,
        children: [
          if (movement.isEstimate && !isDone)
            Padding(
              padding: const EdgeInsetsDirectional.only(end: 6),
              child: Text(context.t('forecast.about'), style: AppText.caption),
            ),
          Flexible(
            child: MoneyText(
              movement.amount,
              sign: isIn ? MoneySign.incoming : MoneySign.none,
              style: isDone ? AppText.rowAmount.copyWith(color: AppColors.muted) : AppText.rowAmount,
            ),
          ),
        ],
      ),
    );
  }
}

/// Income that is due and that nobody confirmed, such as the salary on payday. It is not in the number beside it, and says
/// so. The way to it is the page of what repeats, where it is confirmed.
class WaitingIncome extends ConsumerWidget {
  const WaitingIncome(this.movements, {super.key, required this.words});

  final List<Movement> movements;
  final AheadWords words;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final canOpenItem = ref.watch(canProvider('scheduled.view'));
    return Column(
      crossAxisAlignment: CrossAxisAlignment.start,
      children: [
        for (final movement in movements)
          Padding(
            padding: const EdgeInsetsDirectional.only(top: AppSpacing.sm),
            child: NoticeCard(
              key: ValueKey('waiting-${movement.recordId}'),
              message: context.t(
                movement.plannedOn.compareTo(movement.on) < 0 || words.isOld
                    ? 'forecast.waiting.late'
                    : 'forecast.waiting.today',
                {
                  'title': isolate(words.nameOf(movement)),
                  'amount': words.format.format(movement.amount),
                  'day': words.longDay(movement.plannedOn),
                },
              ),
              actionLabel: context.t('forecast.waiting.open'),
              onAction: switch (movement.itemId) {
                final item? when canOpenItem => () => unawaited(openScheduledItem(context, item)),
                _ => movementOpener(context, ref, movement),
              },
            ),
          ),
      ],
    );
  }
}
