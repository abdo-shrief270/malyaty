import 'dart:typed_data';
import 'dart:ui' as ui;

import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../core/api/api_client.dart' show UploadFile;
import '../../attachments/attachments_feature.dart' show PhoneFile;

/// What the API takes: a PNG or a JPEG of at most 1 MB and 2000 pixels a side.
const maxLogoBytes = 1024 * 1024;
const maxLogoSide = 2000;

/// The phone cannot read the picture, or it stays too large.
class UnusableLogo implements Exception {
  const UnusableLogo();
}

bool _startsWith(Uint8List bytes, List<int> mark) =>
    bytes.length > mark.length && Iterable<int>.generate(mark.length).every((at) => bytes[at] == mark[at]);

/// Whether [bytes] are a PNG or a JPEG, whatever the file is called.
bool isPngOrJpeg(Uint8List bytes) =>
    _startsWith(bytes, const [0x89, 0x50, 0x4E, 0x47]) || _startsWith(bytes, const [0xFF, 0xD8, 0xFF]);

/// Makes [file] a logo the API takes. A picture that fits goes as it is. A photo of the phone is far too large, or a HEIC:
/// it becomes a smaller PNG. A copy the phone made may still show where it was taken, and this one does not.
Future<UploadFile> logoOf(PhoneFile file) => file.use(() async {
  final bytes = await file.upload.read();
  try {
    final buffer = await ui.ImmutableBuffer.fromUint8List(bytes);
    final picture = await ui.ImageDescriptor.encoded(buffer);
    final (width, height) = (picture.width, picture.height);
    picture.dispose();
    buffer.dispose();
    final longest = width > height ? width : height;
    if (longest <= maxLogoSide && bytes.length <= maxLogoBytes && isPngOrJpeg(bytes)) return file.upload;
    for (final side in const [1000, 700, 500, 350]) {
      final smaller = await _png(bytes, longest < side ? longest : side, isWide: width > height);
      if (smaller.length <= maxLogoBytes) return UploadFile.bytes(smaller, name: 'logo.png');
    }
  } on Exception {
    // Damaged, or a kind of picture this phone does not know.
  }
  throw const UnusableLogo();
});

Future<Uint8List> _png(Uint8List bytes, int side, {required bool isWide}) async {
  final codec = await ui.instantiateImageCodec(
    bytes,
    targetWidth: isWide ? side : null,
    targetHeight: isWide ? null : side,
  );
  final image = (await codec.getNextFrame()).image;
  codec.dispose();
  try {
    final data = await image.toByteData(format: ui.ImageByteFormat.png);
    return data?.buffer.asUint8List() ?? (throw const UnusableLogo());
  } finally {
    image.dispose();
  }
}

/// [logoOf], for a test to replace: reading a picture needs the engine.
final logoMakerProvider = Provider<Future<UploadFile> Function(PhoneFile file)>((ref) => logoOf);
