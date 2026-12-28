import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:lucide_icons_flutter/lucide_icons.dart';
import 'package:material_ui/material_ui.dart';

import '../../../app/app_strings.dart';
import '../../../core/privacy/balance_visibility.dart';
import '../../../core/widgets/widgets.dart';
import '../../categories/categories_feature.dart' show CategoryIcon;
import '../../transactions/transactions_feature.dart' show TransactionType;
import '../domain/report.dart';
import '../domain/report_query.dart';
import 'columns.dart';
import 'parts.dart';

/// A category with its bar, its share and its amount. The amount stands at the end where there is room, and under the
/// bar on a small phone or with large text. While amounts are hidden there is no bar and no share.
class ShareRow extends ConsumerWidget {
  const ShareRow({
    super.key,
    required this.title,
    required this.amount,
    this.share,
    this.leading,
    this.note,
    this.isInside = false,
    this.onTap,
  });

  final String title;
  final Money amount;

  /// Hundredths of a percent. Null draws no bar.
  final int? share;
  final Widget? leading;
  final String? note;

  /// One of the children of the row above it.
  final bool isInside;
  final VoidCallback? onTap;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    // The bars and shares beside each other tell which amount is the bigger one, and by how much.
    final share = ref.watch(balanceHiddenProvider) ? null : this.share;
    final row = LayoutBuilder(
      builder: (context, constraints) {
        final beside = isWide(context, constraints.maxWidth - 60);
        final figure = MoneyText(
          amount,
          sign: MoneySign.none,
          style: isInside ? AppText.rowAmount.copyWith(fontSize: 16, fontWeight: FontWeight.w600) : AppText.rowAmount,
        );
        return ConstrainedBox(
          constraints: BoxConstraints(minHeight: isInside ? 56 : AppSpacing.rowMinHeight),
          child: Padding(
            padding: EdgeInsetsDirectional.fromSTEB(
              isInside ? AppSpacing.xl + AppSpacing.sm : AppSpacing.cardPadding,
              AppSpacing.md,
              AppSpacing.cardPadding,
              AppSpacing.md,
            ),
            child: Row(
              children: [
                if (leading != null)
                  Padding(
                    padding: const EdgeInsetsDirectional.only(end: AppSpacing.md),
                    child: leading,
                  ),
                Expanded(
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    mainAxisSize: MainAxisSize.min,
                    children: [
                      Text(
                        title,
                        style: isInside ? AppText.body : AppText.rowTitle,
                        maxLines: 3,
                        overflow: TextOverflow.ellipsis,
                      ),
                      if (share != null) ...[
                        Padding(
                          padding: const EdgeInsetsDirectional.symmetric(vertical: AppSpacing.xs),
                          child: ShareBar(share: share),
                        ),
                        Text(
                          [shareText(context.strings, share, isZero: amount.amount == 0), ?note].join(' · '),
                          style: AppText.caption,
                        ),
                      ] else if (note != null)
                        Text(note!, style: AppText.caption),
                      if (!beside) figure,
                    ],
                  ),
                ),
                if (beside)
                  ConstrainedBox(
                    constraints: BoxConstraints(maxWidth: constraints.maxWidth * 0.4),
                    child: Padding(
                      padding: const EdgeInsetsDirectional.only(start: AppSpacing.md),
                      child: figure,
                    ),
                  ),
                if (onTap != null)
                  const Padding(
                    padding: EdgeInsetsDirectional.only(start: AppSpacing.sm),
                    child: Icon(LucideIcons.chevronRightDir, size: 18, color: AppColors.muted),
                  ),
              ],
            ),
          ),
        );
      },
    );
    // Read as one thing.
    return MergeSemantics(
      child: onTap == null ? row : InkWell(onTap: onTap, child: row),
    );
  }
}

/// One category of a report. What was recorded inside it opens under it on demand, and each number leads to its
/// transactions. The entry without a category leads to those that have none.
class CategoryRow extends ConsumerStatefulWidget {
  const CategoryRow({super.key, required this.entry, required this.query, required this.type, required this.days});

  final CategoryEntry entry;

  /// The question the report answers: its filters go along.
  final ReportQuery query;
  final TransactionType type;
  final Days days;

  @override
  ConsumerState<CategoryRow> createState() => _CategoryRowState();
}

class _CategoryRowState extends ConsumerState<CategoryRow> {
  bool _isOpen = false;

  VoidCallback? _action(CategoryEntry entry, {bool isInside = false}) {
    final category = switch (entry.category) {
      null => null,
      final category => (id: category.id, name: category.name),
    };
    return entriesAction(
      context,
      ref,
      entry.amount,
      widget.query.entries(
        widget.type,
        widget.days,
        row: isInside ? null : category,
        inside: isInside ? category : null,
        withoutCategory: category == null,
      ),
    );
  }

  String? _note(ReportCategory? category) => category?.isArchived ?? false ? context.t('categories.in_archive') : null;

  @override
  Widget build(BuildContext context) {
    final entry = widget.entry;
    final category = entry.category;
    final id = category?.id ?? 'none';
    final own = entry.own;
    return Column(
      crossAxisAlignment: CrossAxisAlignment.start,
      children: [
        ShareRow(
          key: ValueKey('report-category-$id'),
          leading: CategoryIcon(icon: category?.icon, color: category?.color),
          title: category?.name ?? context.t('categories.pick_none'),
          note: _note(category),
          share: entry.share,
          amount: entry.amount,
          onTap: _action(entry),
        ),
        if (entry.children.isNotEmpty) ...[
          Padding(
            padding: const EdgeInsetsDirectional.only(start: AppSpacing.md, bottom: AppSpacing.xs),
            child: Semantics(
              expanded: _isOpen,
              child: TextButton.icon(
                key: ValueKey('report-open-$id'),
                onPressed: () => setState(() => _isOpen = !_isOpen),
                icon: Icon(_isOpen ? LucideIcons.chevronUp : LucideIcons.chevronDown, size: 18),
                label: Text(
                  context.t(_isOpen ? 'reports.inside_hide' : 'reports.inside_show', {'name': category?.name ?? ''}),
                  style: AppText.status.copyWith(color: AppColors.primary),
                ),
              ),
            ),
          ),
          if (_isOpen) ...[
            for (final child in entry.children)
              ShareRow(
                key: ValueKey('report-category-${child.category?.id}'),
                isInside: true,
                leading: CategoryIcon(icon: child.category?.icon, color: child.category?.color, size: 32),
                title: child.category?.name ?? '',
                note: _note(child.category),
                share: child.share,
                amount: child.amount,
                onTap: _action(child, isInside: true),
              ),
            // The list of transactions cannot leave the children out: this number leads nowhere.
            if (own != null && own.amount != 0)
              ShareRow(
                key: ValueKey('report-own-$id'),
                isInside: true,
                title: context.t('reports.inside_own', {'name': category?.name ?? ''}),
                amount: own,
              ),
          ],
        ],
      ],
    );
  }
}
