import 'dart:async';

import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:lucide_icons_flutter/lucide_icons.dart';
import 'package:material_ui/material_ui.dart';

import '../../../app/app_strings.dart';
import '../../../core/api/api_failure.dart';
import '../../../core/session/session_providers.dart';
import '../../../core/widgets/widgets.dart';
import '../domain/category.dart' show searchKey;
import '../domain/tag.dart';
import 'categories_providers.dart';
import 'parts.dart';
import 'tags_view.dart';

/// Picks any number of tags in a sheet, starting from [selected]. Whoever may add tags makes a new one from what was
/// typed. Returns the tags in the order they were chosen, or null when the sheet was closed without "Done".
Future<List<TagSummary>?> pickTags(BuildContext context, {List<TagSummary> selected = const []}) =>
    PickerSheet.show(context, (_) => _TagPicker(selected: selected));

class _TagPicker extends ConsumerStatefulWidget {
  const _TagPicker({required this.selected});

  final List<TagSummary> selected;

  @override
  ConsumerState<_TagPicker> createState() => _TagPickerState();
}

class _TagPickerState extends ConsumerState<_TagPicker> {
  final _search = TextEditingController();
  Timer? _typing;

  /// What the API is asked for: the text of the field once the typing pauses.
  String _query = '';

  /// The chosen tags by id, in the order they were chosen.
  late final Map<String, TagSummary> _chosen = {for (final tag in widget.selected) tag.id: tag};

  /// The ones that stand first: what was chosen when the sheet opened, and the ones made here. Rows do not jump when
  /// they are ticked.
  late final List<TagSummary> _first = [...widget.selected];
  bool _busy = false;
  Object? _error;

  @override
  void dispose() {
    _typing?.cancel();
    _search.dispose();
    super.dispose();
  }

  void _searched(String text) {
    _typing?.cancel();
    setState(() => _error = null);
    _typing = Timer(searchPause, () => setState(() => _query = text.trim()));
  }

  void _toggle(TagSummary tag) => setState(() {
    if (_chosen.remove(tag.id) == null) _chosen[tag.id] = tag;
  });

  Future<void> _create(String name) async {
    setState(() {
      _busy = true;
      _error = null;
    });
    try {
      final tag = await ref.read(tagChangesProvider.notifier).create(name);
      if (!mounted) return;
      setState(() {
        _first.insert(0, tag);
        _chosen[tag.id] = tag;
        _search.clear();
        _query = '';
      });
    } on ApiFailure catch (failure) {
      if (mounted) setState(() => _error = failure);
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    final feed = ref.watch(tagFeedProvider(_query));
    return PickerSheet(
      title: context.t('tags.pick'),
      search: _search,
      onSearch: _searched,
      action: feed.error is ForbiddenFailure
          ? null
          : AppButton(
              key: const Key('tag-picker-done'),
              label: context.t('tags.done'),
              onPressed: () => Navigator.of(context).pop(_chosen.values.toList()),
            ),
      body: ListView(
        padding: const EdgeInsetsDirectional.only(bottom: AppSpacing.lg),
        children: _rows(context, feed),
      ),
    );
  }

  List<Widget> _rows(BuildContext context, AsyncValue<TagFeed> feed) {
    Widget inset(Widget child) => Padding(
      padding: const EdgeInsetsDirectional.symmetric(horizontal: AppSpacing.gutter),
      child: child,
    );
    final value = feed.isReloading ? null : feed.value;
    if (value == null) {
      return [
        inset(
          feed.hasError && !feed.isLoading
              ? LoadError(feed.error!, onRetry: () => ref.invalidate(tagFeedProvider(_query)))
              : const LoadingBlocks(rows: 4),
        ),
      ];
    }
    final key = searchKey(_query);
    final first = _first.where((tag) => searchKey(tag.name).contains(key)).toList();
    final firstIds = {for (final tag in first) tag.id};
    final tags = <TagSummary>[...first, ...value.tags.where((tag) => !firstIds.contains(tag.id))];
    final exists = tags.any((tag) => searchKey(tag.name) == key);
    final canCreate = _query.isNotEmpty && !exists && ref.watch(canProvider('categories.create'));
    final error = _error;

    return [
      if (value.fromCache) inset(const OfflineNotice()),
      if (canCreate)
        AppListRow(
          key: const Key('tag-picker-create'),
          leading: const Icon(LucideIcons.plus, color: AppColors.primary),
          title: context.t('tags.create_named', {'name': _query}),
          onTap: _busy ? null : () => _create(_query),
        ),
      // The name is not in a field of its own here, so the API's message about it stands under the row.
      if (error != null) inset(CategoryError(error)),
      if (tags.isEmpty && !canCreate)
        inset(EmptyState(message: context.t(_query.isEmpty ? 'tags.empty' : 'common.no_match'))),
      for (final tag in tags)
        MergeSemantics(
          child: AppListRow(
            key: ValueKey('pick-tag-${tag.id}'),
            title: tag.name,
            trailing: Checkbox(value: _chosen.containsKey(tag.id), onChanged: (_) => _toggle(tag)),
            onTap: () => _toggle(tag),
          ),
        ),
      inset(MoreTags(query: _query, feed: value)),
    ];
  }
}
