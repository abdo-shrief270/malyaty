import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:lucide_icons_flutter/lucide_icons.dart';
import 'package:material_ui/material_ui.dart';

import '../../../app/app_strings.dart';
import '../../../core/api/api_failure.dart';
import '../../../core/widgets/widgets.dart';
import '../domain/category.dart';
import 'categories_providers.dart';
import 'category_looks.dart';
import 'parts.dart';

/// Puts one group in another order: the main categories of [kind], or what is inside [parent]. Rows move by their
/// handle; a screen reader moves them with the actions of the row ("move up", "move to the end"). A main category
/// opens the order of what is inside it.
class CategoryOrderScreen extends ConsumerStatefulWidget {
  const CategoryOrderScreen({super.key, required this.kind, this.parent});

  final CategoryKind kind;
  final Category? parent;

  @override
  ConsumerState<CategoryOrderScreen> createState() => _CategoryOrderScreenState();
}

class _CategoryOrderScreenState extends ConsumerState<CategoryOrderScreen> {
  /// The order on the screen once something moved, or null.
  List<String>? _order;
  bool _busy = false;
  Object? _error;

  /// The group as the user left it. What somebody added in the meantime stands at the end.
  List<Category> _sorted(List<Category> group) {
    final order = _order;
    if (order == null) return group;
    final byId = {for (final category in group) category.id: category};
    return [
      for (final id in order) ?byId[id],
      for (final category in group)
        if (!order.contains(category.id)) category,
    ];
  }

  Future<void> _save(List<Category> group) async {
    setState(() {
      _busy = true;
      _error = null;
    });
    try {
      // The API wants every category of the group, so the archived ones follow the ones on the screen.
      await ref.read(categoriesLoaderProvider.notifier).reorder([
        for (final category in group)
          if (!category.isArchived) category.id,
        for (final category in group)
          if (category.isArchived) category.id,
      ]);
      if (!mounted) return;
      showAppMessage(context, context.t('categories.reorder_saved'));
      Navigator.of(context).pop();
    } on ApiFailure catch (failure) {
      if (mounted) setState(() => _error = failure);
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    final parent = widget.parent;
    final categories = ref.watch(categoriesProvider);
    final list = categories.value ?? const CategoryList([]);
    final group = _sorted(list.group(widget.kind, parent?.id));
    final shown = group.where((category) => !category.isArchived).toList();
    final error = _error;
    const gutter = AppSpacing.gutter;

    return Scaffold(
      appBar: AppBar(
        title: Text(
          parent == null
              ? context.t('categories.reorder')
              : context.t('categories.reorder_inside', {'name': parent.name}),
        ),
      ),
      body: SafeArea(
        child: Column(
          children: [
            Expanded(
              child: ReorderableListView.builder(
                padding: const EdgeInsets.symmetric(horizontal: gutter, vertical: AppSpacing.sm),
                buildDefaultDragHandles: false,
                // The row that moves looks like the others: no shadow (design system §1).
                proxyDecorator: (child, _, _) => Material(type: MaterialType.transparency, child: child),
                header: Padding(
                  padding: const EdgeInsetsDirectional.only(bottom: AppSpacing.md),
                  child: Text(
                    context.t(parent == null ? 'categories.reorder_help' : 'categories.reorder_help_inside'),
                    style: AppText.caption,
                  ),
                ),
                itemCount: shown.length,
                onReorderItem: (from, to) => setState(() {
                  final ids = [for (final category in shown) category.id];
                  ids.insert(to, ids.removeAt(from));
                  _order = ids;
                }),
                itemBuilder: (context, index) => _row(context, list, shown[index], index),
              ),
            ),
            Padding(
              padding: const EdgeInsetsDirectional.fromSTEB(gutter, AppSpacing.sm, gutter, AppSpacing.lg),
              child: Column(
                mainAxisSize: MainAxisSize.min,
                crossAxisAlignment: CrossAxisAlignment.stretch,
                children: [
                  if (error is ValidationFailure)
                    CategoryError(
                      // The API names the field; what to do about it is what the user needs.
                      ValidationFailure(message: context.t('categories.reorder_changed')),
                    )
                  else
                    CategoryError(error),
                  AppButton(
                    key: const Key('category-order-save'),
                    label: context.t('categories.reorder_save'),
                    loading: _busy,
                    onPressed: _order == null ? null : () => _save(group),
                  ),
                ],
              ),
            ),
          ],
        ),
      ),
    );
  }

  Widget _row(BuildContext context, CategoryList list, Category category, int index) {
    final inside = category.parentId == null
        ? list.group(category.kind, category.id).where((child) => !child.isArchived).length
        : 0;
    return Padding(
      key: ValueKey('category-order-${category.id}'),
      padding: const EdgeInsetsDirectional.only(bottom: AppSpacing.sm),
      child: Material(
        color: AppColors.surface,
        borderRadius: BorderRadius.circular(AppRadius.tile),
        clipBehavior: Clip.antiAlias,
        child: AppListRow(
          leading: CategoryIcon.of(category),
          title: category.name,
          caption: inside > 1 ? context.t('categories.reorder_count', {'count': inside}) : null,
          trailing: ExcludeSemantics(
            child: ReorderableDragStartListener(
              key: ValueKey('category-handle-${category.id}'),
              index: index,
              child: const SizedBox.square(
                dimension: AppSpacing.touchPrimary,
                child: Icon(LucideIcons.gripVertical, color: AppColors.muted),
              ),
            ),
          ),
          onTap: inside > 1
              ? () => Navigator.of(context).push(
                  MaterialPageRoute<void>(
                    builder: (_) => CategoryOrderScreen(kind: category.kind, parent: category),
                  ),
                )
              : null,
        ),
      ),
    );
  }
}
