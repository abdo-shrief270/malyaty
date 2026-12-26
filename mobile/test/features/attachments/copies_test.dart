import 'dart:async';

import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:malyaty/app/lock/lock_screen.dart';
import 'package:malyaty/core/session/session_providers.dart';
import 'package:malyaty/features/attachments/attachments_feature.dart';
import 'package:material_ui/material_ui.dart';

import '../../support/fakes.dart';
import '../../support/fixtures.dart';
import '../../support/harness.dart';
import 'support.dart';

/// When the phone's copies of picked files are deleted, and that nothing picked is lost behind the app lock.
void main() {
  late List<String> deleted;
  setUp(() => deleted = []);

  PhoneFile file(String name, {int size = 2048}) => phoneFile(name, size: size, deleted: deleted);
  Finder button(String key, String name) => find.byKey(ValueKey('$key-$name'));

  Future<FilesHarness> open(WidgetTester tester, Widget screen) async {
    final h = FilesHarness(source: FakeAttachmentSource())..takesUploads();
    h.api.json('POST /dues', {
      'data': {'id': 'd1'},
    }, status: 201);
    await h.open(tester, screen);
    return h;
  }

  /// Taps the gallery while the phone's own screen stays open.
  Future<Completer<void>> startPicking(WidgetTester tester, FilesHarness h, List<PhoneFile> files) async {
    final busy = h.source!.busy = Completer<void>();
    h.source!.next = files;
    await tapVisible(tester, addButton);
    await tapVisible(tester, from(FileOrigin.gallery));
    return busy;
  }

  group('on a record a copy is deleted', () {
    testWidgets('when its file arrived', (tester) async {
      final h = await open(tester, const RecordScreen());
      await addFiles(tester, h, [file('a.jpg'), file('b.jpg')]);
      expect(deleted, ['a.jpg', 'b.jpg']);
    });

    testWidgets('at once when it is never sent, and otherwise when it is given up', (tester) async {
      final h = await open(tester, const RecordScreen());
      h.api.fails('POST /attachments', 503, 'service_unavailable');
      await addFiles(tester, h, [file('a.jpg'), file('old.doc'), file('b.jpg')]);
      expect(deleted, ['old.doc'], reason: 'the others can be tried again');
      await tapVisible(tester, button('attachments.remove', 'a.jpg'));
      expect(deleted, ['old.doc', 'a.jpg']);
      await goBack(tester);
      expect(deleted, ['old.doc', 'a.jpg', 'b.jpg'], reason: 'left behind');
    });

    testWidgets('after leaving, but not under a file on its way', (tester) async {
      final h = await open(tester, const RecordScreen());
      final answer = Completer<http.Response>();
      h.api.on('POST /attachments', (_) => answer.future);
      h.source!.next = [file('a.jpg'), file('b.jpg')];
      await tapVisible(tester, addButton);
      await scrollTo(tester, from(FileOrigin.gallery));
      await tester.tap(from(FileOrigin.gallery));
      for (final tap in [null, find.byType(BackButton), find.text(t('attachments.leave'))]) {
        if (tap != null) await tester.tap(tap);
        await tester.pump();
        await tester.pump(const Duration(seconds: 1));
      }
      expect(find.byType(RecordScreen), findsNothing);
      expect(deleted, ['b.jpg']);
      answer.complete(FakeApi.jsonResponse({'data': fileJson('n1', 'a.jpg')}, 201));
      await tester.pumpAndSettle();
      expect(deleted, ['b.jpg', 'a.jpg']);
    });
  });

  group('on a form a copy is deleted', () {
    testWidgets('when it is removed or refused, and when the form is left', (tester) async {
      final h = await open(tester, const RecordForm());
      await addFiles(tester, h, [file('a.jpg'), file('b.jpg'), file('huge.jpg', size: 11 * 1024 * 1024)]);
      expect(deleted, ['huge.jpg']);
      await tapVisible(tester, button('attachments.remove', 'a.jpg'));
      expect(deleted, ['huge.jpg', 'a.jpg']);
      await goBack(tester);
      expect(deleted, ['huge.jpg', 'a.jpg', 'b.jpg']);
    });

    testWidgets('once it arrived, or when the person goes on without it', (tester) async {
      final h = await open(tester, const RecordForm());
      await addFiles(tester, h, [file('a.jpg'), file('b.jpg')]);
      h.api.on('POST /attachments', (request) {
        if (sentName(request) == 'a.jpg') return FakeApi.jsonResponse({'data': fileJson('n1', 'a.jpg')}, 201);
        return FakeApi.error(503, 'service_unavailable', 'x');
      });
      await tapVisible(tester, find.byKey(const Key('record-save')));
      expect(deleted, ['a.jpg']);
      await tapVisible(tester, find.byKey(const Key('attachments-done')));
      expect(deleted, ['a.jpg', 'b.jpg']);
    });

    testWidgets('in another workspace', (tester) async {
      final h = await open(tester, const RecordForm());
      h.api.json('GET /me/workspaces', {
        'data': [workspaceJson(), workspaceJson(id: '01WSSHOP', name: 'Shop')],
      });
      h.container.invalidate(workspacesLoaderProvider);
      await tester.pumpAndSettle();
      await addFiles(tester, h, [file('a.jpg')]);
      h.container.read(selectedWorkspaceIdProvider.notifier).set('01WSSHOP');
      await tester.pumpAndSettle();
      expect(deleted, ['a.jpg']);
    });

    testWidgets('not when the field is scrolled out of sight', (tester) async {
      final h = await open(tester, const _LongForm());
      await addFiles(tester, h, [file('a.jpg')]);
      await tester.drag(find.byType(ListView).hitTestable().last, const Offset(0, -4000));
      await tester.pumpAndSettle();
      expect(deleted, isEmpty);
      await scrollTo(tester, button('attachments.remove', 'a.jpg'));
    });
  });

  testWidgets('the sheet says that files are being prepared, and drops them when it was closed', (tester) async {
    final h = await open(tester, const RecordScreen());
    final busy = await startPicking(tester, h, [file('a.jpg')]);
    expect(find.text(t('attachments.preparing')), findsOneWidget);
    await tapVisible(tester, find.byKey(const Key('attachment-kind')));
    expect(find.byKey(const ValueKey('choice-warranty')), findsNothing, reason: 'nothing opens above the sheet');
    Navigator.of(tester.element(from(FileOrigin.gallery))).pop();
    await tester.pumpAndSettle();
    busy.complete();
    await tester.pumpAndSettle();
    expect(deleted, ['a.jpg']);
    expect(find.byType(RecordScreen), findsOneWidget);
    expect(h.api.sent('POST /attachments'), isEmpty);
  });

  group('the app lock while the camera or the gallery is in front', () {
    Future<(FilesHarness, Completer<void>)> away(WidgetTester tester) async {
      final h = FilesHarness(source: FakeAttachmentSource())
        ..takesUploads()
        ..lockWith('1234', timeoutSeconds: 0);
      await h.open(tester, const RecordForm(), small: false, pin: '1234');
      await addFiles(tester, h, [file('first.jpg')]);
      final busy = await startPicking(tester, h, [file('second.jpg')]);
      await background(tester);
      h.now = h.now.add(const Duration(minutes: 5));
      return (h, busy);
    }

    for (final late in [false, true]) {
      testWidgets('loses neither the form nor the files (${late ? 'after' : 'before'} the PIN)', (tester) async {
        final (_, busy) = await away(tester);
        if (!late) busy.complete();
        await foreground(tester);
        expect(find.byType(LockScreen), findsOneWidget);
        await enterPin(tester, '1234');
        if (late) {
          busy.complete();
          await tester.pumpAndSettle();
        }
        expect(find.byType(LockScreen), findsNothing);
        expect(find.byType(RecordForm), findsOneWidget);
        await scrollTo(tester, button('attachments.remove', 'first.jpg'));
        await scrollTo(tester, button('attachments.remove', 'second.jpg'));
        expect(deleted, isEmpty);
      });
    }

    testWidgets('signing out there deletes all of them', (tester) async {
      final (h, busy) = await away(tester);
      await foreground(tester);
      unawaited(h.container.read(sessionProvider.notifier).signOut());
      await tester.pumpAndSettle();
      busy.complete();
      await tester.pumpAndSettle();
      expect(deleted, unorderedEquals(['first.jpg', 'second.jpg']));
    });
  });
}

/// The field at the top of a form with much below it.
class _LongForm extends StatefulWidget {
  const _LongForm();

  @override
  State<_LongForm> createState() => _LongFormState();
}

class _LongFormState extends State<_LongForm> {
  List<ChosenFile> _files = const [];

  @override
  Widget build(BuildContext context) => Scaffold(
    body: ListView(
      children: [
        AttachmentFilesField(files: _files, onChanged: (files) => setState(() => _files = files)),
        for (var i = 0; i < 20; i++) const SizedBox(height: 300),
      ],
    ),
  );
}
