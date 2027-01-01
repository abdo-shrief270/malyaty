import 'dart:async';

import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';

import '../../../app/app_strings.dart';
import '../../../core/api/api_failure.dart';
import '../../../core/money/money_formatter.dart';
import '../../../core/session/session_providers.dart';
import '../../../core/widgets/widgets.dart';
import '../../categories/categories_feature.dart' show CategoryIcon;
import '../../projects/projects_feature.dart' show WorkProgress;
import '../../transactions/transactions_feature.dart'
    show Named, TransactionQuery, TransactionStatus, TransactionType, isLost, maxEntryAmount, openTransactions;
import '../domain/budget.dart';

// The words and the looks of a plan, the same on its page and on the home page.

/// The refusals of budgets.yaml in the words of the app.
const budgetCodes = {
  'budget_mode': 'budgets.error.mode',
  'budget_exists': 'budgets.error.exists',
  'budget_limit_reached': 'budgets.error.limit_reached',
};

/// Whether what the screen knows may be old after [failure]: nobody knows what became of the write, or it was refused for
/// how things are now.
bool isBehind(ApiFailure failure) => isLost(failure) || failure is ConflictFailure || failure is NotFoundFailure;

/// `January 2027`
String planMonth(AppStrings strings, String month) =>
    '${strings.t('month.${int.parse(month.substring(5, 7))}')} ${month.substring(0, 4)}';

Money positive(Money money) => Money(money.amount.abs(), money.currency);

/// What is left, or that it is used up, or how much too much was spent.
String leftText(BuildContext context, WidgetRef ref, Usage usage) {
  final amount = ref.watch(moneyFormatterProvider).format(positive(usage.left));
  return switch (usage.standing) {
    Standing.over => context.t('budgets.over', {'amount': amount}),
    Standing.used => context.t('budgets.all_used'),
    _ => context.t('budgets.left', {'amount': amount}),
  };
}

/// What is wrong with an amount that has to be above zero, or null.
String? amountProblem(AppStrings strings, Money? amount) => switch (amount?.amount) {
  null => strings.t('validation.required'),
  <= 0 => strings.t('transactions.error.amount'),
  > maxEntryAmount => strings.t('amount.too_large'),
  _ => null,
};

/// To what is wrong, or to what is said at the top of a form.
void toTheTop(BuildContext context) {
  final scroll = PrimaryScrollController.maybeOf(context);
  if (scroll?.hasClients ?? false) {
    unawaited(scroll!.animateTo(0, duration: const Duration(milliseconds: 200), curve: Curves.easeOut));
  }
}

/// The way to what was spent between two days: in a category, without one, on a project or on a
/// car or another thing. Null when the member may not
/// see transactions.
VoidCallback? spentLink(
  BuildContext context,
  WidgetRef ref,
  ({String from, String to}) days, {
  PlanCategory? category,
  Named? project,
  Named? costCenter,
}) => !ref.watch(canProvider('transactions.view'))
    ? null
    : () => unawaited(
        openTransactions(
          context,
          TransactionQuery(
            type: TransactionType.expense,
            status: TransactionStatus.recorded,
            category: category == null ? null : (id: category.id, name: category.name),
            withoutCategory: category == null && project == null && costCenter == null,
            project: project,
            costCenter: costCenter,
            from: days.from,
            to: days.to,
          ),
        ),
      );

/// The number a month is about, with the words above and below it.
class PlanFigure extends StatelessWidget {
  const PlanFigure({super.key, required this.label, required this.money, this.about = ''});

  final String label;
  final Money money;
  final String about;

  @override
  Widget build(BuildContext context) => MergeSemantics(
    child: Column(
      crossAxisAlignment: CrossAxisAlignment.start,
      children: [
        Text(label, style: AppText.heroLabel),
        MoneyText(money, style: AppText.heroFigure),
        if (about.isNotEmpty) Text(about, style: AppText.body.copyWith(color: AppColors.muted)),
      ],
    ),
  );
}

/// A card on `surface` with a title.
class PlanCard extends StatelessWidget {
  const PlanCard({super.key, this.title, this.note, required this.children});

  final String? title;

  /// Beside the title, or under it where there is no room.
  final String? note;
  final List<Widget> children;

  @override
  Widget build(BuildContext context) => Material(
    color: AppColors.surface,
    borderRadius: BorderRadius.circular(AppRadius.card),
    clipBehavior: Clip.antiAlias,
    child: OnSurface(
      child: Padding(
        padding: const EdgeInsetsDirectional.symmetric(vertical: AppSpacing.md),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.stretch,
          children: [
            if (title case final title?)
              PlanInset(
                child: Wrap(
                  alignment: WrapAlignment.spaceBetween,
                  crossAxisAlignment: WrapCrossAlignment.center,
                  spacing: AppSpacing.md,
                  children: [
                    Padding(
                      padding: const EdgeInsetsDirectional.symmetric(vertical: AppSpacing.sm),
                      child: Semantics(header: true, child: Text(title, style: AppText.sectionTitle)),
                    ),
                    if (note != null) Text(note!, style: AppText.caption),
                  ],
                ),
              ),
            ...children,
          ],
        ),
      ),
    ),
  );
}

/// The space at both sides of what stands in a [PlanCard]. Rows reach its edges.
class PlanInset extends StatelessWidget {
  const PlanInset({super.key, required this.child});

  final Widget child;

  @override
  Widget build(BuildContext context) => Padding(
    padding: const EdgeInsetsDirectional.symmetric(horizontal: AppSpacing.cardPadding),
    child: child,
  );
}

/// A way to somewhere else, as the last line of a [PlanCard]. Its words start where the others do.
class PlanLink extends StatelessWidget {
  const PlanLink({super.key, required this.label, required this.onPressed});

  final String label;
  final VoidCallback onPressed;

  @override
  Widget build(BuildContext context) => Align(
    alignment: AlignmentDirectional.centerStart,
    child: TextButton(
      style: TextButton.styleFrom(
        padding: const EdgeInsetsDirectional.symmetric(horizontal: AppSpacing.cardPadding),
        minimumSize: const Size(0, AppSpacing.touch),
      ),
      onPressed: onPressed,
      child: Text(label, style: AppText.button.copyWith(color: AppColors.primary)),
    ),
  );
}

/// How far one part of a plan is, with what is left said in words.
class UsageRow extends ConsumerWidget {
  const UsageRow({
    super.key,
    required this.icon,
    required this.name,
    required this.usage,
    this.note,
    this.onTap,
    this.trailing,
  });

  final Widget icon;
  final String name;
  final Usage usage;
  final String? note;
  final VoidCallback? onTap;
  final Widget? trailing;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final format = ref.watch(moneyFormatterProvider).format;
    final carried = usage.carried;
    final marked = usage.standing.isMarked;
    final notes = [
      ?note,
      if (carried.amount != 0)
        context.t(carried.isNegative ? 'budgets.carried_less' : 'budgets.carried', {
          'amount': format(positive(carried)),
        }),
    ];
    final content = Padding(
      padding: const EdgeInsetsDirectional.symmetric(horizontal: AppSpacing.cardPadding, vertical: AppSpacing.md),
      child: Row(
        spacing: AppSpacing.md,
        children: [
          icon,
          Expanded(
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.stretch,
              spacing: 6,
              children: [
                _Ends(
                  Text(name, style: AppText.rowTitle),
                  StatusText(leftText(context, ref, usage), color: marked ? AppColors.attention : AppColors.muted),
                ),
                WorkProgress(usage.usedPart, color: marked ? AppColors.attention : AppColors.primary),
                _Ends(
                  Text(context.t('budgets.spent', {'amount': format(usage.spent)}), style: AppText.caption),
                  Text(context.t('budgets.of', {'amount': format(usage.toSpend)}), style: AppText.caption),
                ),
                for (final note in notes) Text(note, style: AppText.caption),
              ],
            ),
          ),
        ],
      ),
    );
    final row = MergeSemantics(
      child: onTap == null ? content : InkWell(onTap: onTap, child: content),
    );
    return trailing == null
        ? row
        : Row(
            children: [
              Expanded(child: row),
              Padding(
                padding: const EdgeInsetsDirectional.only(end: AppSpacing.md),
                child: trailing,
              ),
            ],
          );
  }
}

/// Two short texts at both ends of a line, or under each other where there is no room.
class _Ends extends StatelessWidget {
  const _Ends(this.start, this.end);

  final Widget start;
  final Widget end;

  @override
  Widget build(BuildContext context) =>
      Wrap(alignment: WrapAlignment.spaceBetween, spacing: AppSpacing.md, children: [start, end]);
}

/// What categories cost, each leading to its transactions.
class SpentRows extends ConsumerWidget {
  const SpentRows(this.spent, {super.key, required this.days});

  final List<Spent> spent;

  /// Null for a month that has not begun.
  final ({String from, String to})? days;

  @override
  Widget build(BuildContext context, WidgetRef ref) => Column(
    crossAxisAlignment: CrossAxisAlignment.stretch,
    children: [
      for (final (:category, :amount) in spent)
        MergeSemantics(
          child: InkWell(
            key: ValueKey('spent-${category?.id ?? 'none'}'),
            onTap: days == null ? null : spentLink(context, ref, days!, category: category),
            child: ConstrainedBox(
              constraints: const BoxConstraints(minHeight: AppSpacing.touch),
              child: Padding(
                padding: const EdgeInsetsDirectional.symmetric(
                  horizontal: AppSpacing.cardPadding,
                  vertical: AppSpacing.sm,
                ),
                child: Row(
                  spacing: AppSpacing.md,
                  children: [
                    CategoryIcon(icon: category?.icon, color: category?.color, size: 32),
                    Expanded(
                      child: _Ends(
                        Text(category?.name ?? context.t('budgets.no_category'), style: AppText.body),
                        MoneyText(amount),
                      ),
                    ),
                  ],
                ),
              ),
            ),
          ),
        ),
    ],
  );
}

/// Above a button that is safe to press again: nobody knows whether the first try was saved.
class UnsureLine extends StatelessWidget {
  const UnsureLine(this.message, {super.key});

  final String message;

  @override
  Widget build(BuildContext context) => Padding(
    padding: const EdgeInsetsDirectional.only(bottom: AppSpacing.md),
    child: Semantics(
      liveRegion: true,
      child: Text(
        message,
        key: const Key('unsure'),
        style: AppText.body.copyWith(color: AppColors.attention),
      ),
    ),
  );
}

/// Why a form was not sent, where that is no answer of the API.
class FormProblem extends StatelessWidget {
  const FormProblem(this.message, {super.key});

  final String message;

  @override
  Widget build(BuildContext context) => Padding(
    padding: const EdgeInsetsDirectional.only(bottom: AppSpacing.md),
    child: Semantics(
      liveRegion: true,
      child: Text(
        message,
        key: const Key('form-error'),
        style: AppText.body.copyWith(color: AppColors.danger),
      ),
    ),
  );
}
