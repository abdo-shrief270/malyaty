import 'dart:async';

import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:lucide_icons_flutter/lucide_icons.dart';
import 'package:material_ui/material_ui.dart';

import '../../../app/app_strings.dart';
import '../../../core/api/api_failure.dart';
import '../../../core/session/session_providers.dart';
import '../../../core/widgets/widgets.dart';
import '../data/attachments_api.dart';
import '../domain/attachment.dart';
import '../domain/phone_files.dart';
import 'add_files.dart';
import 'attachments_providers.dart';
import 'image_viewer.dart';
import 'parts.dart';
import 'upload_queue.dart';

/// The files of one record, for the record's own screen: the list, adding, opening and deleting.
///
///     AttachmentsSection(
///       recordType: 'due',
///       recordId: due.id,
///       attachments: due.attachments,       // Attachment.listOf(json['attachments'])
///       canChange: due.canUpdate,           // `can.update` of the record
///       onReload: () async { ... },         // loads the record again
///     )
///
/// Shows nothing to a member without `attachments.view`: the API gives them an empty list, which is not "no files".
class AttachmentsSection extends ConsumerWidget {
  const AttachmentsSection({
    super.key,
    required this.recordType,
    required this.recordId,
    required this.attachments,
    required this.canChange,
    required this.onReload,
    this.kind = AttachmentKind.receipt,
    this.files = const [],
    this.onQueueChanged,
  });

  /// The API's name for the record: `due`, `transaction`...
  final String recordType;
  final String recordId;

  /// The files the record's own answer carries.
  final List<Attachment> attachments;

  /// Whether the member may change the record now.
  final bool canChange;

  /// Loads the record again after a change and completes when the new answer is on the screen. Returns true only when it
  /// came from the API: false when the last answer the phone kept is shown instead, or when it failed. After a lost
  /// connection the person is told to look at the list, so an old list must not pass for a fresh one.
  final Future<bool> Function() onReload;

  /// What a new file is until the person says otherwise.
  final AttachmentKind kind;

  /// Files that are sent at once: `uploadChosenFiles` passes those a form collected.
  final List<ChosenFile> files;

  /// Called with how many files have not arrived, whenever something about them changed.
  final ValueChanged<int>? onQueueChanged;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final userId = ref.watch(currentUserProvider.select((user) => user?.id));
    final workspaceId = ref.watch(currentWorkspaceIdProvider);
    if (!ref.watch(canProvider('attachments.view'))) return const SizedBox.shrink();
    // Another user, workspace or record starts from nothing: files and messages of the last one are gone.
    return _Files(key: ValueKey((userId, workspaceId, recordType, recordId)), section: this, workspaceId: workspaceId);
  }
}

class _Files extends ConsumerStatefulWidget {
  const _Files({super.key, required this.section, required this.workspaceId});

  final AttachmentsSection section;
  final String? workspaceId;

  @override
  ConsumerState<_Files> createState() => _FilesState();
}

class _FilesState extends ConsumerState<_Files> with AutomaticKeepAliveClientMixin {
  late final UploadQueue _queue;

  /// What was done here and the record's list does not say yet.
  final _added = <Attachment>[];
  final _removed = <String>{};

  /// The files being opened or deleted.
  final _busy = <String>{};

  AttachmentsSection get _section => widget.section;

  /// A list drops the rows that are scrolled away: files on their way would go with them.
  @override
  bool get wantKeepAlive => true;

  @override
  void initState() {
    super.initState();
    _queue = UploadQueue(
      send: (file) => ref.read(attachmentChangesProvider.notifier).add(_section.recordType, _section.recordId, file),
      onArrived: _added.add,
      reload: () => _section.onReload(),
      isCurrent: () => ref.read(currentWorkspaceIdProvider) == widget.workspaceId,
    )..addListener(_queueChanged);
    if (_section.files.isNotEmpty) scheduleMicrotask(() => mounted ? _queue.add(_section.files) : null);
  }

  @override
  void didUpdateWidget(_Files old) {
    super.didUpdateWidget(old);
    final listed = {for (final attachment in _section.attachments) attachment.id};
    _added.removeWhere((a) => listed.contains(a.id));
    _removed.removeWhere((id) => !listed.contains(id));
  }

  @override
  void dispose() {
    _queue.dispose();
    super.dispose();
  }

  void _queueChanged() {
    if (!mounted) return;
    setState(() {});
    _section.onQueueChanged?.call(_queue.items.length);
  }

  Future<void> _add() async {
    final chosen = await chooseFiles(context, kind: _section.kind);
    if (chosen == null) return;
    mounted ? _queue.add(chosen) : chosen.discard();
  }

  Future<void> _reload() async {
    try {
      await _section.onReload();
    } on Object {
      // The record's own screen shows what is wrong with it.
    }
  }

  Future<void> _open(Attachment attachment, AttachmentOpener? opener) async {
    if (attachment.isImage) return showAttachmentImage(context, attachment);
    setState(() => _busy.add(attachment.id));
    String? message;
    var gone = false;
    try {
      final bytes = await ref.read(attachmentsApiProvider).content(attachment.id);
      if (!mounted) return;
      final opened = await opener!.open(bytes, name: attachment.name, mime: attachment.mime);
      if (!opened && mounted) message = context.t('attachments.no_app');
    } on Exception catch (failure) {
      gone = failure is NotFoundFailure;
      if (mounted) message = attachmentFailureMessage(context.strings, failure);
    } finally {
      if (mounted) setState(() => _busy.remove(attachment.id));
    }
    if (message != null && mounted) showAppMessage(context, message);
    if (gone) await _reload();
  }

  Future<void> _delete(Attachment attachment) async {
    final confirmed = await showAppConfirm(
      context,
      title: context.t('attachments.delete_title', {'name': shortFileName(attachment.name)}),
      message: context.t('attachments.delete_confirm'),
      confirmLabel: context.t('attachments.delete'),
      danger: true,
    );
    if (!confirmed || !mounted) return;
    setState(() => _busy.add(attachment.id));
    ApiFailure? failure;
    try {
      await ref.read(attachmentChangesProvider.notifier).delete(attachment.id);
    } on NotFoundFailure {
      // Somebody else was faster, or the answer to the first try was lost. It is gone, as wanted.
    } on ApiFailure catch (caught) {
      failure = caught;
    }
    if (!mounted) return;
    setState(() {
      _busy.remove(attachment.id);
      if (failure == null) {
        _removed.add(attachment.id);
        _added.removeWhere((a) => a.id == attachment.id);
      }
    });
    showAppMessage(
      context,
      failure == null ? context.t('attachments.deleted') : attachmentFailureMessage(context.strings, failure),
    );
    // A refusal means that the record on the screen is out of date.
    if (failure is! NetworkFailure && failure is! UnauthenticatedFailure) await _reload();
  }

  Future<void> _leave() async {
    final leave = await showAppConfirm(
      context,
      title: context.t('attachments.leave_title'),
      message: context.t('attachments.leave_confirm'),
      confirmLabel: context.t('attachments.leave'),
      cancelLabel: context.t('attachments.stay'),
      danger: true,
    );
    if (leave && mounted) Navigator.of(context).pop();
  }

  @override
  Widget build(BuildContext context) {
    super.build(context);
    final opener = ref.watch(attachmentOpenerProvider);
    final canAdd = _section.canChange && ref.watch(canPickFilesProvider);
    final canDelete = _section.canChange && ref.watch(canProvider('attachments.delete'));
    final shown = [..._section.attachments, ..._added].where((a) => !_removed.contains(a.id)).toList();
    final items = _queue.items;
    return PopScope(
      canPop: !_queue.isSending,
      onPopInvokedWithResult: (didPop, _) => didPop ? null : _leave(),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        mainAxisSize: MainAxisSize.min,
        children: [
          SectionTitle(title: context.t('attachments.title')),
          const SizedBox(height: AppSpacing.sm),
          if (shown.isEmpty && items.isEmpty)
            Text(context.t('attachments.empty'), style: AppText.body.copyWith(color: AppColors.muted))
          else
            AppListCard(
              children: [
                for (final attachment in shown)
                  AttachmentRow(
                    key: ValueKey('attachment-${attachment.id}'),
                    attachment: attachment,
                    busy: _busy.contains(attachment.id),
                    onOpen: attachment.isImage || opener != null ? () => _open(attachment, opener) : null,
                    onDelete: canDelete ? () => _delete(attachment) : null,
                  ),
                for (final item in items) ChosenFileRow.uploading(context, item, _queue, key: ObjectKey(item)),
              ],
            ),
          if (opener == null && shown.any((a) => !a.isImage))
            Padding(
              padding: const EdgeInsetsDirectional.only(top: AppSpacing.sm),
              child: Text(context.t('attachments.images_only'), style: AppText.caption),
            ),
          if (canAdd) ...[
            const SizedBox(height: AppSpacing.md),
            AppButton(
              key: const Key('attachment-add'),
              label: context.t('attachments.add'),
              kind: AppButtonKind.secondary,
              icon: LucideIcons.paperclip,
              onPressed: _add,
            ),
          ],
        ],
      ),
    );
  }
}

/// Sends the [files] a form collected before its record existed, once it has an id. A screen shows each one on its way
/// and closes by itself when all arrived; when one did not, the person tries again or goes on without it. It returns when
/// that screen is closed. The record is saved by then: the form closes too and never sends itself again. The phone's
/// copies of the files are deleted then, those that did not arrive too.
///
/// [load] returns the files on the record as the API has them now (`GET /<records>/{id}`) and throws when it cannot.
Future<void> uploadChosenFiles(
  BuildContext context, {
  required String recordType,
  required String recordId,
  required List<ChosenFile> files,
  required Future<List<Attachment>> Function() load,
}) async {
  if (files.isEmpty) return;
  await Navigator.of(context).push(
    MaterialPageRoute<void>(
      builder: (_) => _UploadScreen(recordType: recordType, recordId: recordId, files: files, load: load),
    ),
  );
  files.discard();
}

class _UploadScreen extends ConsumerStatefulWidget {
  const _UploadScreen({required this.recordType, required this.recordId, required this.files, required this.load});

  final String recordType;
  final String recordId;
  final List<ChosenFile> files;
  final Future<List<Attachment>> Function() load;

  @override
  ConsumerState<_UploadScreen> createState() => _UploadScreenState();
}

class _UploadScreenState extends ConsumerState<_UploadScreen> {
  var _attachments = const <Attachment>[];

  /// Whose record it is: a user in one workspace.
  late final String _owner;

  /// The user or the workspace changed. That stays so after a switch back: some files may have arrived before it, and
  /// sending all of them again would add those twice.
  bool _left = false;

  static final _ownerProvider = Provider.autoDispose<String>(
    (ref) => CapabilitiesLoader.owner(
      ref.watch(currentUserProvider.select((user) => user?.id)) ?? '',
      ref.watch(currentWorkspaceIdProvider),
    ),
  );

  @override
  void initState() {
    super.initState();
    _owner = ref.read(_ownerProvider);
  }

  Future<bool> _reload() async {
    final attachments = await widget.load();
    if (mounted) setState(() => _attachments = attachments);
    return true;
  }

  void _changed(int left) {
    if (left == 0 && ModalRoute.of(context)!.isCurrent) Navigator.of(context).pop();
  }

  @override
  Widget build(BuildContext context) {
    if (ref.watch(_ownerProvider) != _owner) _left = true;
    return AppPage(
      title: context.t('attachments.adding'),
      bottom: AppButton(
        key: const Key('attachments-done'),
        label: context.t('attachments.go_on'),
        kind: AppButtonKind.secondary,
        // Asks first while files are on their way.
        onPressed: () => Navigator.of(context).maybePop(),
      ),
      children: [
        Text(context.t(_left ? 'attachments.left_workspace' : 'attachments.saved_adding'), style: AppText.body),
        if (!_left) ...[
          const SectionGap(),
          AttachmentsSection(
            recordType: widget.recordType,
            recordId: widget.recordId,
            attachments: _attachments,
            canChange: true,
            onReload: _reload,
            files: widget.files,
            onQueueChanged: _changed,
          ),
        ],
      ],
    );
  }
}
