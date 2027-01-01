import 'dart:async';

import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:lucide_icons_flutter/lucide_icons.dart';
import 'package:material_ui/material_ui.dart';

import '../../../app/app_strings.dart';
import '../../../core/api/api_failure.dart';
import '../../../core/money/money_formatter.dart';
import '../../../core/session/session_providers.dart';
import '../../../core/widgets/widgets.dart';
import '../../contacts/contacts_feature.dart' show DueDirection, isAloneProvider, openContact;
import '../../projects/projects_feature.dart' show HandedIn;
import '../../transactions/transactions_feature.dart' show RecordRow;
import '../domain/people.dart';
import 'words.dart';

// What loans and shared costs say and show alike. `shared_expenses` uses it too.

/// Opens the form that splits a cost. `shared_expenses` hands it in: it knows this feature and this one does not know it.
typedef SplitCost = void Function(BuildContext context);

final splitCostProvider = NotifierProvider<HandedIn<SplitCost>, SplitCost?>(HandedIn.new);

/// [splitCostProvider] for whoever may split a cost they record with it. Null hides the button.
final maySplitCostProvider = Provider<SplitCost?>((ref) {
  const needed = ['shared_expenses.create', 'dues.create', 'contacts.view', 'transactions.create', 'accounts.view'];
  return needed.every((it) => ref.watch(canProvider(it))) ? ref.watch(splitCostProvider) : null;
});

/// To what is wrong, or to what is said at the top of a form.
void scrollToTop(BuildContext context) {
  final scroll = PrimaryScrollController.maybeOf(context);
  if (scroll?.hasClients ?? false) {
    unawaited(scroll!.animateTo(0, duration: const Duration(milliseconds: 200), curve: Curves.easeOut));
  }
}

/// Which sentence of [words] says what may have become of something after [failure].
String unsureKey(String words, ApiFailure failure, {required bool isStuck}) => isStuck
    ? '$words.stuck'
    : failure.code == 'idempotency_in_progress'
    ? '$words.running'
    : '$words.lost';

/// A sentence in red under a form or above a button.
class ErrorLine extends StatelessWidget {
  const ErrorLine(this.message, {super.key});

  final String? message;

  @override
  Widget build(BuildContext context) => message == null
      ? const SizedBox.shrink()
      : Padding(
          padding: const EdgeInsetsDirectional.only(bottom: AppSpacing.md),
          child: Semantics(
            liveRegion: true,
            child: Text(
              message!,
              key: const Key('form-error'),
              style: AppText.body.copyWith(color: AppColors.danger),
            ),
          ),
        );
}

/// A quiet line with an icon before it.
class QuietLine extends StatelessWidget {
  const QuietLine({super.key, required this.icon, required this.text});

  final IconData icon;
  final String text;

  @override
  Widget build(BuildContext context) => Padding(
    padding: const EdgeInsetsDirectional.only(top: AppSpacing.md, start: AppSpacing.xs, end: AppSpacing.xs),
    child: Row(
      crossAxisAlignment: CrossAxisAlignment.start,
      spacing: AppSpacing.sm,
      children: [
        Icon(icon, size: 18, color: AppColors.muted),
        Expanded(child: Text(text, style: AppText.caption)),
      ],
    ),
  );
}

/// Money of a private account that somebody owes: everybody who may see what is owed sees who, how much and what for, and
/// nothing of the account. Nothing to say in a workspace of one.
class OthersSeeNotice extends ConsumerWidget {
  const OthersSeeNotice({super.key});

  @override
  Widget build(BuildContext context, WidgetRef ref) => ref.watch(isAloneProvider)
      ? const SizedBox.shrink()
      : QuietLine(key: const Key('others-see'), icon: LucideIcons.lock, text: context.t('people.others_see'));
}

/// Folds what is seldom needed in and out.
class MoreDetails extends StatelessWidget {
  const MoreDetails({super.key, required this.isOpen, required this.onTap});

  final bool isOpen;
  final VoidCallback onTap;

  @override
  Widget build(BuildContext context) => Align(
    alignment: AlignmentDirectional.centerStart,
    child: AppButton(
      label: context.t(isOpen ? 'transactions.less' : 'transactions.more'),
      kind: AppButtonKind.text,
      icon: isOpen ? LucideIcons.chevronUp : LucideIcons.chevronDown,
      expand: false,
      onPressed: onTap,
    ),
  );
}

/// A label and what it says, at the two ends of a line, or under each other where they do not fit beside each other. With
/// [onTap] it leads somewhere.
class FactRow extends StatelessWidget {
  const FactRow({super.key, required this.label, required this.value, this.onTap, this.strong = false});

  FactRow.words({Key? key, required String label, required String text, VoidCallback? onTap})
    : this(
        key: key,
        label: label,
        value: Text(
          text,
          textAlign: TextAlign.end,
          style: AppText.body.copyWith(
            color: onTap == null ? AppColors.ink : AppColors.primary,
            fontWeight: onTap == null ? null : FontWeight.w600,
          ),
        ),
        onTap: onTap,
      );

  final String label;
  final Widget value;
  final VoidCallback? onTap;

  /// The one that matters most of the card.
  final bool strong;

  @override
  Widget build(BuildContext context) => MergeSemantics(
    child: InkWell(
      onTap: onTap,
      child: ConstrainedBox(
        constraints: const BoxConstraints(minHeight: AppSpacing.touch, minWidth: double.infinity),
        child: Padding(
          padding: const EdgeInsetsDirectional.symmetric(horizontal: AppSpacing.cardPadding, vertical: AppSpacing.md),
          child: Wrap(
            alignment: WrapAlignment.spaceBetween,
            crossAxisAlignment: WrapCrossAlignment.center,
            spacing: AppSpacing.lg,
            runSpacing: AppSpacing.xs,
            children: [
              Text(label, style: strong ? AppText.rowTitle : AppText.body.copyWith(color: AppColors.muted)),
              value,
            ],
          ),
        ),
      ),
    ),
  );
}

/// One person in one direction: why, how much is left and until when. It opens the page of the person, for whoever may
/// see that. [signed] says also who owes whom, where both stand in one list.
class PersonRow extends ConsumerWidget {
  const PersonRow(this.row, {super.key, this.signed = false});

  final PersonSide row;
  final bool signed;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final (:person, :direction, :side) = row;
    final strings = context.strings;
    final story = storyOf(strings, ref.watch(moneyFormatterProvider), row);
    final day = dayWords(strings, side);
    final way = strings.t(direction == DueDirection.receivable ? 'balance.receivable' : 'balance.payable');
    return RecordRow(
      leading: InitialsAvatar(name: person.name),
      title: person.name,
      onTap: ref.watch(canProvider('contacts.view')) ? () => openContact(context, person.id) : null,
      lines: [
        Text(signed ? '$way · $story' : story, style: AppText.caption),
        if (day != null)
          Text(day, style: side.isOverdue ? AppText.status.copyWith(color: AppColors.attention) : AppText.caption),
      ],
      amount: Column(
        crossAxisAlignment: CrossAxisAlignment.end,
        mainAxisSize: MainAxisSize.min,
        children: [
          for (final (amount: _, settled: _, :remaining) in side.amounts) MoneyText(remaining, sign: MoneySign.none),
        ],
      ),
    );
  }
}
