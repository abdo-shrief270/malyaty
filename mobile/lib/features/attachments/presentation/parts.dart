import 'dart:ui' as ui;

import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:lucide_icons_flutter/lucide_icons.dart';
import 'package:material_ui/material_ui.dart';

import '../../../app/app_strings.dart';
import '../../../core/api/api_failure.dart';
import '../../../core/session/session_providers.dart';
import '../../../core/widgets/widgets.dart';
import '../domain/attachment.dart';
import '../domain/phone_files.dart';
import 'attachments_providers.dart';
import 'upload_queue.dart';

const _side = AppSpacing.touchPrimary;

/// `820 KB` or `1.2 MB`. Whole numbers only: the tenth is counted, not rounded from a fraction.
String fileSize(AppStrings strings, int bytes) {
  if (bytes < 1024 * 1024) {
    return strings.t('attachments.size_kb', {'count': bytes < 1024 ? 1 : (bytes + 512) ~/ 1024});
  }
  final tenths = (bytes * 10 + 524288) ~/ 1048576;
  final count = tenths % 10 == 0 ? '${tenths ~/ 10}' : '${tenths ~/ 10}.${tenths % 10}';
  return strings.t('attachments.size_mb', {'count': count});
}

/// The sentence for a failure around a file, in the feature's own words where the shell's say too little.
String attachmentFailureMessage(AppStrings strings, Object? error) => switch (error) {
  // The message of the field says what is wrong with the file; the one over the form only "check what you entered".
  ValidationFailure(:final fields) when fields.isNotEmpty =>
    fields.values.first.firstOrNull ?? failureMessage(strings, error),
  QuotaExceededFailure(metric: 'storage_bytes') => strings.t('attachments.error.storage_full'),
  RateLimitedFailure(:final retryAfterSeconds?) => strings.t('attachments.error.too_many_seconds', {
    'seconds': retryAfterSeconds,
  }),
  RateLimitedFailure() => strings.t('attachments.error.too_many'),
  ServerFailure(status: 413) => _problem(strings, FileProblem.tooLarge),
  ServerFailure(code: 'service_unavailable') => strings.t('attachments.error.not_stored'),
  AttachmentSourceFailure(:final denied) => strings.t(
    denied ? 'attachments.error.not_allowed' : 'attachments.error.no_pick',
  ),
  _ => failureMessage(strings, error ?? const FileFailure()),
};

String _problem(AppStrings strings, FileProblem problem) => switch (problem) {
  FileProblem.empty => strings.t('attachments.error.empty'),
  FileProblem.tooLarge => strings.t('attachments.error.too_large', {'max': maxAttachmentBytes ~/ 1048576}),
  FileProblem.type => strings.t('attachments.error.type'),
};

/// The icon of a file nobody can see into, on the same square as a thumbnail.
class FileIcon extends StatelessWidget {
  const FileIcon(this.look, {super.key});

  final FileLook look;

  @override
  Widget build(BuildContext context) => _Square(
    child: Icon(switch (look) {
      FileLook.image => LucideIcons.image,
      FileLook.pdf || FileLook.word || FileLook.text => LucideIcons.fileText,
      FileLook.excel || FileLook.csv => LucideIcons.fileSpreadsheet,
      FileLook.other => LucideIcons.file,
    }, color: AppColors.primaryStrong),
  );
}

/// The small picture of an image. Until it is there, and when it does not come, the icon of an image stands in: the row
/// opens the file all the same.
class Thumbnail extends ConsumerWidget {
  const Thumbnail(this.attachment, {super.key});

  final Attachment attachment;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    if (!attachment.isCommonImage || attachment.size > maxThumbnailBytes) return FileIcon(attachment.look);
    final loaded = ref.watch(attachmentImageProvider((id: attachment.id, side: thumbnailSide)));
    // While it loads again, the last picture is another workspace's and already let go of.
    final ui.Image? image = loaded.isLoading || loaded.hasError ? null : loaded.value;
    if (image == null) return FileIcon(attachment.look);
    return _Square(
      child: RawImage(
        key: ValueKey('thumbnail-${attachment.id}'),
        image: image,
        fit: BoxFit.cover,
        width: _side,
        height: _side,
      ),
    );
  }
}

class _Square extends StatelessWidget {
  const _Square({required this.child});

  final Widget child;

  @override
  Widget build(BuildContext context) => ExcludeSemantics(
    child: Container(
      width: _side,
      height: _side,
      alignment: Alignment.center,
      clipBehavior: Clip.antiAlias,
      decoration: BoxDecoration(color: AppColors.primarySoft, borderRadius: BorderRadius.circular(AppRadius.nav)),
      child: child,
    ),
  );
}

/// A file on the record: what it is, how large and since when, and the day a warranty or a contract ends.
class AttachmentRow extends ConsumerWidget {
  const AttachmentRow({super.key, required this.attachment, this.onOpen, this.onDelete, this.busy = false});

  final Attachment attachment;

  /// Null for a file this phone cannot show.
  final VoidCallback? onOpen;

  /// Null hides the button.
  final VoidCallback? onDelete;

  /// It is being opened or deleted.
  final bool busy;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final strings = context.strings;
    final ends = attachment.expiresOn;
    final now = ref.watch(clockProvider)().toLocal();
    final lastDay = ends == null ? null : DateTime.tryParse(ends);
    final ended = lastDay != null && lastDay.isBefore(DateTime(now.year, now.month, now.day));
    final name = shortFileName(attachment.name);
    return AppListRow(
      leading: Thumbnail(attachment),
      title: name,
      caption: [
        strings.t('attachments.kind.${attachment.kind.name}'),
        // A picture shows by itself that it is one.
        if (!attachment.isImage) strings.t('attachments.look.${attachment.look.name}'),
        fileSize(strings, attachment.size),
        if (attachment.createdAt case final added?) formatDay(strings, added.toLocal()),
      ].map(isolated).join(' · '),
      status: ends == null
          ? null
          : strings.t(ended ? 'attachments.ended_on' : 'attachments.ends_on', {'date': formatIsoDay(strings, ends)}),
      statusColor: ended ? AppColors.attention : AppColors.muted,
      onTap: busy ? null : onOpen,
      trailing: busy
          ? Semantics(
              label: strings.t('common.loading'),
              child: const Padding(
                padding: EdgeInsetsDirectional.all(AppSpacing.md),
                child: SizedBox.square(dimension: AppSpacing.icon, child: CircularProgressIndicator(strokeWidth: 2)),
              ),
            )
          : onDelete == null
          ? null
          : IconButton(
              key: ValueKey('attachment-delete-${attachment.id}'),
              onPressed: onDelete,
              tooltip: strings.t('attachments.delete_named', {'name': name}),
              constraints: const BoxConstraints.tightFor(width: AppSpacing.iconButton, height: AppSpacing.iconButton),
              icon: const Icon(LucideIcons.trash2, size: 20, color: AppColors.muted),
            ),
    );
  }
}

/// A file that is not on the record: chosen, on its way, or not taken. [status] stands under it, and the buttons under
/// that.
class ChosenFileRow extends StatelessWidget {
  const ChosenFileRow({
    super.key,
    required this.file,
    this.status,
    this.isError = false,
    this.busy = false,
    this.actions = const [],
  });

  /// One that waits for its record or was refused on the phone.
  ChosenFileRow.waiting(BuildContext context, this.file, {super.key, required VoidCallback onRemove})
    : status = file.problem == null ? null : _problem(context.strings, file.problem!),
      isError = file.problem != null,
      busy = false,
      actions = [(label: 'attachments.remove', onPressed: onRemove)];

  /// One on its way, with what the person can do about it.
  ChosenFileRow.uploading(BuildContext context, UploadItem item, UploadQueue queue, {super.key})
    : file = item.file,
      status = switch (item.status) {
        UploadStatus.waiting => context.t('attachments.waiting'),
        UploadStatus.sending => context.t('attachments.sending'),
        UploadStatus.checking => context.t('attachments.checking'),
        UploadStatus.unsure => context.t('attachments.unsure'),
        UploadStatus.unchecked => context.t('attachments.unchecked'),
        UploadStatus.refused =>
          item.problem == null
              ? attachmentFailureMessage(context.strings, item.error)
              : _problem(context.strings, item.problem!),
      },
      isError = !const {UploadStatus.waiting, UploadStatus.sending, UploadStatus.checking}.contains(item.status),
      busy = item.status == UploadStatus.sending || item.status == UploadStatus.checking,
      actions = [
        if (item.canRetry)
          (
            label: item.status == UploadStatus.unsure ? 'attachments.send_again' : 'common.try_again',
            onPressed: () => queue.retry(item),
          ),
        if (item.status == UploadStatus.unchecked) (label: 'attachments.load_list', onPressed: () => queue.check(item)),
        if (item.status != UploadStatus.sending && item.status != UploadStatus.checking)
          (label: 'attachments.remove', onPressed: () => queue.remove(item)),
      ];

  final ChosenFile file;
  final String? status;
  final bool isError;
  final bool busy;

  /// The key of a string and what it does.
  final List<({String label, VoidCallback onPressed})> actions;

  @override
  Widget build(BuildContext context) {
    final strings = context.strings;
    final name = shortFileName(file.file.name);
    final ends = file.kind.canExpire ? file.expiresOn : null;
    return Column(
      crossAxisAlignment: CrossAxisAlignment.start,
      children: [
        Semantics(
          liveRegion: true,
          child: AppListRow(
            leading: busy
                ? const _Square(
                    child: SizedBox.square(
                      dimension: AppSpacing.icon,
                      child: CircularProgressIndicator(strokeWidth: 2),
                    ),
                  )
                : FileIcon(FileLook.ofName(file.file.name)),
            title: name,
            caption: [
              strings.t('attachments.kind.${file.kind.name}'),
              fileSize(strings, file.file.size),
              if (ends != null) strings.t('attachments.ends_on', {'date': formatIsoDay(strings, ends)}),
            ].map(isolated).join(' · '),
            status: status,
            statusColor: isError ? AppColors.danger : AppColors.muted,
          ),
        ),
        if (actions.isNotEmpty)
          Padding(
            padding: const EdgeInsetsDirectional.only(start: AppSpacing.sm, end: AppSpacing.sm, bottom: AppSpacing.sm),
            child: Wrap(
              children: [
                for (final action in actions)
                  Semantics(
                    label: '${strings.t(action.label)}: $name',
                    button: true,
                    excludeSemantics: true,
                    onTap: action.onPressed,
                    child: TextButton(
                      key: ValueKey('${action.label}-${file.file.name}'),
                      onPressed: action.onPressed,
                      child: Text(strings.t(action.label)),
                    ),
                  ),
              ],
            ),
          ),
      ],
    );
  }
}
