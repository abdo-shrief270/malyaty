import 'dart:async';
import 'dart:collection';
import 'dart:typed_data';
import 'dart:ui' as ui;

import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../core/api/api_failure.dart';
import '../../../core/session/session_providers.dart';
import '../data/attachments_api.dart';
import '../domain/attachment.dart';
import '../domain/phone_files.dart';

/// Picks files on the phone. Null until a package for it is chosen: nothing offers to add a file then.
final attachmentSourceProvider = Provider<AttachmentSource?>((ref) => null);

/// Opens a PDF or an office file in another app. Null until a package for it is chosen: such files are listed, and a
/// sentence says that they open on the web.
final attachmentOpenerProvider = Provider<AttachmentOpener?>((ref) => null);

/// Whether the member may add files at all and the phone can pick them. The record decides the rest. Somebody who may
/// add but not see files is offered nothing: they could not tell what arrived.
final canPickFilesProvider = Provider<bool>(
  (ref) =>
      ref.watch(canProvider('attachments.view')) &&
      ref.watch(canProvider('attachments.create')) &&
      (ref.watch(attachmentSourceProvider)?.origins.isNotEmpty ?? false),
);

/// The writes on attachments. The state counts them: a list of records that shows something about their files listens to
/// it to load again.
class AttachmentChanges extends Notifier<int> {
  @override
  int build() => 0;

  Future<Attachment> add(String recordType, String recordId, ChosenFile file) =>
      _write((api) => api.upload(recordType, recordId, file));

  Future<void> delete(String id) => _write((api) => api.delete(id));

  Future<T> _write<T>(Future<T> Function(AttachmentsApi api) send) async {
    try {
      final answer = await send(ref.read(attachmentsApiProvider));
      if (ref.mounted) state++;
      return answer;
    } on ApiFailure catch (failure) {
      // It may have been done all the same, or somebody else did it.
      final unknown = failure is NetworkFailure || failure is ServerFailure || failure is NotFoundFailure;
      if (unknown && ref.mounted) state++;
      rethrow;
    }
  }
}

final attachmentChangesProvider = NotifierProvider<AttachmentChanges, int>(AttachmentChanges.new);

/// The phone cannot show this picture: a HEIC on some Android phones, or a damaged file.
class UnreadableImage implements Exception {
  const UnreadableImage();
}

/// The longest side of a thumbnail and of a picture on the whole screen, in pixels. A phone's photo has up to 50 million
/// pixels, 200 MB in memory: it is made smaller while it is read. The larger size keeps the small print of a receipt
/// readable.
const thumbnailSide = 160;
const fullImageSide = 2600;

/// A picture above this size gets no thumbnail: the API has no small version, so it would cost its whole size in mobile
/// data. It loads when somebody opens it.
const maxThumbnailBytes = 5 * 1024 * 1024;

typedef ImageRequest = ({String id, int side});

/// The picture of an attachment, read into memory at [ImageRequest.side]. The file's own bytes are dropped as soon as it
/// is read, and the picture when nobody shows it any more, or when the user or the workspace changes.
final attachmentImageProvider = FutureProvider.autoDispose.family<ui.Image, ImageRequest>((ref, request) async {
  ref.watch(currentWorkspaceIdProvider);
  ref.watch(currentUserProvider.select((user) => user?.id));
  ui.Image? image;
  ref.onDispose(() => image?.dispose());

  final api = ref.read(attachmentsApiProvider);
  Future<Uint8List> load() => api.content(request.id);
  final bytes = request.side > thumbnailSide
      ? await load()
      : await ref.read(_thumbnailSlotsProvider).run(() => ref.mounted ? load() : Future.value(Uint8List(0)));
  if (!ref.mounted) throw const UnreadableImage();
  final read = await _read(bytes, request.side);
  if (!ref.mounted) {
    read.dispose();
    throw const UnreadableImage();
  }
  return image = read;
});

Future<ui.Image> _read(Uint8List bytes, int side) async {
  try {
    final buffer = await ui.ImmutableBuffer.fromUint8List(bytes);
    final codec = await ui.instantiateImageCodecWithSize(
      buffer,
      getTargetSize: (width, height) {
        if (width <= side && height <= side) return const ui.TargetImageSize();
        // Only one side is named: the other one follows.
        return width > height ? ui.TargetImageSize(width: side) : ui.TargetImageSize(height: side);
      },
    );
    try {
      return (await codec.getNextFrame()).image;
    } finally {
      codec.dispose();
    }
  } on Object {
    throw const UnreadableImage();
  }
}

/// Lets two thumbnails load at a time, so ten photos do not hold back the rest of the app.
class _Slots {
  int _free = 2;
  final _waiting = Queue<Completer<void>>();

  Future<T> run<T>(Future<T> Function() job) async {
    if (_free > 0) {
      _free--;
    } else {
      final turn = Completer<void>();
      _waiting.add(turn);
      await turn.future;
    }
    try {
      return await job();
    } finally {
      _waiting.isEmpty ? _free++ : _waiting.removeFirst().complete();
    }
  }
}

final _thumbnailSlotsProvider = Provider<_Slots>((ref) => _Slots());
