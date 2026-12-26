import 'dart:typed_data';

import 'package:open_filex/open_filex.dart';

import '../../../core/api/api_failure.dart';
import '../domain/phone_files.dart';
import 'file_copies.dart';

/// Hands a file to another app (`open_filex`): Android starts the app that is chosen for the type, an iPhone shows its
/// own preview with a button to pass the file on. The app needs no permission for that: the file lies in its own cache
/// folder, and only the app that opens it may read it.
class PhoneAttachmentOpener implements AttachmentOpener {
  const PhoneAttachmentOpener(this._copies, {this._start = OpenFilex.open});

  final FileCopies _copies;
  final Future<OpenResult> Function(String path, {String? type}) _start;

  @override
  Future<bool> open(Uint8List bytes, {required String name, required String mime}) async {
    try {
      final file = await _copies.writeOpened(bytes, name: name, mime: mime);
      try {
        final result = await _start(file.path, type: mime);
        if (result.type == ResultType.done) return true;
        await _copies.delete(file);
        if (result.type == ResultType.noAppToOpen) return false;
      } on Object {
        await _copies.delete(file);
        rethrow;
      }
    } on Object {
      // Below: whatever it was, the person can only try again.
    }
    throw const FileFailure();
  }
}
