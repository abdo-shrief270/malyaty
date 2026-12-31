import 'dart:convert';

import 'package:flutter/widgets.dart' show StringCharacters;

/// The endings that belong to the types of packages/contracts/openapi/attachments.yaml, the usual one first.
const endingsOfTypes = {
  'image/jpeg': ['jpg', 'jpeg'],
  'image/png': ['png'],
  'image/webp': ['webp'],
  'image/heic': ['heic'],
  'image/heif': ['heif'],
  'application/pdf': ['pdf'],
  'application/vnd.openxmlformats-officedocument.wordprocessingml.document': ['docx'],
  'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet': ['xlsx'],
  'text/csv': ['csv'],
  'text/plain': ['txt'],
};

/// The part of [name] behind its last dot, in small letters. Empty without one.
String endingOf(String name) {
  final dot = name.lastIndexOf('.');
  return dot < 0 ? '' : name.substring(dot + 1).toLowerCase();
}

String _withoutEnding(String name) {
  final dot = name.lastIndexOf('.');
  return dot < 0 ? name : name.substring(0, dot);
}

/// What a file is called on this phone while another app reads it. [name] was typed by whoever uploaded the file: no
/// folder, no control or direction mark (they can make `exe.pdf` out of `fdp.exe`), no leading dot, not longer than a
/// file system takes, and always the ending of its real type, which is what the phone chooses the app by.
String safeFileName(String name, String mime) {
  final endings = endingsOfTypes[mime] ?? const <String>[];
  final last = name
      .split(RegExp(r'[/\\]'))
      .last
      .replaceAll(RegExp('[\u0000-\u001F\u007F-\u009F\u061C\u200B-\u200F\u2028-\u202E\u2060-\u206F\uFEFF]'), '')
      .replaceAll(RegExp('[<>:"|?*]'), '_');
  final known = endings.contains(endingOf(last));
  var base = (known ? _withoutEnding(last) : last).replaceAll(RegExp(r'^[.\s]+|[.\s]+$'), '');
  // Most file systems take 255 bytes, and an Arabic letter has two.
  while (utf8.encode(base).length > 180) {
    base = base.characters.skipLast(1).toString();
  }
  if (base.trim().isEmpty) base = 'file';
  final ending = known ? endingOf(last) : endings.firstOrNull;
  return ending == null ? base : '$base.$ending';
}

/// The name a photo is uploaded with. [pickedName] is what the phone calls it. A camera or an iPhone gives a photo a long
/// meaningless name and Android's photo picker a number: those are called after the moment they are added, in digits
/// alone, so that it reads the same in both languages. [ending] is the one of its content; null keeps the old one.
String photoName(String pickedName, {required String? ending, required DateTime now, required bool fromCamera}) {
  final name = pickedName.startsWith('scaled_') ? pickedName.substring('scaled_'.length) : pickedName;
  final base = _withoutEnding(name).trim();
  final old = endingOf(name);
  final newEnding = ending == null || (ending == 'jpg' && old == 'jpeg') ? old : ending;
  final tells = !fromCamera && !_meaningless.hasMatch(base);
  return '${tells ? base : _moment(now)}${newEnding.isEmpty ? '' : '.$newEnding'}';
}

final _meaningless = RegExp(
  r'^$|^image_picker|^[0-9]+$|^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}',
  caseSensitive: false,
);

String _moment(DateTime now) {
  final parts = [now.year, now.month, now.day, now.hour, now.minute, now.second].map((n) => '$n'.padLeft(2, '0'));
  return '${parts.take(3).join('-')}_${parts.skip(3).join('-')}';
}

/// [name], or `name-2`, `name-3`... when it is in [taken].
String freeName(String name, Set<String> taken) {
  if (!taken.contains(name)) return name;
  final ending = endingOf(name);
  for (var i = 2; ; i++) {
    final next = '${_withoutEnding(name)}-$i${ending.isEmpty ? '' : '.$ending'}';
    if (!taken.contains(next)) return next;
  }
}
