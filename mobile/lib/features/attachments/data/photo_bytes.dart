import 'dart:typed_data';

/// The ending that belongs to the content of a picture, or null when it is none of these. A phone that makes a picture
/// smaller keeps its old name: a JPEG can be called `x.heic`.
String? pictureEnding(Uint8List bytes) {
  bool at(int offset, String letters) =>
      bytes.length >= offset + letters.length &&
      letters.codeUnits.indexed.every((letter) => bytes[offset + letter.$1] == letter.$2);
  if (bytes.length >= 3 && bytes[0] == 0xFF && bytes[1] == 0xD8 && bytes[2] == 0xFF) return 'jpg';
  if (at(1, 'PNG')) return 'png';
  if (at(0, 'GIF8')) return 'gif';
  if (at(0, 'RIFF') && at(8, 'WEBP')) return 'webp';
  if (at(4, 'ftyp')) {
    if (at(8, 'heic') || at(8, 'heix')) return 'heic';
    if (at(8, 'mif1') || at(8, 'heif')) return 'heif';
  }
  return null;
}

/// [jpeg] without what a camera writes beside the picture: where it was taken, the phone's model and serial number, the
/// owner's name. Which way is up and the colours stay. Nothing of the picture itself is touched. Bytes that do not read
/// as a JPEG come back as they are.
Uint8List withoutPhotoDetails(Uint8List jpeg) {
  if (pictureEnding(jpeg) != 'jpg') return jpeg;
  final kept = <Uint8List>[];
  var orientation = 1;
  var at = 2;
  while (true) {
    if (at + 4 > jpeg.length || jpeg[at] != 0xFF) return jpeg;
    final marker = jpeg[at + 1];
    if (marker == 0xFF) {
      // Filling between two segments.
      at++;
      continue;
    }
    // The picture itself starts.
    if (marker == 0xDA) break;
    final end = at + 2 + (jpeg[at + 2] << 8 | jpeg[at + 3]);
    if (end < at + 4 || end > jpeg.length) return jpeg;
    final segment = Uint8List.sublistView(jpeg, at, end);
    if (marker == 0xE1) orientation = _orientation(segment) ?? orientation;
    if (_belongsToThePicture(marker, segment)) kept.add(segment);
    at = end;
  }
  final out = BytesBuilder(copy: false)..add(const [0xFF, 0xD8]);
  if (orientation != 1) out.add(_orientationSegment(orientation));
  kept.forEach(out.add);
  out.add(Uint8List.sublistView(jpeg, at));
  return out.takeBytes();
}

/// Every segment but the comment (FE) and the application's own ones (E0 to EF). Of those only JFIF (E0), the colour
/// profile (E2) and Adobe's note on how the colours are stored (EE) change how the picture looks.
bool _belongsToThePicture(int marker, Uint8List segment) => switch (marker) {
  0xE0 || 0xEE => true,
  0xE2 => _startsWith(segment, 4, 'ICC_PROFILE'),
  0xFE => false,
  _ => marker < 0xE0 || marker > 0xEF,
};

bool _startsWith(Uint8List segment, int offset, String letters) =>
    segment.length >= offset + letters.length &&
    String.fromCharCodes(segment, offset, offset + letters.length) == letters;

/// The orientation (1 to 8) an Exif segment names: tag 0x0112 of its first directory.
int? _orientation(Uint8List segment) {
  if (!_startsWith(segment, 4, 'Exif\u0000\u0000')) return null;
  final tiff = ByteData.sublistView(segment, 10);
  if (tiff.lengthInBytes < 8) return null;
  final endian = tiff.getUint8(0) == 0x49 ? Endian.little : Endian.big;
  final directory = tiff.getUint32(4, endian);
  if (directory + 2 > tiff.lengthInBytes) return null;
  final count = tiff.getUint16(directory, endian);
  for (var i = 0; i < count; i++) {
    final entry = directory + 2 + i * 12;
    if (entry + 12 > tiff.lengthInBytes) return null;
    if (tiff.getUint16(entry, endian) != 0x0112) continue;
    final value = tiff.getUint16(entry + 8, endian);
    return value >= 1 && value <= 8 ? value : null;
  }
  return null;
}

/// An Exif segment that says nothing but [orientation].
Uint8List _orientationSegment(int orientation) => Uint8List.fromList([
  0xFF, 0xE1, 0x00, 0x22, // the segment and its length
  0x45, 0x78, 0x69, 0x66, 0x00, 0x00, // Exif
  0x4D, 0x4D, 0x00, 0x2A, 0x00, 0x00, 0x00, 0x08, // big endian, the directory follows
  0x00, 0x01, // one entry: the tag, a short, one of them, its value
  0x01, 0x12, 0x00, 0x03, 0x00, 0x00, 0x00, 0x01, 0x00, orientation, 0x00, 0x00,
  0x00, 0x00, 0x00, 0x00, // no other directory
]);
