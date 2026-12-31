import 'dart:async';
import 'dart:convert';
import 'dart:io';

import 'package:file_selector_platform_interface/file_selector_platform_interface.dart';
import 'package:flutter/foundation.dart';
import 'package:flutter/services.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:image_picker_android/image_picker_android.dart';
import 'package:image_picker_platform_interface/image_picker_platform_interface.dart';
import 'package:malyaty/app/app.dart';
import 'package:malyaty/core/api/api_client.dart';
import 'package:malyaty/core/api/api_failure.dart';
import 'package:malyaty/core/session/session_providers.dart';
import 'package:malyaty/features/attachments/attachments_feature.dart';
import 'package:malyaty/features/attachments/data/file_copies.dart';
import 'package:malyaty/features/attachments/data/phone_attachment_opener.dart';
import 'package:malyaty/features/attachments/data/phone_attachment_source.dart';
import 'package:malyaty/features/attachments/presentation/attachments_providers.dart'
    show onPhoneProvider, watchedCopies;
import 'package:open_filex/open_filex.dart';

import '../../support/fakes.dart';
import '../../support/fixtures.dart';
import 'support.dart';

/// The camera and the gallery. [next] writes the files as the package would and returns their paths.
class FakeImages extends ImagePickerPlatform {
  List<String> Function() next = () => const [];
  Object? error;
  LostDataResponse lost = LostDataResponse.empty();
  int askedForLost = 0;
  ImagePickerOptions? camera;
  MultiImagePickerOptions? gallery;
  final sources = <ImageSource>[];

  List<XFile> _answer() => error == null ? next().map(XFile.new).toList() : throw error!;

  @override
  Future<XFile?> getImageFromSource({
    required ImageSource source,
    ImagePickerOptions options = const ImagePickerOptions(),
  }) async {
    sources.add(source);
    camera = options;
    return _answer().firstOrNull;
  }

  @override
  Future<List<XFile>> getMultiImageWithOptions({
    MultiImagePickerOptions options = const MultiImagePickerOptions(),
  }) async {
    gallery = options;
    return _answer();
  }

  @override
  Future<LostDataResponse> getLostData() async {
    askedForLost++;
    return lost;
  }
}

class FakeFiles extends FileSelectorPlatform {
  List<String> Function() next = () => const [];
  Object? error;
  List<XTypeGroup>? types;

  @override
  Future<List<XFile>> openFiles({
    List<XTypeGroup>? acceptedTypeGroups,
    String? initialDirectory,
    String? confirmButtonText,
  }) async {
    types = acceptedTypeGroups;
    if (error != null) throw error!;
    // The Android package hands over the bytes beside the path.
    return [for (final path in next()) XFile.fromData(File(path).readAsBytesSync(), path: path)];
  }
}

const uuid = '0f8fad5b-d9cb-469f-a165-70867728950e';

void main() {
  TestWidgetsFlutterBinding.ensureInitialized();

  late Directory phone;
  late Directory cache;
  late Directory temp;
  late FakeImages images;
  late FakeFiles browser;
  var now = DateTime(2026, 12, 26, 14, 30, 5);

  setUp(() {
    phone = Directory.systemTemp.createTempSync('attachments_test');
    cache = Directory('${phone.path}/cache')..createSync();
    temp = Directory('${phone.path}/tmp')..createSync();
    ImagePickerPlatform.instance = images = FakeImages();
    FileSelectorPlatform.instance = browser = FakeFiles();
    now = DateTime(2026, 12, 26, 14, 30, 5);
  });
  tearDown(() => phone.deleteSync(recursive: true));

  FileCopies copiesOf({DateTime Function()? clock, Duration keep = const Duration(hours: 1)}) {
    final copies = FileCopies(
      cacheFolder: () async => cache,
      packagesFolder: temp,
      now: clock ?? DateTime.now,
      keepOpened: keep,
    );
    addTearDown(copies.dispose);
    return copies;
  }

  PhoneAttachmentSource source([FileCopies? copies]) => PhoneAttachmentSource(copies ?? copiesOf(), now: () => now);

  String write(String path, [List<int>? bytes]) {
    File('${phone.path}/$path')
      ..createSync(recursive: true)
      ..writeAsBytesSync(bytes ?? utf8.encode('content'));
    return '${phone.path}/$path';
  }

  /// Every file on the phone, without the folder it lies in.
  List<String> files() => [
    for (final entry in phone.listSync(recursive: true))
      if (entry is File) entry.path.substring(phone.path.length + 1),
  ];

  /// What the upload of [file] really sends.
  Future<http.Request> sent(PhoneFile file) async {
    final api = FakeApi()..json('POST /attachments', {'data': <String, dynamic>{}}, status: 201);
    await ApiClient(
      httpClient: api.client,
      baseUrl: 'https://api.example.test',
      readToken: () => 't',
      readLanguage: () => 'ar',
      readWorkspaceId: () => 'w',
    ).upload('/attachments', files: [file.upload]);
    return api.sent('POST /attachments').single;
  }

  /// Deleting is not waited for by whoever discards a file.
  Future<void> settle() => Future<void>.delayed(const Duration(milliseconds: 50));

  group('the camera', () {
    test('gives one smaller photo with a dated name, and no place in it', () async {
      images.next = () => [write('cache/scaled_${uuid}8213.jpg', photoWithPlace)];
      final file = (await source().pick(FileOrigin.camera)).single;

      expect(images.sources, [ImageSource.camera]);
      expect((images.camera!.maxWidth, images.camera!.maxHeight, images.camera!.imageQuality), (2400, 2400, 85));
      expect(images.camera!.requestFullMetadata, isFalse, reason: 'the iPhone would ask for the photo library');
      expect(file.name, '2026-12-26_14-30-05.jpg');
      final request = await sent(file);
      expect(sentName(request), file.name);
      expect(latin1.decode(request.bodyBytes), isNot(contains('Secret')));
      expect(files(), hasLength(1), reason: 'the package keeps nothing');
      expect(file.size, File('${phone.path}/${files().single}').lengthSync());
      expect(file.size, lessThan(photoWithPlace.length));

      file.discard();
      await settle();
      expect(files(), isEmpty);
    });

    test('a refusal is told from any other failure', () async {
      for (final (code, denied) in [
        ('camera_access_denied', true),
        ('camera_access_restricted', true),
        ('photo_access_denied', true),
        ('no_available_camera', false),
      ]) {
        images.error = PlatformException(code: code);
        await expectLater(
          source().pick(FileOrigin.camera),
          throwsA(isA<AttachmentSourceFailure>().having((f) => f.denied, code, denied)),
        );
      }
    });
  });

  group('the gallery', () {
    test('gives several, and deletes the full-size copies beside them', () async {
      images.next = () {
        write('cache/$uuid/IMG_1.heic');
        write('cache/${uuid.replaceFirst('0f', '1e')}/1000012.jpg');
        return [
          write('cache/scaled_IMG_1.heic', photoWithPlace),
          write('cache/scaled_1000012.jpg', photoWithPlace),
          write('cache/scaled_1000013.png', pngBytes),
        ];
      };
      final picked = await source().pick(FileOrigin.gallery);
      expect(picked.map((f) => f.name), ['IMG_1.jpg', '2026-12-26_14-30-05.jpg', '2026-12-26_14-30-05.png']);
      expect(images.gallery!.limit, 20);
      expect(images.gallery!.imageOptions.maxWidth, 2400);
      expect(images.gallery!.imageOptions.imageQuality, 85);
      expect(images.gallery!.imageOptions.requestFullMetadata, isFalse);
      expect(files(), hasLength(3));
      expect(files(), everyElement(startsWith('cache/attachments/picked/')));

      picked.first.discard();
      await settle();
      expect(files(), hasLength(2), reason: 'the others are still wanted');
    });

    test('photos without a name are told apart', () async {
      images.next = () => [for (final id in 'abc'.split('')) write('tmp/image_picker_$id.jpg', photoWithPlace)];
      expect((await source().pick(FileOrigin.gallery)).map((f) => f.name), [
        '2026-12-26_14-30-05.jpg',
        '2026-12-26_14-30-05-2.jpg',
        '2026-12-26_14-30-05-3.jpg',
      ]);
      expect(files(), hasLength(3));
    });

    test('one that cannot be read fails the pick and leaves nothing', () async {
      images.next = () => [write('tmp/image_picker_a.jpg', photoWithPlace), '${phone.path}/tmp/gone.jpg'];
      await expectLater(source().pick(FileOrigin.gallery), throwsA(isA<AttachmentSourceFailure>()));
      await settle();
      expect(files(), isEmpty);
    });

    test('is the photo picker of Android', () {
      final android = ImagePickerAndroid();
      ImagePickerPlatform.instance = android;
      source();
      expect(android.useAndroidPhotoPicker, isTrue);
    });
  });

  group('the file browser', () {
    test('gives files as they are, under their own names', () async {
      browser.next = () => [
        write('cache/$uuid/عقد الإيجار.pdf', utf8.encode('%PDF')),
        write('tmp/com.malyaty.app-Inbox/scan.jpg', photoWithPlace),
      ];
      final picked = await source().pick(FileOrigin.files);
      expect(picked.map((f) => f.name), ['عقد الإيجار.pdf', 'scan.jpg']);
      expect(picked.map((f) => f.size), [4, photoWithPlace.length]);
      expect(latin1.decode((await sent(picked.last)).bodyBytes), contains('SecretPlace'));
      expect(files(), hasLength(2));
      expect(files(), everyElement(startsWith('cache/attachments/picked/')));
      for (final file in picked) {
        file.discard();
      }
      await settle();
      expect(files(), isEmpty);
    });

    test('the same document picked twice has two copies', () async {
      browser.next = () => [write('cache/$uuid/a.pdf')];
      final phoneSource = source();
      final first = (await phoneSource.pick(FileOrigin.files)).single;
      final second = (await phoneSource.pick(FileOrigin.files)).single;
      first.discard();
      await settle();
      expect((await sent(second)).bodyBytes, isNotEmpty);
    });

    test('offers the types of the contract and no other', () async {
      await source().pick(FileOrigin.files);
      final offered = browser.types!.single;
      final contract = File('../../packages/contracts/openapi/attachments.yaml').readAsStringSync();
      final list = contract.substring(contract.indexOf('Read from the content, not from what the client said.'));
      final types = RegExp(r'^\s+- ([a-z]+/\S+)$', multiLine: true).allMatches(list).map((m) => m.group(1)).toSet();
      expect(types, hasLength(10));
      expect(offered.mimeTypes!.toSet(), {...types, 'text/comma-separated-values'});
      expect(offered.uniformTypeIdentifiers, hasLength(types.length));
      expect(offered.extensions, containsAll(['jpg', 'heic', 'pdf', 'docx', 'xlsx', 'csv', 'txt']));
      expect(offered.extensions, isNot(contains('doc')));
    });

    test('a failure of the phone is one of ours', () async {
      browser.error = Exception('Failed to read file');
      await expectLater(source().pick(FileOrigin.files), throwsA(isA<AttachmentSourceFailure>()));
    });
  });

  test('going back gives nothing, from anywhere', () async {
    final phoneSource = source();
    for (final origin in FileOrigin.values) {
      expect(await phoneSource.pick(origin), isEmpty);
    }
    expect(phoneSource.origins, FileOrigin.values.toSet());
  });

  group('after Android ended the app behind the camera', () {
    test('the photo is forgotten and deleted', () async {
      final path = write('cache/scaled_${uuid}77.jpg', photoWithPlace);
      images.lost = LostDataResponse(file: XFile(path), files: [XFile(path)], type: RetrieveType.image);
      final phoneSource = source();
      await settle();
      expect(images.askedForLost, 1);
      expect(files(), isEmpty);
      expect(await phoneSource.pick(FileOrigin.gallery), isEmpty, reason: 'and it does not turn up later');
      expect(images.askedForLost, 1);
    });

    test('an iPhone has no such thing', () async {
      debugDefaultTargetPlatformOverride = TargetPlatform.iOS;
      addTearDown(() => debugDefaultTargetPlatformOverride = null);
      await source().pick(FileOrigin.gallery);
      expect(images.askedForLost, 0);
    });
  });

  test('what a crash left behind goes at the next use, and nothing else', () async {
    write('cache/attachments/picked/f1/file');
    write('cache/$uuid/a.pdf');
    write('cache/${uuid}991.jpg');
    write('cache/scaled_a.jpg');
    write('tmp/image_picker_1.jpg');
    write('tmp/com.malyaty.app-Inbox/a.pdf');
    write('cache/other/a.pdf');
    write('cache/a.jpg');
    await copiesOf().ready();
    expect(files(), unorderedEquals(['cache/other/a.pdf', 'cache/a.jpg']));
  });

  test('without a cache folder adding and opening fail with a sentence', () async {
    final copies = FileCopies(cacheFolder: () => throw Exception('none'), packagesFolder: temp);
    images.next = () => [write('tmp/image_picker_1.jpg', photoWithPlace)];
    await expectLater(source(copies).pick(FileOrigin.camera), throwsA(isA<AttachmentSourceFailure>()));
    final opener = PhoneAttachmentOpener(copies, start: (_, {type}) async => OpenResult());
    await expectLater(opener.open(Uint8List(1), name: 'a', mime: 'application/pdf'), throwsA(isA<FileFailure>()));
  });

  group('a file for another app', () {
    const pdf = 'application/pdf';
    final bytes = Uint8List.fromList(utf8.encode('%PDF'));
    late List<(String, String?)> started;
    late OpenResult result;

    PhoneAttachmentOpener opener(FileCopies copies) => PhoneAttachmentOpener(
      copies,
      start: (path, {type}) async {
        started.add((path, type));
        expect(File(path).readAsBytesSync(), bytes);
        return result;
      },
    );
    setUp(() {
      started = [];
      result = OpenResult();
    });

    test('lies in a folder of its own, whatever its name says', () async {
      final phoneOpener = opener(copiesOf());
      expect(await phoneOpener.open(bytes, name: '../../../عقد.pdf', mime: pdf), isTrue);
      expect(await phoneOpener.open(bytes, name: 'عقد.pdf', mime: pdf), isTrue);
      expect(started.map((s) => s.$2), [pdf, pdf]);
      expect(started.map((s) => s.$1).toSet(), hasLength(2));
      for (final (path, _) in started) {
        expect(path, matches('^${RegExp.escape(cache.path)}/attachments/opened/[^/]+/عقد.pdf\$'));
      }
      expect(files(), hasLength(2), reason: 'the other app is still reading');
    });

    test('that no app opens is deleted at once', () async {
      result = OpenResult(type: ResultType.noAppToOpen);
      expect(await opener(copiesOf()).open(bytes, name: 'a.pdf', mime: pdf), isFalse);
      expect(files(), isEmpty);
    });

    test('that could not be handed over is a failure', () async {
      for (final type in [ResultType.error, ResultType.fileNotFound, ResultType.permissionDenied]) {
        result = OpenResult(type: type);
        await expectLater(
          opener(copiesOf()).open(bytes, name: 'a.pdf', mime: pdf),
          throwsA(isA<FileFailure>()),
          reason: type.name,
        );
      }
      final broken = PhoneAttachmentOpener(copiesOf(), start: (_, {type}) => throw PlatformException(code: 'error'));
      await expectLater(broken.open(bytes, name: 'a.pdf', mime: pdf), throwsA(isA<FileFailure>()));
      expect(files(), isEmpty);
    });

    test('is deleted after its time, by itself or by the next use', () async {
      await opener(copiesOf(keep: const Duration(milliseconds: 100))).open(bytes, name: 'a.pdf', mime: pdf);
      expect(files(), hasLength(1));
      await Future<void>.delayed(const Duration(milliseconds: 250));
      expect(files(), isEmpty);

      await opener(copiesOf()).open(bytes, name: 'a.pdf', mime: pdf);
      await copiesOf(clock: () => DateTime.now().add(const Duration(minutes: 50))).ready();
      expect(files(), hasLength(1));
      await copiesOf(clock: () => DateTime.now().add(const Duration(minutes: 61))).ready();
      expect(files(), isEmpty);
      await opener(copiesOf()).open(bytes, name: 'a.pdf', mime: pdf);
      await copiesOf(clock: () => DateTime.now().subtract(const Duration(days: 1))).ready();
      expect(files(), isEmpty, reason: 'the clock was set back');
    });

    test('is not left behind when everything is deleted while it is being written', () async {
      final copies = copiesOf();
      await copies.ready();
      final writing = copies.writeOpened(bytes, name: 'a.pdf', mime: pdf);
      final deleted = copies.deleteOpened();
      await expectLater(writing, throwsA(anything));
      await deleted;
      expect(files(), isEmpty);
    });

    for (final (reason, change) in [
      ('signing out', (ProviderContainer c) => c.read(sessionProvider.notifier).signOut()),
      (
        'another workspace',
        (ProviderContainer c) async => c.read(selectedWorkspaceIdProvider.notifier).set('01WSSHOP'),
      ),
    ]) {
      test('goes with $reason, although no screen uses the feature any more', () async {
        final h = FilesHarness();
        h.api.json('GET /me/workspaces', {
          'data': [workspaceJson(), workspaceJson(id: '01WSSHOP', name: 'Shop')],
        });
        final copies = copiesOf();
        final container = ProviderContainer(
          retry: noRetry,
          overrides: [...h.shellOverrides, fileCopiesProvider.overrideWith((ref) => watchedCopies(ref, copies))],
        );
        addTearDown(container.dispose);
        container.listen(sessionProvider, (_, _) {});
        await container.pump();
        await settle();
        expect(container.read(sessionProvider).isSignedIn, isTrue);
        final used = container.read(fileCopiesProvider);
        await settle();
        expect(container.read(currentWorkspaceIdProvider), '01WSHOME');
        await opener(used).open(bytes, name: 'a.pdf', mime: pdf);
        await settle();
        expect(files(), hasLength(1));
        await change(container);
        await settle();
        expect(files(), isEmpty);
      });
    }
  });

  group('the start of the app', () {
    for (final (who, signedIn, onPhone) in [
      ('somebody signed in', true, true),
      ('nobody signed in', false, true),
      ('a computer', true, false),
    ]) {
      testWidgets('cleans up what an earlier run gave to other apps: $who', (tester) async {
        // Given away two hours ago and just now, by a run of the app that was stopped before it could clean up.
        await tester.runAsync(() async {
          final content = utf8.encode('content');
          final old = await copiesOf().writeOpened(content, name: 'old.pdf', mime: 'application/pdf');
          await copiesOf().writeOpened(content, name: 'new.pdf', mime: 'application/pdf');
          Process.runSync('touch', ['-d', '2 hours ago', old.parent.path]);
        });
        expect(files(), hasLength(2));
        final h = FilesHarness(signedIn: signedIn);
        final container = ProviderContainer(
          retry: noRetry,
          overrides: [
            ...h.shellOverrides,
            onPhoneProvider.overrideWithValue(onPhone),
            fileCopiesProvider.overrideWith((ref) => watchedCopies(ref, copiesOf(clock: DateTime.now))),
          ],
        );
        addTearDown(container.dispose);
        await tester.pumpWidget(UncontrolledProviderScope(container: container, child: const App()));
        // Every step of the clean-up on the disk needs a turn of the real clock and one of the test's.
        for (var i = 0; i < 40; i++) {
          await tester.runAsync(() => Future<void>.delayed(const Duration(milliseconds: 5)));
          await tester.pump();
        }
        await tester.pumpAndSettle();
        expect(container.read(sessionProvider).isSignedIn, signedIn);
        // The one from just now may still be on the screen of the other app.
        expect(files().map((file) => file.split('/').last), onPhone ? ['new.pdf'] : hasLength(2));
      });
    }
  });

  group('the app on a phone', () {
    Future<ProviderContainer> phoneApp({bool onPhone = true, String? pin}) async {
      final h = FilesHarness();
      if (pin != null) h.lockWith(pin);
      final container = ProviderContainer(
        retry: noRetry,
        overrides: [
          ...h.shellOverrides,
          fileCopiesProvider.overrideWithValue(copiesOf()),
          onPhoneProvider.overrideWithValue(onPhone),
        ],
      );
      addTearDown(container.dispose);
      container.listen(attachmentOpenerProvider, (_, _) {});
      container.listen(appLockProvider, (_, _) {});
      await settle();
      return container;
    }

    test('picks and opens files', () async {
      final container = await phoneApp(pin: '1234');
      expect(container.read(attachmentSourceProvider), isA<PhoneAttachmentSource>());
      expect(container.read(attachmentOpenerProvider), isA<PhoneAttachmentOpener>());
    });

    test('opens nothing above the lock screen of an iPhone', () async {
      debugDefaultTargetPlatformOverride = TargetPlatform.iOS;
      addTearDown(() => debugDefaultTargetPlatformOverride = null);
      expect((await phoneApp()).read(attachmentOpenerProvider), isA<PhoneAttachmentOpener>());
      expect((await phoneApp(pin: '1234')).read(attachmentOpenerProvider), isNull);
      expect((await phoneApp(pin: '1234')).read(attachmentSourceProvider), isNotNull);
    });

    test('and neither anywhere else', () async {
      final container = await phoneApp(onPhone: false);
      expect(container.read(attachmentSourceProvider), isNull);
      expect(container.read(attachmentOpenerProvider), isNull);
    });
  });

  group('the copy of a picked file', () {
    test('is deleted once, and not while it is being read', () async {
      var deleted = 0;
      final file = PhoneFile(
        name: 'a',
        size: 1,
        upload: UploadFile.bytes(Uint8List(1), name: 'a'),
        delete: () async => deleted++,
      );
      final reading = Completer<void>();
      final use = file.use(() => reading.future);
      file.discard();
      expect(deleted, 0);
      reading.complete();
      await use;
      expect(deleted, 1);
      file.discard();
      expect(deleted, 1);
    });
  });
}
