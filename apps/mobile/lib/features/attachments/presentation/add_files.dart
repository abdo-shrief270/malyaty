import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:lucide_icons_flutter/lucide_icons.dart';
import 'package:material_ui/material_ui.dart';

import '../../../app/app_strings.dart';
import '../../../app/workspace/choice_screen.dart';
import '../../../core/session/session_providers.dart';
import '../../../core/widgets/widgets.dart';
import '../domain/attachment.dart';
import '../domain/phone_files.dart';
import 'attachments_providers.dart';
import 'parts.dart';

/// Asks what the files are and picks them with the camera, the gallery or the file browser. Returns them, or null when
/// the person went back. The caller owns the files: see [PhoneFile.discard].
Future<List<ChosenFile>?> chooseFiles(BuildContext context, {AttachmentKind kind = AttachmentKind.receipt}) =>
    showAppSheet<List<ChosenFile>>(
      context,
      title: context.t('attachments.add'),
      builder: (_) => _AddFiles(kind: kind),
    );

class _AddFiles extends ConsumerStatefulWidget {
  const _AddFiles({required this.kind});

  final AttachmentKind kind;

  @override
  ConsumerState<_AddFiles> createState() => _AddFilesState();
}

class _AddFilesState extends ConsumerState<_AddFiles> {
  late AttachmentKind _kind = widget.kind;
  DateTime? _endsOn;
  bool _picking = false;
  Object? _error;

  static String _isoDay(DateTime day) =>
      '${day.year.toString().padLeft(4, '0')}-${day.month.toString().padLeft(2, '0')}-'
      '${day.day.toString().padLeft(2, '0')}';

  Future<void> _pickKind() async {
    final picked = await pickChoice(
      context,
      title: context.t('attachments.kind'),
      current: _kind.name,
      choices: [
        for (final kind in AttachmentKind.values) Choice(kind.name, context.t('attachments.kind.${kind.name}')),
      ],
    );
    if (picked != null && mounted) setState(() => _kind = AttachmentKind.parse(picked));
  }

  Future<void> _pickEnd() async {
    final now = ref.read(clockProvider)().toLocal();
    final picked = await showDatePicker(
      context: context,
      initialDate: _endsOn ?? DateTime(now.year + 1, now.month, now.day),
      firstDate: DateTime(2000),
      lastDate: DateTime(now.year + 50, 12, 31),
      helpText: context.t('attachments.ends'),
    );
    if (picked != null && mounted) setState(() => _endsOn = picked);
  }

  Future<void> _pick(AttachmentSource source, FileOrigin origin) async {
    if (_picking) return;
    setState(() {
      _picking = true;
      _error = null;
    });
    try {
      final files = await source.pick(origin);
      final endsOn = _kind.canExpire && _endsOn != null ? _isoDay(_endsOn!) : null;
      final chosen = [for (final file in files) ChosenFile(file: file, kind: _kind, expiresOn: endsOn)];
      // Closed in the meantime, or closing: the person changed their mind, or was signed out.
      if (!mounted || !ModalRoute.of(context)!.isCurrent) return chosen.discard();
      if (chosen.isNotEmpty) Navigator.of(context).pop(chosen);
    } on Exception catch (error) {
      if (mounted) {
        setState(() => _error = error is AttachmentSourceFailure ? error : const AttachmentSourceFailure());
      }
    } finally {
      if (mounted) setState(() => _picking = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    final source = ref.watch(attachmentSourceProvider);
    return Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      mainAxisSize: MainAxisSize.min,
      children: [
        AppListCard(
          children: [
            AppListRow(
              key: const Key('attachment-kind'),
              title: context.t('attachments.kind'),
              caption: context.t('attachments.kind.${_kind.name}'),
              chevron: true,
              // Nothing may lie on this sheet when the files come back.
              onTap: _picking ? null : _pickKind,
            ),
            if (_kind.canExpire)
              AppListRow(
                key: const Key('attachment-ends'),
                title: context.t('attachments.ends'),
                caption: _endsOn == null ? context.t('attachments.ends_none') : formatDay(context.strings, _endsOn!),
                chevron: _endsOn == null,
                onTap: _picking ? null : _pickEnd,
                trailing: _endsOn == null
                    ? null
                    : IconButton(
                        key: const Key('attachment-ends-clear'),
                        tooltip: context.t('attachments.ends_clear'),
                        constraints: const BoxConstraints.tightFor(
                          width: AppSpacing.iconButton,
                          height: AppSpacing.iconButton,
                        ),
                        icon: const Icon(LucideIcons.x, size: 20, color: AppColors.muted),
                        onPressed: () => setState(() => _endsOn = null),
                      ),
              ),
          ],
        ),
        if (_kind.canExpire)
          Padding(
            padding: const EdgeInsetsDirectional.only(top: AppSpacing.sm),
            child: Text(context.t('attachments.ends_help'), style: AppText.caption),
          ),
        const SectionGap(),
        Row(
          children: [
            for (final (index, origin)
                in FileOrigin.values.where(source?.origins.contains ?? (_) => false).indexed) ...[
              if (index > 0) const SizedBox(width: AppSpacing.sm),
              Expanded(
                child: ActionTile(
                  key: ValueKey('attachment-from-${origin.name}'),
                  primary: index == 0,
                  icon: switch (origin) {
                    FileOrigin.camera => LucideIcons.camera,
                    FileOrigin.gallery => LucideIcons.image,
                    FileOrigin.files => LucideIcons.folderOpen,
                  },
                  label: context.t('attachments.from.${origin.name}'),
                  onPressed: () => _pick(source!, origin),
                ),
              ),
            ],
          ],
        ),
        const SizedBox(height: AppSpacing.sm),
        // Large photos take a phone some seconds after the camera or the gallery is closed.
        Semantics(
          liveRegion: _picking,
          child: Text(
            _picking
                ? context.t('attachments.preparing')
                : context.t('attachments.accepted', {'max': maxAttachmentBytes ~/ 1048576}),
            style: AppText.caption,
          ),
        ),
        if (_error != null)
          Padding(
            padding: const EdgeInsetsDirectional.only(top: AppSpacing.md),
            child: Semantics(
              liveRegion: true,
              child: Text(
                attachmentFailureMessage(context.strings, _error),
                key: const Key('attachment-pick-error'),
                style: AppText.body.copyWith(color: AppColors.danger),
              ),
            ),
          ),
      ],
    );
  }
}

/// The files of a record that does not exist yet: a new transaction with its receipt. The form keeps [files] in its own
/// state and sends them with `uploadChosenFiles` once the record has an id. Shows nothing when the member may not add
/// files or the phone cannot pick them.
///
/// The phone's copies of [files] are deleted with this field, so it stays on the form until `uploadChosenFiles` is done.
class AttachmentFilesField extends ConsumerStatefulWidget {
  const AttachmentFilesField({
    super.key,
    required this.files,
    required this.onChanged,
    this.kind = AttachmentKind.receipt,
  });

  final List<ChosenFile> files;
  final ValueChanged<List<ChosenFile>> onChanged;

  /// What a new file is until the person says otherwise.
  final AttachmentKind kind;

  @override
  ConsumerState<AttachmentFilesField> createState() => _AttachmentFilesFieldState();
}

class _AttachmentFilesFieldState extends ConsumerState<AttachmentFilesField> with AutomaticKeepAliveClientMixin {
  /// Picked, but surely not taken by the API. They are shown with the reason and never reach the form.
  final _refused = <ChosenFile>[];

  /// A list drops the rows that are scrolled away, and the files would be deleted while the form still has them.
  @override
  bool get wantKeepAlive => true;

  @override
  void dispose() {
    widget.files.discard();
    super.dispose();
  }

  Future<void> _add() async {
    final chosen = await chooseFiles(context, kind: widget.kind);
    if (chosen == null) return;
    if (!mounted) return chosen.discard();
    final refused = chosen.where((f) => f.problem != null).toList()..discard();
    setState(() => _refused.addAll(refused));
    final good = chosen.where((f) => f.problem == null).toList();
    if (good.isNotEmpty) widget.onChanged([...widget.files, ...good]);
  }

  void _remove(ChosenFile file) {
    file.file.discard();
    widget.onChanged([...widget.files.where((f) => f != file)]);
  }

  @override
  Widget build(BuildContext context) {
    super.build(context);
    // The record will be made in the other workspace: what was picked for this one does not go there.
    ref.listen(currentWorkspaceIdProvider, (_, _) {
      setState(_refused.clear);
      if (widget.files.isEmpty) return;
      widget.files.discard();
      widget.onChanged(const []);
    });
    if (!ref.watch(canPickFilesProvider)) return const SizedBox.shrink();
    return Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      mainAxisSize: MainAxisSize.min,
      children: [
        SectionTitle(title: context.t('attachments.title')),
        const SizedBox(height: AppSpacing.sm),
        if (widget.files.isNotEmpty || _refused.isNotEmpty) ...[
          AppListCard(
            children: [
              for (final file in widget.files) ChosenFileRow.waiting(context, file, onRemove: () => _remove(file)),
              for (final file in _refused)
                ChosenFileRow.waiting(context, file, onRemove: () => setState(() => _refused.remove(file))),
            ],
          ),
          const SizedBox(height: AppSpacing.sm),
        ],
        Text(context.t('attachments.after_saving'), style: AppText.caption),
        const SizedBox(height: AppSpacing.sm),
        AppButton(
          key: const Key('attachment-add'),
          label: context.t('attachments.add'),
          kind: AppButtonKind.secondary,
          icon: LucideIcons.paperclip,
          onPressed: _add,
        ),
      ],
    );
  }
}
