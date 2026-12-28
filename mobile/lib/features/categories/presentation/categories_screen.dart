import 'dart:async';

import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:lucide_icons_flutter/lucide_icons.dart';
import 'package:material_ui/material_ui.dart';

import '../../../app/app_strings.dart';
import '../../../core/api/api_failure.dart';
import '../../../core/session/session_providers.dart';
import '../../../core/widgets/widgets.dart';
import '../domain/category.dart';
import '../domain/tag.dart';
import 'categories_providers.dart';
import 'category_form_screen.dart';
import 'category_looks.dart';
import 'category_order_screen.dart';
import 'parts.dart';
import 'tags_view.dart';

enum _Tab { expense, income, tags }

/// "Categories and tags" on "More": the expense categories, the income ones and the tags, one at a time. Main
/// categories are closed at first and name what is inside them, so eighty of them stay easy to scan; the search opens
/// what it finds. A tap on a row opens the category for whoever may change it.
class CategoriesScreen extends ConsumerStatefulWidget {
  const CategoriesScreen({super.key});

  @override
  ConsumerState<CategoriesScreen> createState() => _CategoriesScreenState();
}

class _CategoriesScreenState extends ConsumerState<CategoriesScreen> {
  _Tab _tab = _Tab.expense;
  final _search = TextEditingController();
  Timer? _typing;

  /// What the tags are searched for: the text of the field once the typing pauses.
  String _tagQuery = '';
  final _open = <String>{};
  bool _archiveOpen = false;

  CategoryKind get _kind => _tab == _Tab.income ? CategoryKind.income : CategoryKind.expense;

  @override
  void initState() {
    super.initState();
    final loader = ref.read(categoriesLoaderProvider.notifier);
    scheduleMicrotask(loader.refresh);
  }

  @override
  void dispose() {
    _typing?.cancel();
    _search.dispose();
    super.dispose();
  }

  void _show(_Tab tab) => setState(() {
    if (tab == _tab) return;
    _tab = tab;
    _typing?.cancel();
    _search.clear();
    _tagQuery = '';
    _archiveOpen = false;
  });

  void _searched(String text) {
    _typing?.cancel();
    if (_tab == _Tab.tags) {
      _typing = Timer(searchPause, () => setState(() => _tagQuery = text.trim()));
    } else {
      setState(() {});
    }
  }

  void _openCategory(Category category) =>
      Navigator.of(context).push(MaterialPageRoute<void>(builder: (_) => CategoryFormScreen(category: category)));

  @override
  Widget build(BuildContext context) {
    final categories = ref.watch(categoriesProvider);
    final canCreate = ref.watch(canProvider('categories.create'));
    final canUpdate = ref.watch(canProvider('categories.update'));
    final canManage = ref.watch(canProvider('categories.manage'));
    // The permission can be in the capabilities although the module is off or the role has changed.
    final refused = categories.error is ForbiddenFailure;
    if (refused) {
      return AppPage(
        title: context.t('categories.title'),
        children: [LoadError(categories.error!, onRetry: () {})],
      );
    }

    final onTags = _tab == _Tab.tags;
    final list = categories.value;
    final canReorder =
        !onTags &&
        canUpdate &&
        canManage &&
        list != null &&
        list.group(_kind, null).where((category) => !category.isArchived).length > 1;

    return AppPage(
      title: context.t('categories.title'),
      onRefresh: () async {
        ref.invalidate(onTags ? tagFeedLoaderProvider(_tagQuery) : categoriesLoaderProvider);
      },
      actions: [
        if (canReorder)
          IconButton(
            key: const Key('categories-reorder'),
            tooltip: context.t('categories.reorder'),
            icon: const Icon(LucideIcons.arrowUpDown),
            onPressed: () =>
                Navigator.of(context).push(MaterialPageRoute<void>(builder: (_) => CategoryOrderScreen(kind: _kind))),
          ),
      ],
      bottom: !canCreate
          ? null
          : AppButton(
              key: const Key('categories-add'),
              label: context.t(onTags ? 'tags.add' : 'categories.add'),
              icon: LucideIcons.plus,
              onPressed: () => onTags ? showTagForm(context) : addCategory(context, kind: _kind),
            ),
      children: [
        Segments<_Tab>(
          options: {for (final tab in _Tab.values) tab: context.t('categories.tab.${tab.name}')},
          selected: _tab,
          onChanged: _show,
        ),
        const SizedBox(height: AppSpacing.lg),
        if (!canCreate && !canUpdate) ...[
          Text(context.t('categories.read_only'), style: AppText.caption),
          const SizedBox(height: AppSpacing.md),
        ] else if (!canManage) ...[
          Text(context.t('categories.own_only'), style: AppText.caption),
          const SizedBox(height: AppSpacing.md),
        ],
        AppTextField(
          key: const Key('categories-search'),
          controller: _search,
          label: context.t('common.search'),
          textInputAction: TextInputAction.search,
          maxLength: onTags ? maxTagLength : null,
          onChanged: _searched,
        ),
        const SectionGap(),
        if (onTags)
          TagsView(query: _tagQuery)
        else
          AsyncBody<CategoryList>(
            value: categories,
            onRetry: () => ref.invalidate(categoriesLoaderProvider),
            loading: const LoadingBlocks(rows: 6),
            builder: (context, list) => _categories(context, list, canCreate: canCreate),
          ),
      ],
    );
  }

  Widget _categories(BuildContext context, CategoryList list, {required bool canCreate}) {
    final query = _search.text.trim();
    final active = list.tree(_kind, where: (category) => !category.isArchived, query: query);
    final archived = [
      for (final node in list.tree(_kind, where: (category) => category.isArchived)) ...[
        node.category,
        ...node.children,
      ],
    ].where((category) => searchKey(category.name).contains(searchKey(query))).toList();

    return Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        if (list.fromCache) const OfflineNotice(),
        if (active.isNotEmpty)
          AppListCard(
            children: [
              for (final node in active) ..._rows(context, node, searching: query.isNotEmpty, canCreate: canCreate),
            ],
          )
        else if (query.isEmpty || archived.isEmpty)
          EmptyState(message: context.t(query.isEmpty ? 'categories.empty' : 'common.no_match')),
        if (archived.isNotEmpty) ...[
          const SectionGap(),
          AppListCard(
            children: [
              Semantics(
                expanded: _archiveOpen,
                child: AppListRow(
                  key: const Key('categories-archive'),
                  title: context.t('categories.archived', {'count': archived.length}),
                  caption: context.t('categories.archived_help'),
                  faded: true,
                  trailing: Icon(
                    _archiveOpen ? LucideIcons.chevronUp : LucideIcons.chevronDown,
                    color: AppColors.muted,
                  ),
                  onTap: () => setState(() => _archiveOpen = !_archiveOpen),
                ),
              ),
              if (_archiveOpen)
                for (final category in archived)
                  AppListRow(
                    key: ValueKey('category-${category.id}'),
                    leading: CategoryIcon.of(category),
                    title: category.name,
                    caption: switch (list.find(category.parentId)) {
                      final parent? => context.t('categories.inside_of', {'name': parent.name}),
                      null => null,
                    },
                    faded: true,
                    chevron: category.hasActions,
                    onTap: category.hasActions ? () => _openCategory(category) : null,
                  ),
            ],
          ),
        ],
      ],
    );
  }

  List<Widget> _rows(BuildContext context, CategoryNode node, {required bool searching, required bool canCreate}) {
    final parent = node.category;
    final children = node.children;
    final opens = children.isNotEmpty;
    final open = opens && (searching || _open.contains(parent.id));
    void toggle() => setState(() => _open.remove(parent.id) || _open.add(parent.id));

    /// The first names of what is inside, for scanning the closed list.
    String inside() {
      final separator = context.t('common.list_separator');
      final names = children.take(3).map((child) => child.name).join(separator);
      return children.length > 3 ? '$names…' : names;
    }

    AppListRow row(Category category, {String? caption, Widget? trailing, VoidCallback? otherwise}) => AppListRow(
      key: ValueKey('category-${category.id}'),
      leading: CategoryIcon.of(category),
      title: category.name,
      caption: caption,
      status: category.isSystem ? context.t('categories.used_by_app') : null,
      statusColor: AppColors.muted,
      trailing: trailing,
      onTap: category.hasActions ? () => _openCategory(category) : otherwise,
    );

    return [
      row(
        parent,
        caption: opens && !open ? inside() : null,
        trailing: opens && !searching
            // Merged, so that "open" or "closed" is said of the button and not of the row.
            ? MergeSemantics(
                child: Semantics(
                  expanded: open,
                  child: IconButton(
                    key: ValueKey('category-open-${parent.id}'),
                    tooltip: context.t(open ? 'categories.collapse' : 'categories.expand', {'name': parent.name}),
                    icon: Icon(open ? LucideIcons.chevronUp : LucideIcons.chevronDown, color: AppColors.muted),
                    onPressed: toggle,
                  ),
                ),
              )
            : null,
        otherwise: opens && !searching ? toggle : null,
      ),
      if (open) ...[
        for (final child in children)
          Padding(
            padding: const EdgeInsetsDirectional.only(start: AppSpacing.xl),
            child: row(child),
          ),
        if (canCreate && !searching)
          Padding(
            padding: const EdgeInsetsDirectional.only(start: AppSpacing.xl),
            child: AppListRow(
              key: ValueKey('category-add-in-${parent.id}'),
              leading: const SizedBox(width: 40, child: Icon(LucideIcons.plus, color: AppColors.primary)),
              title: context.t('categories.add_inside', {'name': parent.name}),
              onTap: () => addCategory(context, kind: _kind, parent: parent),
            ),
          ),
      ],
    ];
  }
}
