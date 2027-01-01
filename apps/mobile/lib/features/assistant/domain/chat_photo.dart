import 'dart:typed_data';

/// A photo for Claude: small enough to send, without the place it was taken at.
class ChatPhoto {
  const ChatPhoto(this.bytes);

  final Uint8List bytes;

  /// The API takes 5 MB.
  static const maxBytes = 5 * 1024 * 1024;

  /// The longest side, in pixels: the small print of a receipt stays readable.
  static const side = 2000.0;
}

enum PhotoOrigin { camera, gallery }

/// Why there is no photo.
enum PhotoProblem {
  /// The phone does not let the app use its camera or its photos.
  refused,

  /// It is no picture that Claude can read, or it could not be made smaller.
  unreadable,
}

class PhotoFailure implements Exception {
  const PhotoFailure(this.problem);

  final PhotoProblem problem;
}

/// The phone's camera and photos. That needs native code, so it stands behind this interface: `chatPhotosProvider` holds
/// the one the app uses, and without one no camera button is shown.
abstract interface class ChatPhotos {
  /// Null when the person went back. Throws a [PhotoFailure].
  Future<ChatPhoto?> pick(PhotoOrigin origin);
}
