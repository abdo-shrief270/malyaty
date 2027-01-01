import 'dart:async';

import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:lucide_icons_flutter/lucide_icons.dart';
import 'package:material_ui/material_ui.dart';

import '../../../app/app_strings.dart';
import '../../../core/session/session_providers.dart';
import '../../../core/widgets/widgets.dart';
import '../../transactions/transactions_feature.dart' show LoadError, OfflineNotice, OwnerGuard, searchPause;
import '../domain/project.dart';
import 'parts.dart';
import 'project_form_screen.dart';
import 'projects_providers.dart';
import 'work_loading.dart';

/// Picks one project in a sheet, the newest first: the API searches the names. With [contactId] only the ones of that
/// client; otherwise a new one can be added on the way. [currentId] is the one the record has already, and is marked.
/// Cancelled ones are not offered. Returns null when the sheet was closed without a choice, and when the workspace changed.
///
/// It needs `projects.view`: ask `canProvider` before offering it.
Future<Project?> pickProject(BuildContext context, {String? contactId, String? currentId}) =>
    showModalBottomSheet<Project>(
      context: context,
      isScrollControlled: true,
      useSafeArea: true,
      builder: (_) => OwnerGuard(
        isSheet: true,
        child: _ProjectPicker(contactId: contactId, currentId: currentId),
      ),
    );

class _ProjectPicker extends ConsumerStatefulWidget {
  const _ProjectPicker({required this.contactId, required this.currentId});

  final String? contactId;
  final String? currentId;

  @override
  ConsumerState<_ProjectPicker> createState() => _ProjectPickerState();
}

class _ProjectPickerState extends ConsumerState<_ProjectPicker> {
  final _search = TextEditingController();
  Timer? _typing;

  /// What the API is asked for: the text of the field once the typing pauses. Each text has its own answer, so a late
  /// one never stands under another text.
  String _query = '';

  ProjectQuery get _asked => (show: ProjectShow.toPick, contactId: widget.contactId, search: _query);

  @override
  void dispose() {
    _typing?.cancel();
    _search.dispose();
    super.dispose();
  }

  void _searched(String text) {
    _typing?.cancel();
    _typing = Timer(searchPause, () => setState(() => _query = text.trim()));
  }

  /// A new one is the one that was wanted.
  Future<void> _add() async {
    final added = await addProject(context);
    if (added != null && mounted) Navigator.of(context).pop(added);
  }

  @override
  Widget build(BuildContext context) {
    const gutter = AppSpacing.gutter;
    return Padding(
      padding: EdgeInsetsDirectional.only(bottom: MediaQuery.viewInsetsOf(context).bottom),
      child: SizedBox(
        height: MediaQuery.sizeOf(context).height * 0.9,
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            Padding(
              padding: const EdgeInsetsDirectional.symmetric(horizontal: gutter),
              child: Semantics(
                header: true,
                child: Text(context.t('projects.picker.title'), style: AppText.sectionTitle),
              ),
            ),
            Padding(
              padding: const EdgeInsetsDirectional.fromSTEB(gutter, AppSpacing.sm, gutter, AppSpacing.sm),
              child: AppTextField(
                key: const Key('project-picker-search'),
                controller: _search,
                label: context.t('common.search'),
                textInputAction: TextInputAction.search,
                maxLength: 100,
                onChanged: _searched,
              ),
            ),
            Expanded(
              child: ListView(
                padding: const EdgeInsetsDirectional.only(bottom: AppSpacing.lg),
                children: _rows(context, ref.watch(projectFeedProvider(_asked))),
              ),
            ),
          ],
        ),
      ),
    );
  }

  List<Widget> _rows(BuildContext context, AsyncValue<WorkFeed<Project>> feed) {
    Widget inset(Widget child) => Padding(
      padding: const EdgeInsetsDirectional.symmetric(horizontal: AppSpacing.gutter),
      child: child,
    );
    final value = feed.value;
    void retry() => ref.invalidate(projectFeedLoaderProvider(_asked));
    if (value == null) {
      return [inset(feed.hasError ? LoadError(feed.error!, onRetry: retry) : const LoadingBlocks(rows: 5))];
    }
    return [
      if (value.fromCache) inset(OfflineNotice(onRetry: retry)),
      for (final project in value.items)
        AppListRow(
          key: ValueKey('pick-project-${project.id}'),
          title: project.name,
          // Two projects may have the same name: the client tells them apart.
          caption: project.contact.name,
          trailing: project.id == widget.currentId ? const ChosenMark() : null,
          onTap: () => Navigator.of(context).pop(project),
        ),
      if (value.items.isEmpty)
        inset(EmptyState(message: context.t(_query.isEmpty ? 'projects.picker.empty' : 'common.no_match'))),
      // Of one client only: a new project could be for another.
      if (widget.contactId == null && ref.watch(canProvider('projects.create')))
        inset(
          AppButton(
            key: const Key('project-picker-add'),
            label: context.t('projects.add'),
            kind: AppButtonKind.text,
            icon: LucideIcons.plus,
            onPressed: _add,
          ),
        ),
      inset(MoreButton(feed: value, onMore: ref.read(projectFeedLoaderProvider(_asked).notifier).loadMore)),
    ];
  }
}
