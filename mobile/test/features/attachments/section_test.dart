import 'dart:async';

import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:malyaty/core/session/session_providers.dart';
import 'package:malyaty/features/attachments/attachments_feature.dart';
import 'package:malyaty/features/attachments/domain/attachment.dart' show shortFileName;
import 'package:material_ui/material_ui.dart';

import '../../support/fakes.dart';
import '../../support/fixtures.dart';
import '../../support/harness.dart';
import 'support.dart';

void main() {
  group('showing', () {
    for (final language in ['ar', 'en']) {
      testWidgets('thumbnails, file tiles, sizes and end dates ($language)', (tester) async {
        final h = FilesHarness(language: language)..files = someFiles();
        await h.open(tester, const RecordScreen());

        expect(find.byKey(const ValueKey('thumbnail-f1')), findsOneWidget);
        await scrollTo(tester, row('f3'));
        expect(
          find.textContaining(t('attachments.size_mb', language: language, params: {'count': '1.2'})),
          findsNWidgets(2),
        );
        expect(
          find.textContaining(t('attachments.size_kb', language: language, params: {'count': 82})),
          findsOneWidget,
        );
        final day = language == 'ar' ? '1 ديسمبر' : 'Dec 1,';
        expect(find.text(t('attachments.ends_on', language: language, params: {'date': '$day 2027'})), findsOneWidget);
        expect(find.text(t('attachments.ended_on', language: language, params: {'date': '$day 2026'})), findsOneWidget);
        expect(h.api.sent('GET /attachments/f2'), isEmpty, reason: 'nothing to show of a PDF');
      });
    }

    testWidgets('a record without files says so', (tester) async {
      await FilesHarness().open(tester, const RecordScreen());
      expect(find.text(t('attachments.empty')), findsOneWidget);
      expect(addButton, findsNothing, reason: 'the app cannot pick a file yet');
    });

    testWidgets('without the right to see files there is no section', (tester) async {
      final h = FilesHarness(permissions: const ['attachments.create'], source: FakeAttachmentSource());
      await h.open(tester, const RecordScreen());
      expect(find.text(t('attachments.title')), findsNothing);
      expect(addButton, findsNothing);
    });

    testWidgets('a large picture and a HEIC load only when they are opened', (tester) async {
      final h = FilesHarness()
        ..files = [
          fileJson('f1', 'large.jpg', size: 6 * 1024 * 1024),
          fileJson('f2', 'phone.heic', mime: 'image/heic'),
        ];
      await h.open(tester, const RecordScreen());
      expect(h.api.requests.where((r) => r.url.path.contains('/attachments/')), isEmpty);
    });
  });

  group('who may change', () {
    testWidgets('a viewer reads only', (tester) async {
      final h = FilesHarness(permissions: const ['attachments.view'], source: FakeAttachmentSource())
        ..files = someFiles();
      await h.open(tester, const RecordScreen());
      expect(row('f1'), findsOneWidget);
      expect(find.byKey(const ValueKey('attachment-delete-f1')), findsNothing);
      expect(addButton, findsNothing);
    });

    testWidgets('nobody changes the files of a record they may not change', (tester) async {
      final h = FilesHarness(source: FakeAttachmentSource())
        ..files = someFiles()
        ..record(can: false);
      await h.open(tester, const RecordScreen());
      expect(row('f1'), findsOneWidget);
      expect(find.byKey(const ValueKey('attachment-delete-f1')), findsNothing);
      expect(addButton, findsNothing);
    });

    testWidgets('only the ways the phone has are offered', (tester) async {
      final h = FilesHarness(source: FakeAttachmentSource({FileOrigin.files}));
      await h.open(tester, const RecordScreen());
      await tapVisible(tester, addButton);
      expect(from(FileOrigin.files), findsOneWidget);
      expect(from(FileOrigin.camera), findsNothing);
    });

    testWidgets('a source with nothing to offer shows no button', (tester) async {
      await FilesHarness(source: FakeAttachmentSource(const {})).open(tester, const RecordScreen());
      expect(addButton, findsNothing);
    });
  });

  group('opening', () {
    testWidgets('a picture through a fresh link, which gets no token', (tester) async {
      final h = FilesHarness()..files = someFiles();
      await h.open(tester, const RecordScreen());
      final before = h.api.sent('GET /attachments/f1').length;
      await openPicture(tester, 'f1');
      expect(find.byKey(const Key('attachment-image')), findsOneWidget);
      expect(h.api.sent('GET /attachments/f1'), hasLength(before + 1));

      final download = h.api.sent('GET /attachments/f1/download').last;
      expect(download.url.host, 'files.example.com');
      final headers = download.headers.keys.map((k) => k.toLowerCase());
      expect(headers, isNot(contains('authorization')));
      expect(headers, isNot(contains('x-workspace-id')));
      expect(h.api.sent('GET /attachments/f1').last.headers['Authorization'], 'Bearer device-token');

      // Two taps zoom in, and out again.
      final zoom = tester.widget<InteractiveViewer>(find.byType(InteractiveViewer)).transformationController!;
      Future<void> doubleTap() async {
        await tester.tap(find.byType(InteractiveViewer));
        await tester.pump(const Duration(milliseconds: 80));
        await tester.tap(find.byType(InteractiveViewer));
        await tester.pumpAndSettle();
      }

      await doubleTap();
      expect(zoom.value.getMaxScaleOnAxis(), 3);
      await doubleTap();
      expect(zoom.value.getMaxScaleOnAxis(), 1);

      // Nothing of it is written to the phone.
      expect(h.prefs.values.values.join(), isNot(contains(linkSecret)));
      expect(h.secure.values.values.join(), isNot(contains(linkSecret)));
    });

    testWidgets('an expired link and a lost connection can be tried again', (tester) async {
      final h = FilesHarness()..files = someFiles();
      await h.open(tester, const RecordScreen());
      h.api.fails('GET /attachments/f1/download', 403, 'forbidden');
      await openPicture(tester, 'f1');
      expect(find.text(t('error.generic')), findsOneWidget);

      h.api.on('GET /attachments/f1/download', (r) => throw http.ClientException('lost', r.url));
      await tester.tap(find.text(t('common.try_again')));
      await loadImages(tester);
      expect(find.text(t('error.network')), findsOneWidget);

      h.api.on('GET /attachments/f1/download', (_) => http.Response.bytes(pngBytes, 200));
      await tester.tap(find.text(t('common.try_again')));
      await loadImages(tester);
      expect(find.byKey(const Key('attachment-image')), findsOneWidget);
    });

    testWidgets('a picture the phone cannot show says so', (tester) async {
      final h = FilesHarness()..files = [fileJson('f1', 'phone.heic', mime: 'image/heic')];
      h.api.on('GET /attachments/f1/download', (_) => http.Response.bytes([1, 2, 3], 200));
      await h.open(tester, const RecordScreen());
      await openPicture(tester, 'f1');
      expect(find.text(t('attachments.error.unreadable')), findsOneWidget);
      expect(find.text(t('common.try_again')), findsNothing);
    });

    testWidgets('without an app for it a PDF stays closed, and a sentence says why', (tester) async {
      final h = FilesHarness()..files = someFiles();
      await h.open(tester, const RecordScreen());
      await tapVisible(tester, row('f2'));
      expect(h.api.sent('GET /attachments/f2'), isEmpty);
      await scrollTo(tester, find.text(t('attachments.images_only')));
    });

    testWidgets('a PDF goes to another app', (tester) async {
      final opener = FakeAttachmentOpener();
      final h = FilesHarness(opener: opener)..files = someFiles();
      await h.open(tester, const RecordScreen());
      expect(find.text(t('attachments.images_only')), findsNothing);
      await tapVisible(tester, row('f2'));
      expect(opener.opened.single.mime, 'application/pdf');
      expect(opener.opened.single.bytes, pngBytes.length);
      opener.opens = false;
      await tapVisible(tester, row('f2'));
      expect(find.text(t('attachments.no_app')), findsOneWidget);
    });

    testWidgets('a file that is gone leaves the list', (tester) async {
      final h = FilesHarness(opener: FakeAttachmentOpener())..files = someFiles();
      await h.open(tester, const RecordScreen());
      h.api.fails('GET /attachments/f2', 404, 'not_found', message: '');
      h.files = [someFiles().first];
      await tapVisible(tester, row('f2'));
      expect(find.text(t('error.not_found')), findsOneWidget);
      expect(row('f2'), findsNothing);
    });
  });

  group('deleting', () {
    final delete = find.byKey(const ValueKey('attachment-delete-f1'));
    final confirm = find.text(t('attachments.delete'));

    testWidgets('asks first, then the file is gone', (tester) async {
      final h = FilesHarness()..files = someFiles();
      h.api.on('DELETE /attachments/f1', (_) {
        h.files = h.files.skip(1).toList();
        return http.Response('', 204);
      });
      await h.open(tester, const RecordScreen());
      await tapVisible(tester, delete);
      await tester.tap(find.text(t('common.cancel')));
      await tester.pumpAndSettle();
      expect(h.api.sent('DELETE /attachments/f1'), isEmpty);

      await tapVisible(tester, delete);
      await tester.tap(confirm);
      await tester.pumpAndSettle();
      expect(row('f1'), findsNothing);
      expect(row('f2'), findsOneWidget);
      expect(find.text(t('attachments.deleted')), findsOneWidget);
      expect(h.api.sent('GET /dues/d1'), hasLength(2));
      expect(h.container.read(attachmentChangesProvider), 1);
    });

    testWidgets('one that somebody else deleted counts as deleted', (tester) async {
      final h = FilesHarness()..files = someFiles();
      h.api.fails('DELETE /attachments/f1', 404, 'not_found');
      await h.open(tester, const RecordScreen());
      await tapVisible(tester, delete);
      await tester.tap(confirm);
      await tester.pumpAndSettle();
      expect(row('f1'), findsNothing);
    });

    testWidgets('a refusal keeps it and loads the record again', (tester) async {
      final h = FilesHarness()..files = someFiles();
      h.api.fails('DELETE /attachments/f1', 403, 'forbidden', message: '');
      await h.open(tester, const RecordScreen());
      await tapVisible(tester, delete);
      h.record(can: false);
      await tester.tap(confirm);
      await tester.pumpAndSettle();
      expect(row('f1'), findsOneWidget);
      expect(find.text(t('error.forbidden')), findsOneWidget);
      expect(delete, findsNothing, reason: 'the record says so now');
    });
  });

  testWidgets('another workspace starts from nothing', (tester) async {
    final h = FilesHarness(source: FakeAttachmentSource())..files = [someFiles().first];
    h.api.json('GET /me/workspaces', {
      'data': [workspaceJson(), workspaceJson(id: '01WSTWO', name: 'Two')],
    });
    final answer = Completer<http.Response>();
    h.api.on('POST /attachments', (_) => answer.future);
    await h.open(tester, const RecordScreen());
    h.source!.next = [phoneFile('a.jpg'), phoneFile('b.jpg')];
    await tapVisible(tester, addButton);
    await scrollTo(tester, from(FileOrigin.gallery));
    await tester.tap(from(FileOrigin.gallery));
    await tester.pump();
    await tester.pump(const Duration(seconds: 1));
    expect(h.api.sent('POST /attachments'), hasLength(1));
    final downloads = h.api.sent('GET /attachments/f1').length;

    h.container.read(selectedWorkspaceIdProvider.notifier).set('01WSTWO');
    await tester.pump();
    answer.complete(FakeApi.jsonResponse({'data': fileJson('n1', 'a.jpg')}, 201));
    await tester.pumpAndSettle();
    await loadImages(tester);
    expect(h.api.sent('POST /attachments'), hasLength(1), reason: 'the second file was for the first workspace');
    expect(find.textContaining('b.jpg'), findsNothing);
    expect(h.api.sent('GET /attachments/f1').length, greaterThan(downloads), reason: 'no picture is kept');
    expect(tester.takeException(), isNull);
  });

  test('file names keep their ending and their own direction', () {
    expect(shortFileName('a.pdf'), '\u2068a.pdf\u2069');
    final long = shortFileName('${'عقد إيجار ' * 20}2026.pdf');
    expect(long, endsWith('2026.pdf\u2069'));
    expect(long.length, lessThanOrEqualTo(36));
  });

  test('what the app does not know is shown as something else', () {
    expect(Attachment.listOf([fileJson('a', 'n', mime: 'text/new')]).single.look, FileLook.other);
    expect(Attachment.listOf([fileJson('a', 'n', kind: 'new')]).single.kind, AttachmentKind.other);
    expect(Attachment.listOf(null), isEmpty);
  });
}
