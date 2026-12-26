import 'dart:async';
import 'dart:convert';
import 'dart:typed_data';

import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_riverpod/misc.dart' show Override;
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:malyaty/app/app_strings.dart';
import 'package:malyaty/app/feature.dart';
import 'package:malyaty/core/api/api_client.dart';
import 'package:malyaty/core/api/json.dart';
import 'package:malyaty/core/lock/pin_hasher.dart';
import 'package:malyaty/core/session/session_providers.dart';
import 'package:malyaty/core/storage/storage_providers.dart';
import 'package:malyaty/core/widgets/widgets.dart';
import 'package:malyaty/features/attachments/attachments_feature.dart';
import 'package:malyaty/features/attachments/l10n/strings_ar.dart';
import 'package:malyaty/features/attachments/l10n/strings_en.dart';
import 'package:material_ui/material_ui.dart';

import '../../support/fakes.dart';
import '../../support/fixtures.dart';
import '../../support/harness.dart';

const allFileRights = ['attachments.view', 'attachments.create', 'attachments.delete'];

/// The string for [key], the shell's or the feature's.
String t(String key, {String language = 'ar', Map<String, Object?> params = const {}}) =>
    AppStrings(Locale(language), const {'ar': attachmentsAr, 'en': attachmentsEn}).t(key, params);

/// A picture of 4 x 4 pixels.
final pngBytes = base64Decode(
  'iVBORw0KGgoAAAANSUhEUgAAAAQAAAAECAIAAAAmkwkpAAAAEElEQVR4nGOQDX0BRwzEcQAl4hWh98Cs6gAAAABJRU5ErkJggg==',
);

/// A photo of 16 x 8 pixels, red and blue, that is shown standing (orientation 6). Beside the picture it has a colour
/// profile, and a place, a maker, a model and a comment that all begin with "Secret".
final photoWithPlace = base64Decode(
  '/9j/4AAQSkZJRgABAQAAAQABAAD/4QDcRXhpZgAATU0AKgAAAAgABAEPAAIAAAAMAAAAPgEQAAIAAAAMAAAASgESAAMAAAABAAYAAIglAAQA'
  'AAABAAAAVgAAAABTZWNyZXRNYWtlcgBTZWNyZXRNb2RlbAAABQABAAIAAAACTgAAAAACAAUAAAADAAAAmAADAAIAAAACRQAAAAAEAAUAAAAD'
  'AAAAsAAbAAcAAAALAAAAyAAAAAAAAAAeAAAAAQAAAAIAAAABAAAAJwAAAAEAAAAfAAAAAQAAAA4AAAABAAAACAAAAAFTZWNyZXRQbGFjZQD/'
  '4gAbSUNDX1BST0ZJTEUAAQFmYWtlcHJvZmlsZf/+AA9TZWNyZXRDb21tZW50/9sAQwANCQoLCggNCwoLDg4NDxMgFRMSEhMnHB4XIC4pMTAu'
  'KS0sMzpKPjM2RjcsLUBXQUZMTlJTUjI+WmFaUGBKUVJP/9sAQwEODg4TERMmFRUmTzUtNU9PT09PT09PT09PT09PT09PT09PT09PT09PT09P'
  'T09PT09PT09PT09PT09PT09PT09P/8AAEQgACAAQAwEiAAIRAQMRAf/EAB8AAAEFAQEBAQEBAAAAAAAAAAABAgMEBQYHCAkKC//EALUQAAIB'
  'AwMCBAMFBQQEAAABfQECAwAEEQUSITFBBhNRYQcicRQygZGhCCNCscEVUtHwJDNicoIJChYXGBkaJSYnKCkqNDU2Nzg5OkNERUZHSElKU1RV'
  'VldYWVpjZGVmZ2hpanN0dXZ3eHl6g4SFhoeIiYqSk5SVlpeYmZqio6Slpqeoqaqys7S1tre4ubrCw8TFxsfIycrS09TV1tfY2drh4uPk5ebn'
  '6Onq8fLz9PX29/j5+v/EAB8BAAMBAQEBAQEBAQEAAAAAAAABAgMEBQYHCAkKC//EALURAAIBAgQEAwQHBQQEAAECdwABAgMRBAUhMQYSQVEH'
  'YXETIjKBCBRCkaGxwQkjM1LwFWJy0QoWJDThJfEXGBkaJicoKSo1Njc4OTpDREVGR0hJSlNUVVZXWFlaY2RlZmdoaWpzdHV2d3h5eoKDhIWG'
  'h4iJipKTlJWWl5iZmqKjpKWmp6ipqrKztLW2t7i5usLDxMXGx8jJytLT1NXW19jZ2uLj5OXm5+jp6vLz9PX29/j5+v/aAAwDAQACEQMRAD8A'
  '5+sKiivY4T/5ff8Abv8A7ce9xN/y6/7e/Q//2Q==',
);

const linkSecret = 'signature=s3cret';

Map<String, dynamic> fileJson(
  String id,
  String name, {
  String mime = 'image/jpeg',
  String kind = 'receipt',
  int size = 1258291,
  String? expiresOn,
}) => {
  'id': id,
  'attachable_type': 'due',
  'attachable_id': 'd1',
  'kind': kind,
  'original_name': name,
  'mime': mime,
  'size': size,
  'expires_on': expiresOn,
  'uploaded_by': '01USER',
  'created_at': '2026-12-20T10:00:00Z',
  'download_url': 'https://files.example.com/api/v1/attachments/$id/download?user=u&$linkSecret',
  'download_url_expires_at': '2026-12-22T12:05:00Z',
};

/// A picture, a PDF, and a warranty that ended.
List<Map<String, dynamic>> someFiles() => [
  fileJson('f1', 'إيصال الثلاجة.jpg'),
  fileJson(
    'f2',
    'Lease agreement signed by both parties 2026-12.pdf',
    mime: 'application/pdf',
    kind: 'contract',
    expiresOn: '2027-12-01',
  ),
  fileJson('f3', 'ضمان الغسالة.pdf', mime: 'application/pdf', kind: 'warranty', size: 84000, expiresOn: '2026-12-01'),
];

/// The phone's camera, gallery and files.
class FakeAttachmentSource implements AttachmentSource {
  FakeAttachmentSource([this.origins = const {FileOrigin.camera, FileOrigin.gallery, FileOrigin.files}]);

  @override
  Set<FileOrigin> origins;

  /// What is picked next. Empty means the person went back.
  List<PhoneFile> next = const [];
  Object? error;
  final picked = <FileOrigin>[];

  /// The phone's own screen stays open until this completes.
  Completer<void>? busy;

  @override
  Future<List<PhoneFile>> pick(FileOrigin origin) async {
    picked.add(origin);
    await busy?.future;
    if (error != null) throw error!;
    return next;
  }
}

class FakeAttachmentOpener implements AttachmentOpener {
  bool opens = true;
  final opened = <({int bytes, String name, String mime})>[];

  @override
  Future<bool> open(Uint8List bytes, {required String name, required String mime}) async {
    opened.add((bytes: bytes.length, name: name, mime: mime));
    return opens;
  }
}

/// A picked file. Its name is added to [deleted] when the phone's copy of it is deleted.
PhoneFile phoneFile(String name, {int size = 2048, List<String>? deleted}) => PhoneFile(
  delete: () async => deleted?.add(name),
  name: name,
  size: size,
  upload: UploadFile.bytes(Uint8List.fromList(utf8.encode('content of $name')), name: name),
);

/// A record as another feature will show it: loaded from the API, with its files on its own screen.
class RecordScreen extends ConsumerStatefulWidget {
  const RecordScreen({super.key});

  @override
  ConsumerState<RecordScreen> createState() => _RecordScreenState();
}

class _RecordScreenState extends ConsumerState<RecordScreen> {
  Json? _record;

  @override
  void initState() {
    super.initState();
    unawaited(_load());
  }

  Future<bool> _load() async {
    final json = await ref.read(apiClientProvider).get('/dues/d1');
    if (mounted) setState(() => _record = asJson(json['data']));
    return true;
  }

  @override
  Widget build(BuildContext context) => AppPage(
    title: 'قسط الثلاجة',
    children: [
      if (_record case final record?) ...[
        AppListCard(
          children: [AppListRow(title: record['title'] as String, caption: 'محمد عادل')],
        ),
        const SectionGap(),
        AttachmentsSection(
          recordType: 'due',
          recordId: 'd1',
          attachments: Attachment.listOf(record['attachments']),
          canChange: asBool(asJson(record['can'])['update']),
          onReload: _load,
        ),
        // Long enough to scroll the files out of sight.
        const SizedBox(height: 3000),
      ],
    ],
  );
}

/// A form that collects files before its record exists.
class RecordForm extends ConsumerStatefulWidget {
  const RecordForm({super.key});

  @override
  ConsumerState<RecordForm> createState() => _RecordFormState();
}

class _RecordFormState extends ConsumerState<RecordForm> {
  List<ChosenFile> _files = const [];

  Future<void> _save() async {
    final api = ref.read(apiClientProvider);
    final json = await api.post('/dues', body: const {'title': 'قسط الثلاجة'});
    if (!mounted) return;
    final id = asString(asJson(json['data'])['id']);
    await uploadChosenFiles(
      context,
      recordType: 'due',
      recordId: id,
      files: _files,
      load: () async => Attachment.listOf(asJson((await api.get('/dues/$id'))['data'])['attachments']),
    );
    if (mounted) Navigator.of(context).pop();
  }

  @override
  Widget build(BuildContext context) => AppPage(
    title: 'جديد',
    bottom: AppButton(key: const Key('record-save'), label: context.t('common.save'), onPressed: _save),
    children: [AttachmentFilesField(files: _files, onChanged: (files) => setState(() => _files = files))],
  );
}

/// The shell's harness with this feature and, instead of the phone, a source and an opener for files.
class FilesHarness extends Harness {
  FilesHarness({super.signedIn, super.language, List<String> permissions = allFileRights, this.source, this.opener})
    : super(features: const [attachmentsFeature]) {
    api.json('GET /me/capabilities', capabilitiesJson(permissions: permissions));
    record();
    for (final id in ['f1', 'f2', 'f3', 'n1']) {
      api
        ..json('GET /attachments/$id', {'data': fileJson(id, 'x')})
        ..on(
          'GET /attachments/$id/download',
          (_) => http.Response.bytes(pngBytes, 200, headers: {'content-type': 'image/png'}),
        );
    }
  }

  final FakeAttachmentSource? source;
  final FakeAttachmentOpener? opener;

  /// The files now on the record.
  List<Map<String, dynamic>> files = [];

  void record({bool can = true}) => api.on(
    'GET /dues/d1',
    (_) => FakeApi.jsonResponse({
      'data': {
        'id': 'd1',
        'title': 'قسط الثلاجة',
        'attachments': files,
        'can': {'update': can, 'cancel': can, 'delete': can},
      },
    }),
  );

  /// Takes every upload: the file is on the record from then on.
  void takesUploads() => api.on('POST /attachments', (request) {
    final id = 'n${api.sent('POST /attachments').length}';
    final json = fileJson(id, sentName(request), size: 2048);
    files = [...files, json];
    return FakeApi.jsonResponse({'data': json}, 201);
  });

  // The shell's harness takes no overrides of a feature.
  @override
  ProviderContainer get container => _container;

  late final _container = ProviderContainer(
    retry: noRetry,
    overrides: [
      ...shellOverrides,
      attachmentSourceProvider.overrideWithValue(source),
      attachmentOpenerProvider.overrideWithValue(opener),
    ],
  );

  List<Override> get shellOverrides => [
    secureStoreProvider.overrideWithValue(secure),
    keyValueStoreProvider.overrideWithValue(prefs),
    httpClientProvider.overrideWithValue(api.client),
    deviceIdentityProvider.overrideWithValue(const FakeDeviceIdentity()),
    biometricAuthenticatorProvider.overrideWithValue(biometrics),
    pinHasherProvider.overrideWithValue(PinHasher(iterations: 2)),
    clockProvider.overrideWithValue(() => now),
    bootClockProvider.overrideWithValue(bootClock),
    deviceTimezoneProvider.overrideWithValue(timezone),
    featuresProvider.overrideWithValue(FeatureIndex(features)),
  ];

  /// With a [pin], the app is locked and opened with it first.
  Future<void> open(WidgetTester tester, Widget screen, {bool small = true, String? pin}) async {
    await pump(tester, small: small);
    if (pin != null) await enterPin(tester, pin);
    unawaited(
      Navigator.of(tester.element(find.byKey(const ValueKey('nav-\u0000more'))))
          .push(MaterialPageRoute<void>(builder: (_) => screen)),
    );
    await tester.pumpAndSettle();
    await loadImages(tester);
  }
}

/// Pictures are read by the engine, outside the test's own clock.
Future<void> loadImages(WidgetTester tester) async {
  for (var i = 0; i < 4; i++) {
    await tester.runAsync(() => Future<void>.delayed(const Duration(milliseconds: 20)));
    await tester.pump(const Duration(milliseconds: 20));
  }
}

String sentBody(http.Request request) => utf8.decode(request.bodyBytes, allowMalformed: true);

String sentName(http.Request request) => RegExp('filename="([^"]*)"').firstMatch(sentBody(request))!.group(1)!;

/// The value of a field of a `multipart/form-data` request, or null.
String? sentField(http.Request request, String name) =>
    RegExp('name="$name"\r\n(?:[^\r\n]+\r\n)*\r\n([^\r\n]*)').firstMatch(sentBody(request))?.group(1);

Finder row(String id) => find.byKey(ValueKey('attachment-$id'));
final addButton = find.byKey(const Key('attachment-add'));
Finder from(FileOrigin origin) => find.byKey(ValueKey('attachment-from-${origin.name}'));

/// Picks [files] with the source's gallery.
Future<void> addFiles(WidgetTester tester, FilesHarness h, List<PhoneFile> files) async {
  h.source!.next = files;
  await tapVisible(tester, addButton);
  await tapVisible(tester, from(FileOrigin.gallery));
}

/// Opens the picture [id] on the whole screen. Its spinner turns until the engine has read it.
Future<void> openPicture(WidgetTester tester, String id) async {
  await scrollTo(tester, row(id));
  await tester.tap(row(id));
  await tester.pump();
  await tester.pump(const Duration(seconds: 1));
  await loadImages(tester);
}

/// The details of a `422 validation_failed` on one field.
Map<String, Object?> fieldDetails(String field, String message) => {
  'fields': {
    field: [message],
  },
};
