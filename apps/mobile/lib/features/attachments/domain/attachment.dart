import 'package:flutter/widgets.dart' show StringCharacters;

import '../../../core/api/json.dart';

/// What a file is for the person who added it (`AttachmentKind` in packages/contracts/openapi/attachments.yaml).
enum AttachmentKind {
  receipt,
  invoice,
  contract,
  warranty,
  statement,
  other;

  /// Whether it can end, and the app reminds of it: asked for a warranty and a contract only.
  bool get canExpire => this == warranty || this == contract;

  static AttachmentKind parse(Object? value) => values.asNameMap()[value] ?? other;
}

/// The kinds of file a person tells apart. Many types have one name.
enum FileLook {
  image,
  pdf,
  word,
  excel,
  csv,
  text,
  other;

  /// By its ending: a guess for a file the API has not looked into.
  static FileLook ofName(String name) => switch (name.split('.').last.toLowerCase()) {
    'jpg' || 'jpeg' || 'png' || 'webp' || 'heic' || 'heif' => image,
    'pdf' => pdf,
    'docx' => word,
    'xlsx' => excel,
    'csv' => csv,
    'txt' => text,
    _ => other,
  };
}

/// A file on a record, as the record's own answer carries it. The signed link that comes with it is left out on
/// purpose: it is a key to the file, it dies after minutes, and whoever opens the file asks for a new one.
class Attachment {
  const Attachment({
    required this.id,
    required this.kind,
    required this.name,
    required this.mime,
    required this.size,
    this.expiresOn,
    this.createdAt,
  });

  factory Attachment.fromJson(Json json) => Attachment(
    id: asString(json['id']),
    kind: AttachmentKind.parse(json['kind']),
    name: asString(json['original_name']),
    mime: asString(json['mime']),
    size: asInt(json['size']),
    expiresOn: asStringOrNull(json['expires_on']),
    createdAt: asDateTime(json['created_at']),
  );

  /// Reads the `attachments` of a record: `Attachment.listOf(json['attachments'])`.
  static List<Attachment> listOf(Object? json) => asJsonList(json).map(Attachment.fromJson).toList();

  final String id;
  final AttachmentKind kind;
  final String name;

  /// What the API found in the content.
  final String mime;

  /// Bytes.
  final int size;

  /// The last day of a warranty or a contract, `YYYY-MM-DD`.
  final String? expiresOn;
  final DateTime? createdAt;

  FileLook get look => switch (mime) {
    _ when mime.startsWith('image/') => FileLook.image,
    'application/pdf' => FileLook.pdf,
    'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => FileLook.word,
    'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' => FileLook.excel,
    'text/csv' => FileLook.csv,
    'text/plain' => FileLook.text,
    _ => FileLook.other,
  };

  bool get isImage => look == FileLook.image;

  /// Whether every phone can show the picture. HEIC and HEIF depend on the phone, so they are only tried when somebody
  /// opens them.
  bool get isCommonImage => const {'image/jpeg', 'image/png', 'image/webp'}.contains(mime);
}

/// The largest file the API takes (packages/contracts/openapi/attachments.yaml).
const maxAttachmentBytes = 10 * 1024 * 1024;

/// Endings the API never takes. A name proves nothing, so everything else is sent and the API looks inside.
const _refusedEndings = {
  '7z', 'aac', 'apk', 'avi', 'bmp', 'doc', 'docm', 'exe', 'gif', 'gz', 'htm', 'html', 'js', 'key', 'm4a', //
  'mkv', 'mov', 'mp3', 'mp4', 'numbers', 'odp', 'ods', 'odt', 'ogg', 'opus', 'pages', 'ppt', 'pptx', 'psd', 'rar',
  'rtf', 'svg', 'tar', 'tif', 'tiff', 'wav', 'webm', 'wmv', 'xls', 'xlsb', 'xlsm', 'xml', 'zip',
};

enum FileProblem { empty, tooLarge, type }

/// What surely keeps a file from being taken, told before it is sent over a slow connection. The API decides.
FileProblem? problemOf(String name, int size) {
  if (size == 0) return FileProblem.empty;
  if (size > maxAttachmentBytes) return FileProblem.tooLarge;
  final dot = name.lastIndexOf('.');
  if (dot >= 0 && _refusedEndings.contains(name.substring(dot + 1).toLowerCase())) return FileProblem.type;
  return null;
}

/// [name] for a row: the middle of a long one is left out, so that its ending stays.
String shortFileName(String name, {int max = 34}) {
  final letters = name.characters;
  final short = letters.length <= max ? name : '${letters.take(max - 13)}…${letters.takeLast(12)}';
  return isolated(short);
}

/// [text] as one piece with its own direction (U+2068 and U+2069): beside `PDF`, an Arabic size would otherwise break
/// apart.
String isolated(String text) => '\u2068$text\u2069';
