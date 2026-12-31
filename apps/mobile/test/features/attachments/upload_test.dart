import 'dart:async';

import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:malyaty/core/session/session_providers.dart';
import 'package:malyaty/features/attachments/attachments_feature.dart';
import 'package:material_ui/material_ui.dart';

import '../../support/fakes.dart';
import '../../support/fixtures.dart';
import '../../support/harness.dart';
import 'support.dart';

void main() {
  /// The record's screen on a phone that can pick files.
  Future<FilesHarness> open(WidgetTester tester, {String language = 'ar'}) async {
    final h = FilesHarness(language: language, source: FakeAttachmentSource());
    h.takesUploads();
    await h.open(tester, const RecordScreen());
    return h;
  }

  Finder button(String key, String name) => find.byKey(ValueKey('$key-$name'));
  List<http.Request> uploads(FilesHarness h) => h.api.sent('POST /attachments');

  for (final language in ['ar', 'en']) {
    testWidgets('a receipt by default, in three taps ($language)', (tester) async {
      final h = await open(tester, language: language);
      h.source!.next = [phoneFile('receipt.jpg')];
      await tapVisible(tester, addButton);
      expect(find.text(t('attachments.kind.receipt', language: language)), findsOneWidget);
      expect(find.byKey(const Key('attachment-ends')), findsNothing);
      await tapVisible(tester, from(FileOrigin.camera));
      await loadImages(tester);

      expect(h.source!.picked, [FileOrigin.camera]);
      final sent = uploads(h).single;
      expect(sentField(sent, 'attachable_type'), 'due');
      expect(sentField(sent, 'attachable_id'), 'd1');
      expect(sentField(sent, 'kind'), 'receipt');
      expect(sentField(sent, 'expires_on'), isNull);
      expect(row('n1'), findsOneWidget);
      expect(h.api.sent('GET /dues/d1'), hasLength(2), reason: 'the record is loaded again');
      expect(h.container.read(attachmentChangesProvider), 1);
    });

    testWidgets('a warranty may say when it ends ($language)', (tester) async {
      final h = await open(tester, language: language);
      h.source!.next = [phoneFile('w.pdf')];
      await tapVisible(tester, addButton);
      await tapVisible(tester, find.byKey(const Key('attachment-kind')));
      await tapVisible(tester, find.byKey(const ValueKey('choice-warranty')));
      expect(find.text(t('attachments.ends_help', language: language)), findsOneWidget);
      await tapVisible(tester, find.byKey(const Key('attachment-ends')));
      await tester.tap(find.text('15'));
      await tester.pumpAndSettle();
      await tester.tap(find.text(language == 'ar' ? 'حسنًا' : 'OK'));
      await tester.pumpAndSettle();
      await tapVisible(tester, from(FileOrigin.files));
      expect(sentField(uploads(h).single, 'kind'), 'warranty');
      expect(sentField(uploads(h).single, 'expires_on'), '2027-12-15');
    });
  }

  testWidgets('an end date is dropped with the kind that had it, and can be cleared', (tester) async {
    final h = await open(tester);
    h.source!.next = [phoneFile('c.pdf')];
    Future<void> kind(String name) async {
      await tapVisible(tester, find.byKey(const Key('attachment-kind')));
      await tapVisible(tester, find.byKey(ValueKey('choice-$name')));
    }

    await tapVisible(tester, addButton);
    await kind('contract');
    await tapVisible(tester, find.byKey(const Key('attachment-ends')));
    await tester.tap(find.text('حسنًا'));
    await tester.pumpAndSettle();
    await tapVisible(tester, find.byKey(const Key('attachment-ends-clear')));
    expect(find.text(t('attachments.ends_none')), findsOneWidget);
    await tapVisible(tester, find.byKey(const Key('attachment-ends')));
    await tester.tap(find.text('حسنًا'));
    await tester.pumpAndSettle();
    await kind('invoice');
    await tapVisible(tester, from(FileOrigin.files));
    expect(sentField(uploads(h).single, 'expires_on'), isNull);
  });

  testWidgets('going back from the phone adds nothing; a refusal of the phone is explained', (tester) async {
    final h = await open(tester);
    await tapVisible(tester, addButton);
    await tapVisible(tester, from(FileOrigin.gallery));
    expect(from(FileOrigin.gallery), findsOneWidget, reason: 'the sheet stays');
    h.source!.error = const AttachmentSourceFailure(denied: true);
    await tapVisible(tester, from(FileOrigin.camera));
    expect(find.text(t('attachments.error.not_allowed')), findsOneWidget);
    h.source!.error = Exception('anything');
    await tapVisible(tester, from(FileOrigin.camera));
    expect(find.text(t('attachments.error.no_pick')), findsOneWidget);
    expect(uploads(h), isEmpty);
  });

  testWidgets('what the API surely refuses is not sent; the rest is, one after the other', (tester) async {
    final h = await open(tester);
    await addFiles(tester, h, [
      phoneFile('empty.jpg', size: 0),
      phoneFile('large.jpg', size: 11 * 1024 * 1024),
      phoneFile('old.doc'),
      phoneFile('no ending'),
      phoneFile('fine.png'),
    ]);
    expect(uploads(h).map(sentName), ['no ending', 'fine.png']);
    await scrollTo(tester, find.text(t('attachments.error.empty')));
    await scrollTo(tester, find.text(t('attachments.error.too_large', params: {'max': 10})));
    await scrollTo(tester, find.text(t('attachments.error.type')));
    expect(find.text(t('common.try_again')), findsNothing, reason: 'the same file fails again');
    await tapVisible(tester, button('attachments.remove', 'old.doc'));
    expect(find.text(t('attachments.error.type')), findsNothing);
  });

  testWidgets('a file the API refuses does not stop the next one', (tester) async {
    final h = await open(tester);
    h.api.on('POST /attachments', (request) {
      if (sentName(request) != 'b.pdf') {
        h.files = [...h.files, fileJson('n1', 'a.jpg')];
        return FakeApi.jsonResponse({'data': h.files.last}, 201);
      }
      return FakeApi.error(
        422,
        'validation_failed',
        'Check it.',
        fieldDetails('file', 'This type cannot be attached.'),
      );
    });
    await addFiles(tester, h, [phoneFile('b.pdf'), phoneFile('a.jpg')]);
    expect(uploads(h), hasLength(2));
    expect(find.text('This type cannot be attached.'), findsOneWidget);
    expect(find.text(t('common.try_again')), findsNothing);
    await scrollTo(tester, row('n1'));
  });

  group('limits have their own sentences, and the rest is not sent', () {
    testWidgets('the storage of the plan is full', (tester) async {
      final h = await open(tester);
      h.api.fails(
        'POST /attachments',
        429,
        'quota_exceeded',
        details: {'metric': 'storage_bytes', 'limit': 1, 'resets_on': null},
      );
      await addFiles(tester, h, [phoneFile('a.jpg'), phoneFile('b.jpg')]);
      expect(uploads(h), hasLength(1));
      expect(find.text(t('attachments.error.storage_full')), findsNWidgets(2));

      h.takesUploads();
      await tapVisible(tester, button('common.try_again', 'b.jpg'));
      expect(sentName(uploads(h).last), 'b.jpg');
      await scrollTo(tester, row('n2'));
      expect(find.text(t('attachments.error.storage_full')), findsOneWidget);
    });

    testWidgets('too many in a minute', (tester) async {
      final h = await open(tester);
      h.api.fails('POST /attachments', 429, 'rate_limited', details: {'retry_after': 40});
      await addFiles(tester, h, [phoneFile('a.jpg')]);
      expect(find.text(t('attachments.error.too_many_seconds', params: {'seconds': 40})), findsOneWidget);
    });
  });

  for (final (name, status, code, message, sentence) in [
    ('forbidden', 403, 'forbidden', '', 'error.forbidden'),
    ('a feature that is off', 403, 'module_disabled', '', 'error.module_disabled'),
    ('too large for the server', 413, 'payload_too_large', 'x', null),
    ('not stored', 503, 'service_unavailable', 'x', 'attachments.error.not_stored'),
  ]) {
    testWidgets('$name is said in words, and the file did not arrive', (tester) async {
      final h = await open(tester);
      h.api.fails('POST /attachments', status, code, message: message);
      await addFiles(tester, h, [phoneFile('a.jpg')]);
      expect(
        find.text(sentence == null ? t('attachments.error.too_large', params: {'max': 10}) : t(sentence)),
        findsOneWidget,
      );
      expect(h.api.sent('GET /dues/d1'), hasLength(1));
    });
  }

  group('after a lost connection', () {
    testWidgets('the list is loaded again first, and the person decides', (tester) async {
      final h = await open(tester);
      // The file arrives, the answer does not.
      h.api.on('POST /attachments', (request) {
        h.files = [fileJson('n1', 'a.jpg')];
        throw http.ClientException('lost');
      });
      await addFiles(tester, h, [phoneFile('a.jpg'), phoneFile('b.jpg')]);
      expect(uploads(h), hasLength(1), reason: 'nothing is sent by itself');
      expect(row('n1'), findsOneWidget);
      await scrollTo(tester, find.text(t('attachments.unsure')));
      expect(find.text(t('error.network')), findsOneWidget, reason: 'the second was never sent');

      await tapVisible(tester, button('attachments.remove', 'a.jpg'));
      h.takesUploads();
      await tapVisible(tester, button('common.try_again', 'b.jpg'));
      expect(uploads(h).map(sentName), ['a.jpg', 'b.jpg']);
      expect(find.text(t('error.network')), findsNothing);
    });

    testWidgets('no second try before the list could be loaded', (tester) async {
      final h = await open(tester);
      h.api.offline = true;
      await addFiles(tester, h, [phoneFile('a.jpg')]);
      expect(find.text(t('attachments.unchecked')), findsOneWidget);
      expect(button('attachments.send_again', 'a.jpg'), findsNothing);

      h.api.offline = false;
      await tapVisible(tester, button('attachments.load_list', 'a.jpg'));
      expect(find.text(t('attachments.unsure')), findsOneWidget);
      await tapVisible(tester, button('attachments.send_again', 'a.jpg'));
      await scrollTo(tester, row('n2'));
    });

    testWidgets('an answer that says nothing about the file counts as lost', (tester) async {
      final h = await open(tester);
      h.api.fails('POST /attachments', 502, 'server_error');
      await addFiles(tester, h, [phoneFile('a.jpg')]);
      expect(find.text(t('attachments.unsure')), findsOneWidget);
    });
  });

  group('while files are on their way', () {
    Future<(FilesHarness, Completer<http.Response>)> sending(WidgetTester tester) async {
      final h = await open(tester);
      final answer = Completer<http.Response>();
      h.api.on('POST /attachments', (_) => answer.future);
      h.source!.next = [phoneFile('a.jpg'), phoneFile('b.jpg')];
      await tapVisible(tester, addButton);
      await scrollTo(tester, from(FileOrigin.gallery));
      await tester.tap(from(FileOrigin.gallery));
      await tester.pump();
      await tester.pump(const Duration(seconds: 1));
      expect(find.text(t('attachments.sending')), findsOneWidget);
      expect(find.text(t('attachments.waiting')), findsOneWidget);
      return (h, answer);
    }

    Future<void> settle(WidgetTester tester) async {
      await tester.pump();
      await tester.pump(const Duration(seconds: 1));
    }

    testWidgets('leaving asks first', (tester) async {
      final (h, answer) = await sending(tester);
      await tester.tap(find.byType(BackButton));
      await settle(tester);
      await tester.tap(find.text(t('attachments.stay')));
      await settle(tester);
      expect(find.byType(RecordScreen), findsOneWidget);

      await tester.tap(find.byType(BackButton));
      await settle(tester);
      await tester.tap(find.text(t('attachments.leave')));
      await settle(tester);
      expect(find.byType(RecordScreen), findsNothing);
      answer.complete(FakeApi.jsonResponse({'data': fileJson('n1', 'a.jpg')}, 201));
      await tester.pumpAndSettle();
      expect(uploads(h), hasLength(1), reason: 'the second one stays behind');
      expect(h.container.read(attachmentChangesProvider), 1, reason: 'lists elsewhere still hear of the first');
    });

    testWidgets('scrolling them out of sight stops nothing', (tester) async {
      final (h, answer) = await sending(tester);
      await tester.drag(find.byType(ListView).hitTestable().last, const Offset(0, -2500));
      await settle(tester);
      h.takesUploads();
      answer.complete(FakeApi.jsonResponse({'data': fileJson('n1', 'a.jpg')}, 201));
      await tester.pumpAndSettle();
      expect(uploads(h).map(sentName), ['a.jpg', 'b.jpg']);
    });
  });

  group('before the record exists', () {
    Future<FilesHarness> form(WidgetTester tester, {FakeAttachmentSource? source}) async {
      final h = FilesHarness(source: source)..takesUploads();
      h.api.json('POST /dues', {
        'data': {'id': 'd1'},
      }, status: 201);
      await h.open(tester, const RecordForm());
      return h;
    }

    testWidgets('files wait, and go up once the record is there', (tester) async {
      final h = await form(tester, source: FakeAttachmentSource());
      await addFiles(tester, h, [phoneFile('a.jpg'), phoneFile('b.jpg'), phoneFile('c.zip')]);
      expect(uploads(h), isEmpty);
      await scrollTo(tester, find.text(t('attachments.error.type')));
      await tapVisible(tester, button('attachments.remove', 'b.jpg'));
      await tapVisible(tester, find.byKey(const Key('record-save')));
      expect(uploads(h).map(sentName), ['a.jpg']);
      expect(sentField(uploads(h).single, 'attachable_id'), 'd1');
      expect(find.byType(RecordForm), findsNothing, reason: 'all arrived: back where the form was opened');
      expect(tester.takeException(), isNull);
    });

    testWidgets('one that fails is tried again without saving the record twice', (tester) async {
      final h = await form(tester, source: FakeAttachmentSource());
      await addFiles(tester, h, [phoneFile('a.jpg')]);
      h.api.fails('POST /attachments', 503, 'service_unavailable');
      await tapVisible(tester, find.byKey(const Key('record-save')));
      expect(find.text(t('attachments.error.not_stored')), findsOneWidget);
      h.takesUploads();
      await tapVisible(tester, button('common.try_again', 'a.jpg'));
      expect(find.byType(RecordForm), findsNothing);
      expect(h.api.sent('POST /dues'), hasLength(1));
    });

    testWidgets('never go to another workspace, nor a second time after coming back', (tester) async {
      final h = await form(tester, source: FakeAttachmentSource());
      h.api.json('GET /me/workspaces', {
        'data': [workspaceJson(), workspaceJson(id: '01WSSHOP', name: 'Shop')],
      });
      h.container.invalidate(workspacesLoaderProvider);
      await tester.pumpAndSettle();
      await addFiles(tester, h, [phoneFile('a.jpg'), phoneFile('b.jpg')]);
      final answer = Completer<http.Response>();
      h.api.on('POST /attachments', (_) => answer.future);
      await scrollTo(tester, find.byKey(const Key('record-save')));
      await tester.tap(find.byKey(const Key('record-save')));
      await tester.pump();
      await tester.pump(const Duration(seconds: 1));
      expect(uploads(h), hasLength(1));

      for (final workspace in ['01WSSHOP', '01WSHOME']) {
        h.container.read(selectedWorkspaceIdProvider.notifier).set(workspace);
        await tester.pump();
        await tester.pump(const Duration(seconds: 1));
        expect(uploads(h), hasLength(1), reason: workspace);
        expect(find.text(t('attachments.left_workspace')), findsOneWidget);
      }
      answer.complete(FakeApi.jsonResponse({'data': fileJson('n1', 'a.jpg')}, 201));
      await tester.pumpAndSettle();
      expect(uploads(h), hasLength(1));
      await tapVisible(tester, find.byKey(const Key('attachments-done')));
      expect(find.byType(RecordForm), findsNothing);
    });

    testWidgets('or left behind', (tester) async {
      final h = await form(tester, source: FakeAttachmentSource());
      await addFiles(tester, h, [phoneFile('a.jpg')]);
      h.api.fails('POST /attachments', 503, 'service_unavailable');
      await tapVisible(tester, find.byKey(const Key('record-save')));
      await tapVisible(tester, find.byKey(const Key('attachments-done')));
      expect(find.byType(RecordForm), findsNothing);
    });

    testWidgets('without files the form saves as ever, and without a source nothing is offered', (tester) async {
      final h = await form(tester);
      expect(addButton, findsNothing);
      expect(find.text(t('attachments.title')), findsNothing);
      await tapVisible(tester, find.byKey(const Key('record-save')));
      expect(h.api.sent('POST /dues'), hasLength(1));
      expect(find.byType(RecordForm), findsNothing);
    });
  });
}
