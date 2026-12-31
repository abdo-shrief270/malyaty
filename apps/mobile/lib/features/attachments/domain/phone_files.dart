import 'dart:async';
import 'dart:typed_data';

import '../../../core/api/api_client.dart';
import 'attachment.dart';

/// Where a file on the phone comes from.
enum FileOrigin { camera, gallery, files }

/// A file somebody picked on the phone. The app has a copy of it, which whoever holds the file must [discard] when it
/// was sent, taken off the screen, or left behind.
class PhoneFile {
  PhoneFile({required this.name, required this.size, required this.upload, this._delete});

  final String name;

  /// Bytes.
  final int size;

  /// How it is sent. Prefer `UploadFile.path`: it is streamed from the phone and not held in memory. The form field is
  /// `file`.
  final UploadFile upload;

  /// Deletes the copy. Null when there is none.
  final Future<void> Function()? _delete;
  int _uses = 0;
  bool _discarded = false;
  bool _deleted = false;

  /// Runs [job], which reads the copy: a [discard] in the meantime waits for its end.
  Future<T> use<T>(Future<T> Function() job) async {
    _uses++;
    try {
      return await job();
    } finally {
      _uses--;
      _deleteIfDone();
    }
  }

  /// Nobody needs the file any more. It can be called more than once.
  void discard() {
    _discarded = true;
    _deleteIfDone();
  }

  void _deleteIfDone() {
    if (!_discarded || _uses > 0 || _deleted) return;
    _deleted = true;
    unawaited(_delete?.call());
  }
}

/// Picks files with the phone's own camera, gallery and file browser. That needs native code, so it stands behind this
/// interface: `attachmentSourceProvider` holds the one the app uses, and without one no "add" is shown.
///
/// A copy it has to make lies in the app's cache folder until [PhoneFile.discard].
abstract interface class AttachmentSource {
  /// What this phone offers. Only these are shown.
  Set<FileOrigin> get origins;

  /// Opens the camera, the gallery or the file browser. The gallery and the files may return several; an empty list
  /// means that the person went back. Throws [AttachmentSourceFailure].
  Future<List<PhoneFile>> pick(FileOrigin origin);
}

/// Why nothing could be picked.
class AttachmentSourceFailure implements Exception {
  const AttachmentSourceFailure({this.denied = false});

  /// The phone does not let the app use its camera or its photos.
  final bool denied;
}

/// Hands a file to another app of the phone (a PDF, a Word file). That needs native code too: see
/// `attachmentOpenerProvider`. Without one the app shows pictures only and says so.
///
/// It may have to write the file for the other app: into the app's cache folder, deleted some time later, and at once
/// when the user or the workspace changes.
abstract interface class AttachmentOpener {
  /// Returns false when no app on the phone opens such a file. Throws `FileFailure` when it could not be handed over.
  Future<bool> open(Uint8List bytes, {required String name, required String mime});
}

/// A picked file with what the person said about it: ready to be sent.
class ChosenFile {
  const ChosenFile({required this.file, required this.kind, this.expiresOn});

  final PhoneFile file;
  final AttachmentKind kind;

  /// `YYYY-MM-DD`, for a kind that can end.
  final String? expiresOn;

  FileProblem? get problem => problemOf(file.name, file.size);
}

extension DiscardFiles on Iterable<ChosenFile> {
  /// Deletes the copies of all of them, see [PhoneFile.discard].
  void discard() {
    for (final chosen in this) {
      chosen.file.discard();
    }
  }
}
