import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:lucide_icons_flutter/lucide_icons.dart';
import 'package:material_ui/material_ui.dart';

import '../../../app/app_strings.dart';
import '../../../app/workspace/choice_screen.dart';
import '../../../core/api/api_failure.dart';
import '../../../core/api/json.dart';
import '../../../core/widgets/widgets.dart';
import '../domain/category.dart';
import 'categories_providers.dart';
import 'category_looks.dart';
import 'icon_picker.dart';
import 'parts.dart';

/// Opens the form for a new category and returns it once it is saved, or null. With [kindIsFixed] it stays an expense
/// or an income: the picker of an expense has no use for the other.
Future<Category?> addCategory(
  BuildContext context, {
  required CategoryKind kind,
  bool kindIsFixed = false,
  Category? parent,
  String name = '',
}) => Navigator.of(context).push(
  MaterialPageRoute<Category>(
    builder: (_) => CategoryFormScreen.add(kind: kind, kindIsFixed: kindIsFixed, parent: parent, name: name),
  ),
);

/// One category: its name, its place, its looks and its budget group, and moving it to the archive, bringing it back
/// or deleting it. What the member may do comes from the category's `can`. A system category offers its name and looks
/// only.
class CategoryFormScreen extends ConsumerStatefulWidget {
  const CategoryFormScreen({super.key, required Category this.category})
    : kind = null,
      kindIsFixed = false,
      parent = null,
      name = '';

  const CategoryFormScreen.add({
    super.key,
    required CategoryKind this.kind,
    this.kindIsFixed = false,
    this.parent,
    this.name = '',
  }) : category = null;

  /// Null for a new one.
  final Category? category;
  final CategoryKind? kind;
  final bool kindIsFixed;
  final Category? parent;
  final String name;

  @override
  ConsumerState<CategoryFormScreen> createState() => _CategoryFormScreenState();
}

class _CategoryFormScreenState extends ConsumerState<CategoryFormScreen> {
  late final _name = TextEditingController(text: widget.category?.name ?? widget.name);
  late CategoryKind _kind = widget.category?.kind ?? widget.kind!;
  late String? _parentId = widget.category?.parentId ?? widget.parent?.id;
  late String? _icon = widget.category?.icon;
  late String? _color = widget.category?.color ?? widget.parent?.color;
  late BudgetGroup? _group = widget.category?.budgetGroup ?? widget.parent?.budgetGroup;

  /// What the user chose with their own hands, which the main category does not replace.
  late final _chosen = <String>{
    if (widget.category != null) ...['color', 'group'],
  };
  bool _busy = false;
  bool _deleting = false;
  Object? _error;

  static const _fields = ['name', 'kind', 'parent_id', 'icon', 'budget_group'];

  @override
  void dispose() {
    _name.dispose();
    super.dispose();
  }

  CategoriesLoader get _writer => ref.read(categoriesLoaderProvider.notifier);

  /// The form as the API takes it. For a category that exists, only what is different.
  Json _body() {
    final before = widget.category;
    final now = <String, Object?>{
      'name': _name.text.trim(),
      'kind': _kind.name,
      'parent_id': _parentId,
      'icon': _icon,
      'color': _color,
      'budget_group': _group?.name,
    };
    if (before == null) return now;
    final was = <String, Object?>{
      'name': before.name,
      'kind': before.kind.name,
      'parent_id': before.parentId,
      'icon': before.icon,
      'color': before.color,
      'budget_group': before.budgetGroup?.name,
    };
    return {
      for (final MapEntry(:key, :value) in now.entries)
        if (value != was[key]) key: value,
    };
  }

  /// Runs a write, says what was done and closes with its answer. On a failure the form stays and says why, unless
  /// [handled] took care of it.
  Future<void> _run<T>(
    Future<T> Function() write, {
    String? done,
    bool deleting = false,
    Future<bool> Function(ApiFailure failure)? handled,
  }) async {
    setState(() {
      _busy = true;
      _deleting = deleting;
      _error = null;
    });
    ApiFailure? failure;
    try {
      final answer = await write();
      if (!mounted) return;
      if (done != null) showAppMessage(context, done);
      closePage(context, answer is Category ? answer : null);
    } on ApiFailure catch (caught) {
      failure = caught;
    } finally {
      if (mounted) setState(() => _busy = false);
    }
    if (failure == null || !mounted) return;
    if (handled != null && await handled(failure)) return;
    if (mounted) _show(failure);
  }

  void _show(ApiFailure failure) {
    setState(() => _error = failure);
    // The fields a message can stand at are at the top, and the button is always in reach.
    final scroll = PrimaryScrollController.maybeOf(context);
    if (failure is ValidationFailure && (scroll?.hasClients ?? false)) {
      scroll!.animateTo(0, duration: const Duration(milliseconds: 200), curve: Curves.easeOut);
    }
  }

  bool _hasName() {
    if (_name.text.trim().isNotEmpty) return true;
    _show(localValidation({'name': context.t('validation.required')}));
    return false;
  }

  Future<void> _save() async {
    if (!_hasName()) return;
    final body = _body();
    final category = widget.category;
    if (category == null) {
      final done = context.t('categories.added', {'name': body['name']});
      await _run(() => _writer.create(body), done: done);
    } else if (body.isEmpty) {
      closePage<void>(context);
    } else {
      await _run(() => _writer.save(category.id, body), done: context.t('common.saved'));
    }
  }

  /// Saves what changed in the form with it.
  Future<void> _archive({required bool withChildren}) async {
    if (!_hasName()) return;
    final category = widget.category!;
    if (withChildren) {
      final confirmed = await showAppConfirm(
        context,
        title: context.t('categories.archive_title', {'name': category.name}),
        message: context.t('categories.archive_children'),
        confirmLabel: context.t('categories.archive'),
      );
      if (!confirmed || !mounted) return;
    }
    await _run(
      () => _writer.save(category.id, {..._body(), 'is_archived': true}),
      done: context.t('categories.archived_done', {'name': _name.text.trim()}),
    );
  }

  /// Saves what changed in the form with it: a child whose main category is in the archive comes back only by moving
  /// to another one in the same request.
  Future<void> _restore({required bool withChildren}) async {
    if (!_hasName()) return;
    final category = widget.category!;
    await _run(
      () => _writer.save(category.id, {..._body(), 'is_archived': false}),
      done: context.t(withChildren ? 'categories.restored_alone' : 'categories.restored', {'name': _name.text.trim()}),
    );
  }

  Future<void> _delete() async {
    final category = widget.category!;
    final confirmed = await showAppConfirm(
      context,
      title: context.t('categories.delete_title', {'name': category.name}),
      message: context.t('categories.delete_confirm'),
      confirmLabel: context.t('categories.delete'),
      danger: true,
    );
    if (!confirmed || !mounted) return;
    await _run(
      () => _writer.delete(category.id),
      done: context.t('categories.deleted', {'name': category.name}),
      deleting: true,
      handled: (failure) async {
        if (failure.code != 'category_in_use' || category.isArchived || !category.canArchive) return false;
        final archive = await showAppConfirm(
          context,
          title: context.t('categories.in_use_title', {'name': category.name}),
          message: context.t('categories.in_use_archive'),
          confirmLabel: context.t('categories.archive'),
        );
        if (archive && mounted) await _archive(withChildren: false);
        return true;
      },
    );
  }

  Future<void> _pickParent(CategoryList list) async {
    final picked = await pickChoice(
      context,
      title: context.t('categories.parent'),
      current: _parentId ?? '',
      choices: [
        Choice('', context.t('categories.parent_none')),
        for (final parent in list.group(_kind, null))
          if (parent.id != widget.category?.id && parent.isCounted && !parent.isArchived)
            Choice(parent.id, parent.name),
      ],
    );
    if (picked == null || !mounted) return;
    setState(() {
      final parent = list.find(picked);
      _parentId = parent?.id;
      if (parent == null) return;
      if (!_chosen.contains('color')) _color = parent.color;
      if (!_chosen.contains('group')) _group = parent.budgetGroup;
    });
  }

  Future<void> _pickIcon() async {
    final picked = await pickCategoryIcon(context, current: _icon, color: _color);
    if (picked != null && mounted) setState(() => _icon = picked.icon);
  }

  Future<void> _pickGroup() async {
    final picked = await pickChoice(
      context,
      title: context.t('categories.group'),
      current: _group?.name ?? 'none',
      choices: [
        for (final name in [for (final group in BudgetGroup.values) group.name, 'none'])
          Choice(name, context.t('categories.group.$name'), context.t('categories.group.${name}_help')),
      ],
    );
    if (picked == null || !mounted) return;
    setState(() {
      _group = BudgetGroup.values.asNameMap()[picked];
      _chosen.add('group');
    });
  }

  String _iconLabel(BuildContext context) => switch (_icon) {
    null => context.t('categories.icon_none'),
    final name when categoryIcons.containsKey(name) => context.t('categories.icon.$name'),
    _ => context.t('categories.icon_unknown'),
  };

  @override
  Widget build(BuildContext context) {
    final category = widget.category;
    final list = ref.watch(categoriesProvider).value ?? const CategoryList([]);
    final children = category == null ? const <Category>[] : list.group(category.kind, category.id);
    final editable = category?.canUpdate ?? true;
    final isSystem = category?.isSystem ?? false;
    final parent = list.find(_parentId);
    final kindError = fieldError(_error, 'kind');
    final error = CategoryError(_error, fields: _fields, deleting: _deleting, adding: category == null);

    Widget row(String field, String title, String value, VoidCallback onTap, {Widget? leading}) => AppListRow(
      key: Key('category-$field'),
      leading: leading,
      title: title,
      caption: value,
      status: fieldError(_error, field),
      statusColor: AppColors.danger,
      chevron: editable,
      onTap: editable ? onTap : null,
    );

    return AppPage(
      title: context.t(category == null ? 'categories.add' : 'categories.edit'),
      // Beside the button that was pressed: the form is longer than the screen.
      bottom: editable
          ? Column(
              mainAxisSize: MainAxisSize.min,
              crossAxisAlignment: CrossAxisAlignment.stretch,
              children: [
                error,
                AppButton(
                  key: const Key('category-save'),
                  label: context.t('common.save'),
                  loading: _busy,
                  onPressed: _save,
                ),
              ],
            )
          : null,
      children: [
        for (final (icon, message) in [
          if (!editable)
            (LucideIcons.lock, 'categories.fixed_help')
          else if (isSystem)
            (LucideIcons.lock, 'categories.system_help'),
          if (category?.isArchived ?? false) (LucideIcons.archive, 'categories.archived_notice'),
        ]) ...[NoticeCard(icon: icon, message: context.t(message)), const SectionGap()],
        AppTextField(
          key: const Key('category-name'),
          controller: _name,
          label: context.t('categories.name'),
          error: fieldError(_error, 'name'),
          enabled: editable,
          maxLength: 100,
          textInputAction: TextInputAction.done,
        ),
        if (editable && !isSystem && !widget.kindIsFixed && children.isEmpty) ...[
          const SectionGap(),
          _label(context.t('categories.kind')),
          Segments<CategoryKind>(
            options: {for (final kind in CategoryKind.values) kind: context.t('categories.kind.${kind.name}')},
            selected: _kind,
            onChanged: (kind) => setState(() {
              if (kind == _kind) return;
              _kind = kind;
              // A main category of the other kind cannot hold it, and only an expense has a budget group.
              _parentId = null;
              if (kind == CategoryKind.income) _group = null;
            }),
          ),
          if (kindError != null)
            Padding(
              padding: const EdgeInsetsDirectional.only(top: 6, start: AppSpacing.xs),
              child: Text(kindError, style: AppText.caption.copyWith(color: AppColors.danger)),
            ),
        ],
        const SectionGap(),
        AppListCard(
          children: [
            // A category that holds others cannot go inside another one.
            if (!isSystem && children.isEmpty)
              row(
                'parent_id',
                context.t('categories.parent'),
                parent == null
                    ? context.t('categories.parent_none')
                    : parent.isArchived
                    ? '${parent.name} · ${context.t('categories.in_archive')}'
                    : parent.name,
                () => _pickParent(list),
              ),
            row(
              'icon',
              context.t('categories.icon'),
              _iconLabel(context),
              _pickIcon,
              leading: CategoryIcon(icon: _icon, color: _color),
            ),
            if (_kind == CategoryKind.expense && !isSystem)
              row(
                'budget_group',
                context.t('categories.group'),
                '${context.t('categories.group.${_group?.name ?? 'none'}')}\n${context.t('categories.group_help')}',
                _pickGroup,
              ),
          ],
        ),
        if (editable) ...[
          const SectionGap(),
          _label(context.t('categories.color')),
          ColorChoice(
            current: _color,
            onChanged: (value) => setState(() {
              _color = value;
              _chosen.add('color');
            }),
          ),
        ],
        if (!editable) error,
        if (category != null) ...[
          const SectionGap(factor: 2),
          if (category.isArchived && category.canUpdate) ...[
            AppButton(
              key: const Key('category-restore'),
              label: context.t('categories.restore'),
              kind: AppButtonKind.secondary,
              icon: LucideIcons.archiveRestore,
              onPressed: _busy ? null : () => _restore(withChildren: children.isNotEmpty),
            ),
            const SizedBox(height: AppSpacing.sm),
          ] else if (!category.isArchived && category.canArchive) ...[
            AppButton(
              key: const Key('category-archive'),
              label: context.t('categories.archive'),
              kind: AppButtonKind.secondary,
              icon: LucideIcons.archive,
              onPressed: _busy ? null : () => _archive(withChildren: children.any((child) => !child.isArchived)),
            ),
            const SizedBox(height: AppSpacing.sm),
          ],
          if (category.canDelete)
            AppButton(
              key: const Key('category-delete'),
              label: context.t('categories.delete'),
              kind: AppButtonKind.danger,
              icon: LucideIcons.trash2,
              onPressed: _busy ? null : _delete,
            ),
        ],
      ],
    );
  }

  Widget _label(String text) => Padding(
    padding: const EdgeInsetsDirectional.only(start: AppSpacing.xs, bottom: 6),
    child: Text(
      text,
      style: AppText.caption.copyWith(color: AppColors.ink, fontWeight: FontWeight.w600),
    ),
  );
}
