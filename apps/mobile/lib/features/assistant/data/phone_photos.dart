import 'package:flutter/services.dart';
import 'package:image_picker/image_picker.dart';

import '../../attachments/attachments_feature.dart' show pictureEnding, withoutPhotoDetails;
import '../domain/chat_photo.dart';

/// One photo of the phone's camera or gallery (`image_picker`), made smaller by it. It is held in memory alone: the copies
/// the package leaves in the cache folder are deleted at once ([_deleteCopies]).
class PhonePhotos implements ChatPhotos {
  PhonePhotos({required this._prepare, required this._deleteCopies});

  /// Completes when the clean-up of an earlier run is over: it would take the new photo with it.
  final Future<void> Function() _prepare;
  final Future<void> Function() _deleteCopies;

  static const _quality = 85;

  /// The phone, or its owner's rules for it, refused the camera or the photos.
  static const _refusals = {
    'camera_access_denied',
    'camera_access_restricted',
    'photo_access_denied',
    'photo_access_restricted',
  };

  @override
  Future<ChatPhoto?> pick(PhotoOrigin origin) async {
    await _prepare();
    try {
      final picked = await ImagePicker().pickImage(
        source: origin == PhotoOrigin.camera ? ImageSource.camera : ImageSource.gallery,
        maxWidth: ChatPhoto.side,
        maxHeight: ChatPhoto.side,
        imageQuality: _quality,
        // The photo library would be asked for otherwise.
        requestFullMetadata: false,
      );
      if (picked == null) return null;
      final bytes = await picked.readAsBytes();
      final isTaken = const {'jpg', 'png', 'webp'}.contains(pictureEnding(bytes));
      if (!isTaken || bytes.length > ChatPhoto.maxBytes) throw const PhotoFailure(PhotoProblem.unreadable);
      return ChatPhoto(withoutPhotoDetails(bytes));
    } on PhotoFailure {
      rethrow;
    } on Exception catch (error) {
      final isRefused = error is PlatformException && _refusals.contains(error.code);
      throw PhotoFailure(isRefused ? PhotoProblem.refused : PhotoProblem.unreadable);
    } finally {
      await _deleteCopies();
    }
  }
}
