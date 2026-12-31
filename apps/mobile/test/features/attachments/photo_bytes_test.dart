import 'dart:convert';
import 'dart:typed_data';
import 'dart:ui' as ui;

import 'package:flutter_test/flutter_test.dart';
import 'package:malyaty/features/attachments/data/photo_bytes.dart';

import 'support.dart';

void main() {
  String text(Uint8List bytes) => latin1.decode(bytes);

  test('the ending follows the content', () {
    Uint8List bytes(String letters) => latin1.encode(letters);
    expect(pictureEnding(photoWithPlace), 'jpg');
    expect(pictureEnding(pngBytes), 'png');
    expect(pictureEnding(bytes('GIF89a')), 'gif');
    expect(pictureEnding(bytes('RIFF1234WEBPVP8 ')), 'webp');
    expect(pictureEnding(bytes('\x00\x00\x00\x18ftypheic')), 'heic');
    expect(pictureEnding(bytes('\x00\x00\x00\x18ftypmif1')), 'heif');
    expect(pictureEnding(bytes('%PDF-1.7')), isNull);
    expect(pictureEnding(Uint8List(0)), isNull);
  });

  test('the place, the phone and comments go; the colours and which way is up stay', () async {
    expect(text(photoWithPlace), allOf(contains('SecretPlace'), contains('SecretModel'), contains('SecretComment')));
    final clean = withoutPhotoDetails(photoWithPlace);
    expect(text(clean), isNot(contains('Secret')));
    expect(text(clean), contains('ICC_PROFILE'));

    Future<(int, int, List<int>)> shown(Uint8List bytes) async {
      final image = (await (await ui.instantiateImageCodec(bytes)).getNextFrame()).image;
      return (image.width, image.height, (await image.toByteData())!.buffer.asUint8List());
    }

    final (width, height, pixels) = await shown(clean);
    expect((width, height), (8, 16), reason: 'stored lying down, shown standing');
    final (_, _, before) = await shown(photoWithPlace);
    expect(pixels, before);
  });

  test('cleaning twice changes nothing more', () {
    final clean = withoutPhotoDetails(photoWithPlace);
    expect(withoutPhotoDetails(clean), clean);
  });

  test('what is no whole JPEG comes back as it is', () {
    expect(withoutPhotoDetails(pngBytes), same(pngBytes));
    for (var length = 0; length < 700; length++) {
      final cut = Uint8List.sublistView(photoWithPlace, 0, length);
      expect(() => withoutPhotoDetails(cut), returnsNormally, reason: '$length bytes');
    }
    final cut = Uint8List.sublistView(photoWithPlace, 0, 40);
    expect(withoutPhotoDetails(cut), same(cut));
  });
}
