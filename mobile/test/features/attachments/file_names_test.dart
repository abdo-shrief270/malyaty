import 'dart:convert';

import 'package:flutter_test/flutter_test.dart';
import 'package:malyaty/features/attachments/data/file_names.dart';

const _pdf = 'application/pdf';

void main() {
  group('a file for another app is called', () {
    for (final (name, mime, expected) in [
      ('عقد الإيجار 2026.pdf', _pdf, 'عقد الإيجار 2026.pdf'),
      ('Report.PDF', _pdf, 'Report.pdf'),
      ('../../databases/app.db', _pdf, 'app.db.pdf'),
      (r'..\..\x.pdf', _pdf, 'x.pdf'),
      ('/etc/passwd', 'text/plain', 'passwd.txt'),
      ('..', _pdf, 'file.pdf'),
      ('.', _pdf, 'file.pdf'),
      ('', _pdf, 'file.pdf'),
      ('folder/', _pdf, 'file.pdf'),
      ('.pdf', _pdf, 'file.pdf'),
      ('.hidden.pdf', _pdf, 'hidden.pdf'),
      ('a\u0000b\nc.pdf', _pdf, 'abc.pdf'),
      ('invoice\u202Efdp.exe', _pdf, 'invoicefdp.exe.pdf'),
      ('a:b*c?.csv', 'text/csv', 'a_b_c_.csv'),
      ('setup.apk', _pdf, 'setup.apk.pdf'),
      ('plan.v2', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'plan.v2.docx'),
      ('no type', 'application/x-new', 'no type'),
    ]) {
      test('$expected for ${jsonEncode(name)}', () => expect(safeFileName(name, mime), expected));
    }

    test('something a file system takes, however long the name is', () {
      final name = safeFileName('${'ملف' * 200}👩‍👩‍👧.pdf', _pdf);
      expect(utf8.encode(name).length, lessThanOrEqualTo(255));
      expect(name, endsWith('ملف.pdf'));
    });
  });

  group('a photo is called', () {
    final now = DateTime(2026, 2, 3, 4, 5, 6);
    String name(String picked, {String? ending = 'jpg', bool camera = false}) =>
        photoName(picked, ending: ending, now: now, fromCamera: camera);

    test('after the moment when the phone gives it no name', () {
      for (final picked in [
        'image_picker_1B2C.jpg',
        'image_picker.jpg',
        '1000012345.jpg',
        'scaled_1000012345.jpg',
        'scaled_0f8fad5b-d9cb-469f-a165-70867728950e123.jpg',
        '.jpg',
      ]) {
        expect(name(picked), '2026-02-03_04-05-06.jpg', reason: picked);
      }
      expect(name('scaled_IMG_2026.jpg', camera: true), '2026-02-03_04-05-06.jpg', reason: 'always, from the camera');
    });

    test('what it was called, with the ending of its content', () {
      expect(name('scaled_IMG-20261220-WA0001.jpg'), 'IMG-20261220-WA0001.jpg');
      expect(name('scaled_إيصال.heic'), 'إيصال.jpg', reason: 'Android made a JPEG of it');
      expect(name('receipt.jpeg'), 'receipt.jpeg');
      expect(name('receipt.bin', ending: null), 'receipt.bin');
    });
  });

  test('two files of one name get two names', () {
    expect(freeName('a.jpg', {}), 'a.jpg');
    expect(freeName('a.jpg', {'a.jpg', 'a-2.jpg'}), 'a-3.jpg');
    expect(freeName('a', {'a'}), 'a-2');
  });
}
