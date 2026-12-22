import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:lucide_icons_flutter/lucide_icons.dart';
import 'package:material_ui/material_ui.dart';

import '../../../app/app_strings.dart';
import '../../../core/api/api_failure.dart';
import '../../../core/widgets/widgets.dart';
import '../domain/tag.dart';
import 'categories_providers.dart';
import 'parts.dart';

/// How long the typing pauses before the API is asked.
const searchPause = Duration(milliseconds: 300);

/// The tags of the workspace that contain [query], a page at a time. The API searches.
class TagsView extends ConsumerWidget {
  const TagsView({super.key, required this.query});

  final String query;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    return AsyncBody<TagFeed>(
      value: ref.watch(tagFeedProvider(query)),
      onRetry: () => ref.invalidate(tagFeedLoaderProvider(query)),
      builder: (context, feed) => Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          if (feed.fromCache) const OfflineNotice(),
          if (query.isEmpty) ...[
            Text(context.t('tags.intro'), style: AppText.caption),
            const SizedBox(height: AppSpacing.md),
          ],
          if (feed.tags.isEmpty)
            EmptyState(message: context.t(query.isEmpty ? 'tags.empty' : 'common.no_match'))
          else
            AppListCard(
              children: [
                for (final tag in feed.tags)
                  AppListRow(
                    key: ValueKey('tag-${tag.id}'),
                    leading: const Icon(LucideIcons.tag, size: 20, color: AppColors.muted),
                    title: tag.name,
                    chevron: tag.canUpdate || tag.canDelete,
                    onTap: tag.canUpdate || tag.canDelete ? () => showTagForm(context, tag: tag) : null,
                  ),
              ],
            ),
          MoreTags(query: query, feed: feed),
        ],
      ),
    );
  }
}

/// The button that brings the next page of [feed], and why the last try failed.
class MoreTags extends ConsumerWidget {
  const MoreTags({super.key, required this.query, required this.feed});

  final String query;
  final TagFeed feed;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    if (feed.nextCursor == null) return const SizedBox.shrink();
    return Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        FormError(feed.moreError),
        const SizedBox(height: AppSpacing.lg),
        AppButton(
          key: const Key('tags-more'),
          label: context.t(feed.moreError == null ? 'common.show_more' : 'common.try_again'),
          kind: AppButtonKind.secondary,
          loading: feed.loadingMore,
          onPressed: () => ref.read(tagFeedLoaderProvider(query).notifier).loadMore(),
        ),
      ],
    );
  }
}

/// The form for a new tag, or for an existing one with its delete button.
Future<void> showTagForm(BuildContext context, {Tag? tag}) => showAppSheet<void>(
  context,
  title: context.t(tag == null ? 'tags.add' : 'tags.rename'),
  builder: (_) => _TagForm(tag: tag),
);

class _TagForm extends ConsumerStatefulWidget {
  const _TagForm({this.tag});

  final Tag? tag;

  @override
  ConsumerState<_TagForm> createState() => _TagFormState();
}

class _TagFormState extends ConsumerState<_TagForm> {
  late final _name = TextEditingController(text: widget.tag?.name);
  bool _busy = false;
  Object? _error;

  @override
  void dispose() {
    _name.dispose();
    super.dispose();
  }

  Future<void> _run(Future<void> Function(TagChanges tags) write, String done) async {
    setState(() {
      _busy = true;
      _error = null;
    });
    try {
      await write(ref.read(tagChangesProvider.notifier));
      if (!mounted) return;
      showAppMessage(context, done);
      Navigator.of(context).pop();
    } on ApiFailure catch (failure) {
      if (mounted) setState(() => _error = failure);
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  Future<void> _save() async {
    final name = _name.text.trim();
    final tag = widget.tag;
    if (name.isEmpty) {
      setState(() => _error = localValidation({'name': context.t('validation.required')}));
    } else if (name == tag?.name) {
      Navigator.of(context).pop();
    } else if (tag == null) {
      await _run((tags) => tags.create(name), context.t('tags.added', {'name': name}));
    } else {
      await _run((tags) => tags.rename(tag.id, name), context.t('common.saved'));
    }
  }

  Future<void> _delete() async {
    final tag = widget.tag!;
    final confirmed = await showAppConfirm(
      context,
      title: context.t('tags.delete_title', {'name': tag.name}),
      message: context.t('tags.delete_confirm'),
      confirmLabel: context.t('tags.delete'),
      danger: true,
    );
    if (!confirmed || !mounted) return;
    await _run((tags) => tags.delete(tag.id), context.t('tags.deleted', {'name': tag.name}));
  }

  @override
  Widget build(BuildContext context) {
    final canSave = widget.tag?.canUpdate ?? true;
    return Column(
      mainAxisSize: MainAxisSize.min,
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        AppTextField(
          key: const Key('tag-name'),
          controller: _name,
          label: context.t('tags.name'),
          error: fieldError(_error, 'name'),
          enabled: canSave,
          maxLength: maxTagLength,
          textInputAction: TextInputAction.done,
          onSubmitted: (_) => _busy ? null : _save(),
        ),
        CategoryError(_error, fields: const ['name'], adding: widget.tag == null),
        if (canSave) ...[
          const SizedBox(height: AppSpacing.lg),
          AppButton(key: const Key('tag-save'), label: context.t('common.save'), loading: _busy, onPressed: _save),
        ],
        if (widget.tag?.canDelete ?? false) ...[
          const SizedBox(height: AppSpacing.sm),
          AppButton(
            key: const Key('tag-delete'),
            label: context.t('tags.delete'),
            kind: AppButtonKind.danger,
            icon: LucideIcons.trash2,
            onPressed: _busy ? null : _delete,
          ),
        ],
      ],
    );
  }
}
