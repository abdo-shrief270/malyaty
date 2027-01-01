import 'dart:async';

import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:lucide_icons_flutter/lucide_icons.dart';
import 'package:material_ui/material_ui.dart';

import '../../../app/app_strings.dart';
import '../../../core/session/session_providers.dart';
import '../../../core/widgets/widgets.dart';
import '../domain/category.dart';
import 'categories_providers.dart';
import 'category_form_screen.dart';
import 'category_looks.dart';
import 'parts.dart';

/// What was picked. [category] is null for "no category", which is offered only when asked for.
typedef CategoryPick = ({Category? category});

/// Picks one category of [kind] in a sheet: a search, the children under their parents, and a new one for whoever may
/// add categories. [currentId] is marked, and stays in the list when it is archived; other archived ones, and the ones
/// for money that only changes hands, are not offered. Returns null when the sheet was closed without a choice.
Future<CategoryPick?> pickCategory(
  BuildContext context, {
  required CategoryKind kind,
  String? currentId,
  bool allowNone = false,
}) => PickerSheet.show(context, (_) => _CategoryPicker(kind: kind, currentId: currentId, allowNone: allowNone));

class _CategoryPicker extends ConsumerStatefulWidget {
  const _CategoryPicker({required this.kind, required this.currentId, required this.allowNone});

  final CategoryKind kind;
  final String? currentId;
  final bool allowNone;

  @override
  ConsumerState<_CategoryPicker> createState() => _CategoryPickerState();
}

class _CategoryPickerState extends ConsumerState<_CategoryPicker> {
  final _search = TextEditingController();

  @override
  void initState() {
    super.initState();
    final loader = ref.read(categoriesLoaderProvider.notifier);
    scheduleMicrotask(loader.refresh);
  }

  @override
  void dispose() {
    _search.dispose();
    super.dispose();
  }

  Future<void> _add() async {
    final added = await addCategory(context, kind: widget.kind, kindIsFixed: true, name: _search.text.trim());
    if (added != null && mounted) Navigator.of(context).pop((category: added));
  }

  @override
  Widget build(BuildContext context) {
    final categories = ref.watch(categoriesProvider);
    final canAdd = categories.hasValue && ref.watch(canProvider('categories.create'));
    return PickerSheet(
      title: context.t('categories.pick'),
      search: _search,
      onSearch: (_) => setState(() {}),
      action: canAdd
          ? AppButton(
              key: const Key('category-picker-add'),
              label: context.t('categories.add'),
              kind: AppButtonKind.secondary,
              icon: LucideIcons.plus,
              onPressed: _add,
            )
          : null,
      body: switch (categories) {
        AsyncValue(:final value?) => _list(context, value),
        _ => SingleChildScrollView(
          padding: const EdgeInsetsDirectional.symmetric(horizontal: AppSpacing.gutter),
          child: categories.hasError
              ? LoadError(categories.error!, onRetry: () => ref.invalidate(categoriesLoaderProvider))
              : const LoadingBlocks(rows: 5),
        ),
      },
    );
  }

  Widget _list(BuildContext context, CategoryList list) {
    final query = _search.text.trim();
    final rows = <Widget>[
      if (list.fromCache)
        const Padding(
          padding: EdgeInsetsDirectional.symmetric(horizontal: AppSpacing.gutter),
          child: OfflineNotice(),
        ),
      if (widget.allowNone && query.isEmpty)
        AppListRow(
          key: const Key('pick-none'),
          leading: const CategoryIcon(icon: null, color: null),
          title: context.t('categories.pick_none'),
          trailing: widget.currentId == null ? const ChosenMark() : null,
          onTap: () => Navigator.of(context).pop((category: null)),
        ),
      for (final node in list.tree(
        widget.kind,
        where: (category) => (!category.isArchived && category.isCounted) || category.id == widget.currentId,
        query: query,
      )) ...[
        _row(context, list, node.category, standsAlone: true),
        for (final child in node.children)
          Padding(
            padding: const EdgeInsetsDirectional.only(start: AppSpacing.xl),
            child: _row(context, list, child),
          ),
      ],
    ];
    if (rows.isEmpty) {
      return SingleChildScrollView(
        padding: const EdgeInsetsDirectional.symmetric(horizontal: AppSpacing.gutter),
        child: EmptyState(message: context.t(query.isEmpty ? 'categories.empty' : 'common.no_match')),
      );
    }
    return ListView.builder(
      padding: const EdgeInsetsDirectional.only(bottom: AppSpacing.lg),
      itemCount: rows.length,
      itemBuilder: (context, index) => rows[index],
    );
  }

  Widget _row(BuildContext context, CategoryList list, Category category, {bool standsAlone = false}) {
    // Only an archived one stands without its parent, which is archived with it.
    final parent = standsAlone ? list.find(category.parentId) : null;
    return AppListRow(
      key: ValueKey('pick-${category.id}'),
      leading: DecoratedBox(
        decoration: const BoxDecoration(color: AppColors.surface, shape: BoxShape.circle),
        child: CategoryIcon.of(category),
      ),
      title: category.name,
      caption: parent == null ? null : context.t('categories.inside_of', {'name': parent.name}),
      status: category.isArchived ? context.t('categories.in_archive') : null,
      statusColor: AppColors.muted,
      trailing: category.id == widget.currentId ? const ChosenMark() : null,
      onTap: () => Navigator.of(context).pop((category: category)),
    );
  }
}
