import 'dart:async';
import 'dart:io';

import 'package:file_selector/file_selector.dart';
import 'package:flutter/foundation.dart';
import 'package:flutter/services.dart';
import 'package:image_picker/image_picker.dart';
import 'package:image_picker_android/image_picker_android.dart';
import 'package:image_picker_platform_interface/image_picker_platform_interface.dart';

import '../../../core/api/api_client.dart';
import '../domain/phone_files.dart';
import 'file_copies.dart';
import 'file_names.dart';
import 'photo_bytes.dart';

/// The phone's camera, photos and file browser (`image_picker`, `file_selector`).
///
/// It asks for as little as it can: photos come from the system's own picker, which hands over the chosen ones without
/// a permission, and only the iPhone's camera asks. Photos are made smaller and lose what the camera wrote beside the
/// picture, the place above all; files from the file browser are sent as they are.
class PhoneAttachmentSource implements AttachmentSource {
  PhoneAttachmentSource(this._copies, {this._now = DateTime.now}) {
    // Android's photo picker instead of the older chooser, also before Android 16. Where a phone has none, the file
    // browser opens with pictures alone.
    final platform = ImagePickerPlatform.instance;
    if (platform is ImagePickerAndroid) platform.useAndroidPhotoPicker = true;
    unawaited(_prepare());
  }

  final FileCopies _copies;
  final DateTime Function() _now;
  final _images = ImagePicker();
  int _picking = 0;
  Future<void>? _prepared;

  /// The longest side of a photo, in pixels, and its JPEG quality: the small print of a receipt stays readable, and a
  /// photo has around 1 MB.
  static const photoSide = 2400.0;
  static const photoQuality = 85;

  /// The API takes 30 files a minute.
  static const maxPhotos = 20;

  /// What the file browser offers: the types of packages/contracts/openapi/attachments.yaml. Android goes by the MIME types and
  /// iPhones by the identifiers. Many Android phones know a CSV by the second name.
  static final acceptedTypes = XTypeGroup(
    mimeTypes: [...endingsOfTypes.keys, 'text/comma-separated-values'],
    extensions: [for (final endings in endingsOfTypes.values) ...endings],
    uniformTypeIdentifiers: const [
      'public.jpeg',
      'public.png',
      'org.webmproject.webp',
      'public.heic',
      'public.heif',
      'com.adobe.pdf',
      'org.openxmlformats.wordprocessingml.document',
      'org.openxmlformats.spreadsheetml.sheet',
      'public.comma-separated-values-text',
      'public.plain-text',
    ],
  );

  /// The phone, or its owner's rules for it, refused the camera or the photos.
  static const _refusals = {
    'camera_access_denied',
    'camera_access_restricted',
    'photo_access_denied',
    'photo_access_restricted',
  };

  @override
  Set<FileOrigin> get origins => const {FileOrigin.camera, FileOrigin.gallery, FileOrigin.files};

  Future<void> _prepare() => _prepared ??= _forgetLostPhotos().then((_) => _copies.ready());

  /// Android may end the app while the camera is in front of it, and hands the photo over at the next start. The record
  /// it was for is not on the screen any more, and nobody can tell which one it was: the photo is not attached to
  /// anything and not offered again. This makes the package forget it; the clean-up deletes the file.
  Future<void> _forgetLostPhotos() async {
    if (defaultTargetPlatform != TargetPlatform.android) return;
    try {
      await _images.retrieveLostData();
    } on Object {
      // Nothing to forget.
    }
  }

  @override
  Future<List<PhoneFile>> pick(FileOrigin origin) async {
    await _prepare();
    final kept = <PhoneFile>[];
    _picking++;
    try {
      final picked = await switch (origin) {
        FileOrigin.camera => _photograph(),
        FileOrigin.gallery => _images.pickMultiImage(
          maxWidth: photoSide,
          maxHeight: photoSide,
          imageQuality: photoQuality,
          limit: maxPhotos,
          requestFullMetadata: false,
        ),
        FileOrigin.files => openFiles(acceptedTypeGroups: [acceptedTypes]),
      };
      final names = <String>{};
      // A set: two photos of one name share one smaller copy on Android, and it would be sent twice.
      for (final path in {for (final file in picked) file.path}) {
        final file = await _keep(File(path), origin, names);
        names.add(file.name);
        kept.add(file);
      }
      return kept;
    } on Object catch (error) {
      for (final file in kept) {
        file.discard();
      }
      throw AttachmentSourceFailure(denied: error is PlatformException && _refusals.contains(error.code));
    } finally {
      if (--_picking == 0) await _copies.deletePackageCopies();
    }
  }

  Future<List<XFile>> _photograph() async {
    final photo = await _images.pickImage(
      source: ImageSource.camera,
      maxWidth: photoSide,
      maxHeight: photoSide,
      imageQuality: photoQuality,
      // The photo library would be asked for otherwise.
      requestFullMetadata: false,
    );
    return [?photo];
  }

  /// Takes [picked] out of the package's folder into the app's own. Two picks of one document would share one copy.
  Future<PhoneFile> _keep(File picked, FileOrigin origin, Set<String> names) async {
    final copy = await _copies.newPicked();
    try {
      var name = picked.path.split('/').last;
      if (origin == FileOrigin.files) {
        await _move(picked, copy);
      } else {
        final bytes = await picked.readAsBytes();
        name = photoName(name, ending: pictureEnding(bytes), now: _now(), fromCamera: origin == FileOrigin.camera);
        await copy.writeAsBytes(withoutPhotoDetails(bytes), flush: true);
        await picked.delete();
      }
      name = freeName(name, names);
      return PhoneFile(
        name: name,
        size: await copy.length(),
        upload: UploadFile.path(copy.path, name: name),
        delete: () => _copies.delete(copy),
      );
    } on Object {
      await _copies.delete(copy);
      rethrow;
    }
  }

  static Future<void> _move(File from, File to) async {
    try {
      await from.rename(to.path);
    } on FileSystemException {
      // Another disk.
      await from.copy(to.path);
      await from.delete();
    }
  }
}
