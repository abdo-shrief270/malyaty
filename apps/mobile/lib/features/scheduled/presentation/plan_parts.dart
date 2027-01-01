import 'package:flutter/services.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:lucide_icons_flutter/lucide_icons.dart';
import 'package:material_ui/material_ui.dart';

import '../../../app/app_strings.dart';
import '../../../core/money/money_formatter.dart';
import '../../../core/text/digits.dart';
import '../../../core/widgets/widgets.dart';
import '../../projects/projects_feature.dart' show WorkProgress, percentOf;
import '../../transactions/transactions_feature.dart' show RecordRow;
import '../domain/scheduled_item.dart';
import 'parts.dart';

// The words of something paid in parts, the same in the list, on its page and in the form that changes it.

/// Which words fit: `loan_out` was borrowed, `loan_in` was lent.
String planSort(ScheduledItem item) => switch (item.kind) {
  ScheduledKind.loan => item.direction.isIncoming ? 'loan_in' : 'loan_out',
  ScheduledKind.gameya => 'gameya',
  _ => 'parts',
};

/// "3 of 12 paid".
String progressWords(AppStrings strings, ScheduledItem item) =>
    strings.t('scheduled.plan.progress.${item.direction.name}', {'paid': item.plan!.paid, 'count': item.plan!.count});

/// "EGP 18,000 left".
String leftWords(AppStrings strings, MoneyFormatter formatter, ItemPlan plan) =>
    strings.t('scheduled.plan.left', {'amount': formatter.format(plan.left)});

/// "your turn on 1 March 2027", or null when it is no gam'eya or the turn is long past.
String? turnWords(AppStrings strings, ItemPlan plan) => switch (plan.gameya?.turnOn) {
  final day? => strings.t('scheduled.plan.turn_on', {'date': formatIsoDay(strings, day)}),
  null => null,
};

/// How far something paid in parts is: what is left over a bar, and how many payments are done.
class PlanStanding extends ConsumerWidget {
  const PlanStanding(this.item, {super.key});

  final ScheduledItem item;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final strings = context.strings;
    final plan = item.plan!;
    return Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        Text(strings.t('scheduled.plan.still.${planSort(item)}'), style: AppText.heroLabel),
        MoneyText(plan.left, style: AppText.heroFigure),
        Text(item.title, style: AppText.rowTitle),
        const SizedBox(height: AppSpacing.sm),
        WorkProgress(percentOf(plan.paid, plan.count), color: AppColors.primary),
        const SizedBox(height: 6),
        Wrap(
          alignment: WrapAlignment.spaceBetween,
          spacing: AppSpacing.md,
          children: [
            Text(progressWords(strings, item), key: const Key('item-progress'), style: AppText.caption),
            if (turnWords(strings, plan) case final turn?) Text(turn, style: AppText.caption),
          ],
        ),
      ],
    );
  }
}

/// The terms something paid in parts has, as facts with their labels.
List<Widget> planTerms(BuildContext context, WidgetRef ref, ScheduledItem item) {
  final strings = context.strings;
  final format = ref.watch(moneyFormatterProvider).format;
  final plan = item.plan!;
  Widget fact(String key, String value) =>
      Fact(strings.t('scheduled.plan.facts.$key'), value, key: ValueKey('term-$key'));
  return [
    fact('each', format(item.amount)),
    fact(
      'count',
      strings.t('scheduled.plan.counted', {'count': plan.count, 'rhythm': rhythmWords(strings, item.schedule.rhythm)}),
    ),
    fact('total_${planSort(item)}', format(plan.total)),
    if (plan.loan case final loan?)
      fact(
        'rate',
        strings.t('scheduled.plan.rate_of', {
          'rate': loan.annualRate,
          'method': strings.t('scheduled.plan.methods.${loan.method.name}.title'),
        }),
      ),
    if (plan.fee case final fee?) fact('fee', format(fee)),
    if (plan.gameya case final gameya?) ...[
      fact(
        'turn',
        [
          strings.t('scheduled.plan.turn_of', {'turn': gameya.turn, 'count': plan.count}),
          if (gameya.turnOn case final day?) formatIsoDay(strings, day),
        ].join(' · '),
      ),
      fact('payout', format(gameya.payout)),
    ],
  ];
}

/// Facts under each other on one card, closer together than rows that open something.
class FactsCard extends StatelessWidget {
  const FactsCard({super.key, required this.children});

  final List<Widget> children;

  @override
  Widget build(BuildContext context) => AppListCard(
    children: [
      Padding(
        padding: const EdgeInsetsDirectional.symmetric(vertical: AppSpacing.sm),
        child: Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: children),
      ),
    ],
  );
}

/// What it is, in a line: the name of it at the start, and the answer at the end or under it.
class Fact extends StatelessWidget {
  const Fact(this.label, this.value, {super.key, this.onTap});

  final String label;
  final String value;
  final VoidCallback? onTap;

  @override
  Widget build(BuildContext context) {
    final row = ConstrainedBox(
      constraints: BoxConstraints(minHeight: onTap == null ? 0 : AppSpacing.touch),
      child: Padding(
        padding: const EdgeInsetsDirectional.symmetric(horizontal: AppSpacing.cardPadding, vertical: AppSpacing.sm),
        child: Row(
          children: [
            Expanded(
              child: Wrap(
                alignment: WrapAlignment.spaceBetween,
                spacing: AppSpacing.md,
                children: [
                  Text(label, style: AppText.body.copyWith(color: AppColors.muted)),
                  Text(value, style: AppText.body),
                ],
              ),
            ),
            if (onTap != null)
              const Padding(
                padding: EdgeInsetsDirectional.only(start: AppSpacing.sm),
                child: Icon(LucideIcons.chevronRightDir, size: 20, color: AppColors.muted),
              ),
          ],
        ),
      ),
    );
    return MergeSemantics(
      child: onTap == null ? row : InkWell(onTap: onTap, child: row),
    );
  }
}

/// A field for a whole number of up to so many [digits].
class NumberField extends StatelessWidget {
  const NumberField({
    super.key,
    required this.controller,
    required this.label,
    required this.digits,
    required this.onChanged,
    this.hint,
    this.help,
    this.error,
  });

  final TextEditingController controller;
  final String label;
  final int digits;

  /// Null while nothing is typed.
  final ValueChanged<int?> onChanged;
  final String? hint;
  final String? help;
  final String? error;

  @override
  Widget build(BuildContext context) => AppTextField(
    controller: controller,
    label: label,
    hint: hint,
    help: help,
    error: error,
    keyboardType: TextInputType.number,
    inputFormatters: [const CodeDigitsFormatter(), LengthLimitingTextInputFormatter(digits)],
    onChanged: (text) => onChanged(int.tryParse(text)),
  );
}

/// An amount of a form that stays hidden with all the others, until the person wants to change it.
class HiddenAmount extends StatelessWidget {
  const HiddenAmount({super.key, required this.title, required this.amount, required this.onShow});

  final String title;
  final Money? amount;
  final VoidCallback onShow;

  @override
  Widget build(BuildContext context) => AppListCard(
    children: [
      RecordRow(
        title: title,
        lines: [Text(context.t('transactions.amount_show'), style: AppText.caption)],
        amount: amount == null ? null : MoneyText(amount!, sign: MoneySign.none),
        onTap: onShow,
      ),
    ],
  );
}
