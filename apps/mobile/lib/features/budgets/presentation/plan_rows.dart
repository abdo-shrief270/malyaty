import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:lucide_icons_flutter/lucide_icons.dart';
import 'package:material_ui/material_ui.dart';

import '../../../app/app_strings.dart';
import '../../../core/money/money_formatter.dart';
import '../../../core/widgets/widgets.dart';
import '../../categories/categories_feature.dart' show CategoryIcon, CategoryKind, pickCategory;
import '../../currency/currency_feature.dart' show AmountField;
import '../../projects/projects_feature.dart' show isolate;
import '../domain/budget.dart';
import '../domain/plan_draft.dart';

/// An amount for each category of the way that is chosen, with what was spent there last month. A row that was saved
/// before and is taken out stays below the others until the plan is saved, so that it can be brought back.
class PlanRows extends ConsumerWidget {
  const PlanRows({
    super.key,
    required this.draft,
    required this.errors,
    required this.isHidden,
    required this.onShow,
    required this.placeOf,
    required this.onChanged,
  });

  final PlanDraft draft;

  /// Why an amount was refused, by the id of its category.
  final Map<String, String> errors;

  /// The saved amounts stay hidden while amounts are.
  final bool isHidden;
  final VoidCallback onShow;

  /// The key of the place of a category, to scroll there.
  final Key Function(String category) placeOf;
  final ValueChanged<PlanRow> onChanged;

  Future<void> _add(BuildContext context) async {
    final picked = (await pickCategory(context, kind: CategoryKind.expense))?.category;
    if (picked == null || !context.mounted) return;
    onChanged(draft.add(PlanCategory.of(picked)));
  }

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final rows = draft.rows;
    final out = draft.out;
    final way = draft.way.name;
    return Column(
      key: ValueKey('plan-$way'),
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        SectionTitle(title: context.t(draft.isLimits ? 'budgets.setup.limits' : 'budgets.setup.envelopes')),
        if (!draft.isLimits) Text(context.t('budgets.setup.envelopes_text'), style: AppText.caption),
        const SizedBox(height: AppSpacing.md),
        for (final row in rows)
          // What is typed in one row stays there when another one is taken out.
          KeyedSubtree(key: ValueKey('$way-${row.category.id}'), child: _row(context, ref, row)),
        AppButton(
          key: const Key('add-category'),
          label: context.t('budgets.setup.add'),
          kind: AppButtonKind.secondary,
          icon: LucideIcons.plus,
          onPressed: () => _add(context),
        ),
        if (out.isNotEmpty) ...[
          const SizedBox(height: AppSpacing.lg),
          Text(
            context.t(draft.isLimits ? 'budgets.setup.limits_out' : 'budgets.setup.envelopes_out'),
            key: const Key('plan-out'),
            style: AppText.caption,
          ),
          for (final row in out)
            Row(
              spacing: AppSpacing.md,
              children: [
                Expanded(child: Text(row.category.name, style: AppText.body)),
                AppButton(
                  key: ValueKey('bring-back-${row.category.id}'),
                  label: context.t('budgets.setup.bring_back'),
                  kind: AppButtonKind.text,
                  expand: false,
                  onPressed: () {
                    draft.bringBack(row);
                    onChanged(row);
                  },
                ),
              ],
            ),
        ],
      ],
    );
  }

  Widget _row(BuildContext context, WidgetRef ref, PlanRow row) {
    final category = row.category;
    final id = category.id;
    final spent = draft.lastMonth?[id];
    final amount = row.amount;
    final about = draft.lastMonth == null
        ? null
        : spent == null
        ? context.t('budgets.setup.last_month_none')
        : context.t('budgets.setup.last_month', {'amount': ref.watch(moneyFormatterProvider).format(spent)});
    // Beside the field, which has the name above it.
    Widget beside(Widget child) => Padding(padding: const EdgeInsetsDirectional.only(top: 30), child: child);
    return Padding(
      key: placeOf(id),
      padding: const EdgeInsetsDirectional.only(bottom: AppSpacing.lg),
      child: Row(
        crossAxisAlignment: CrossAxisAlignment.start,
        spacing: AppSpacing.md,
        children: [
          beside(CategoryIcon(icon: category.icon, color: category.color, size: 32)),
          Expanded(
            child: isHidden && !row.isChanged && amount != null
                ? _hidden(context, row, amount, about)
                : AmountField(
                    key: ValueKey('amount-${draft.way.name}-$id-${row.round}'),
                    label: category.name,
                    currency: draft.currency,
                    initialAmount: amount,
                    help: about,
                    error: errors[id],
                    onUnreadable: (unreadable) => row.isUnreadable = unreadable,
                    onChanged: (money) {
                      row.amount = money?.amount;
                      onChanged(row);
                    },
                  ),
          ),
          beside(
            AppIconButton(
              key: ValueKey('take-out-$id'),
              icon: LucideIcons.x,
              label: context.t('budgets.setup.take_out', {'name': isolate(category.name)}),
              onPressed: () {
                draft.takeOut(row);
                onChanged(row);
              },
            ),
          ),
        ],
      ),
    );
  }

  Widget _hidden(BuildContext context, PlanRow row, int amount, String? about) => MergeSemantics(
    child: InkWell(
      key: ValueKey('amount-hidden-${row.category.id}'),
      onTap: onShow,
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        spacing: AppSpacing.xs,
        children: [
          Text(row.category.name, style: AppText.rowTitle),
          MoneyText(Money(amount, draft.currency), sign: MoneySign.none),
          Text(context.t('transactions.amount_show'), style: AppText.caption.copyWith(color: AppColors.primary)),
          if (about != null) Text(about, style: AppText.caption),
        ],
      ),
    ),
  );
}
