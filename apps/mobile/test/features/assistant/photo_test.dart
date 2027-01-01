import 'dart:convert';
import 'dart:io';

import 'package:flutter/services.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:image_picker_platform_interface/image_picker_platform_interface.dart';
import 'package:malyaty/features/assistant/data/phone_photos.dart';
import 'package:malyaty/features/assistant/domain/chat_photo.dart';
import 'package:malyaty/features/assistant/presentation/assistant_box.dart' show PhotoView;
import 'package:malyaty/features/attachments/attachments_feature.dart' show pictureEnding;

import '../../support/harness.dart';
import '../ai/support.dart';
import '../attachments/phone_test.dart' show FakeImages;
import '../attachments/support.dart' show photoWithPlace;
import 'support.dart';

Future<void> _pick(WidgetTester tester, PhotoOrigin origin) async {
  await tester.tap(key('claude-photo'));
  await tester.pumpAndSettle();
  await tester.tap(key('photo-${origin.name}'));
  await tester.pumpAndSettle();
}

final _preview = key('photo-preview');

void main() {
  testWidgets('sends a photo alone, and shows it in the chat', (tester) async {
    final h = AssistantHarness(photos: FakePhotos(photo: ChatPhoto(onePixel)));
    await h.open(tester, small: true);
    await _pick(tester, PhotoOrigin.camera);
    expect(h.photos!.asked, [PhotoOrigin.camera]);
    expect(_preview, findsOneWidget);
    await send(tester);

    final request = h.api.sent('POST /assistant/conversations').single;
    final body = latin1.decode(request.bodyBytes);
    expect(body, contains('name="photo"; filename="photo.jpg"'));
    expect(body, isNot(contains('name="text"')));
    expect(_preview, findsNothing);
    expect(find.byType(PhotoView), findsOneWidget);
    // It is here already.
    expect(h.api.sent('GET /assistant/messages/M1/photo'), isEmpty);
    expect(tester.takeException(), isNull);
  });

  testWidgets('fits over the keyboard of a small phone', (tester) async {
    final h = AssistantHarness(photos: FakePhotos(photo: ChatPhoto(onePixel)));
    await h.open(tester, small: true);
    await _pick(tester, PhotoOrigin.camera);
    tester.view.viewInsets = const FakeViewPadding(bottom: 280);
    await tester.pumpAndSettle();
    await write(tester, 'a long text about lunch ' * 12);
    expect(h.api.sent('POST /assistant/conversations'), hasLength(1));
    expect(tester.takeException(), isNull);
  });

  testWidgets('goes with the words, and both come back when they were not sent', (tester) async {
    final h = AssistantHarness(photos: FakePhotos(photo: ChatPhoto(onePixel)));
    await h.open(tester);
    await _pick(tester, PhotoOrigin.gallery);
    h.api.offline = true;
    await write(tester, 'lunch');
    expect(boxText(tester), 'lunch');
    expect(_preview, findsOneWidget);
    h.api.offline = false;
    await send(tester);
    final sent = h.api.sent('POST /assistant/conversations');
    expect(sent.last.headers['Idempotency-Key'], sent.first.headers['Idempotency-Key']);
    expect(latin1.decode(sent.last.bodyBytes), allOf(contains('name="text"'), contains('lunch')));
  });

  testWidgets('can be taken off again, and another one is another message', (tester) async {
    final h = AssistantHarness(photos: FakePhotos(photo: ChatPhoto(onePixel)));
    await h.open(tester);
    await _pick(tester, PhotoOrigin.gallery);
    h.api.offline = true;
    await write(tester, 'lunch');
    await tester.tap(key('photo-remove'));
    await tester.pumpAndSettle();
    expect(_preview, findsNothing);
    h.photos!.photo = ChatPhoto(Uint8List.fromList(onePixel));
    await _pick(tester, PhotoOrigin.gallery);
    h.api.offline = false;
    await send(tester);
    final sent = h.api.sent('POST /assistant/conversations');
    expect(sent.last.headers['Idempotency-Key'], isNot(sent.first.headers['Idempotency-Key']));
  });

  testWidgets('says why there is none', (tester) async {
    final h = AssistantHarness(photos: FakePhotos(problem: PhotoProblem.refused));
    await h.open(tester);
    await _pick(tester, PhotoOrigin.camera);
    expect(find.text(a('assistant.photo.refused')), findsOneWidget);
    h.photos!.problem = PhotoProblem.unreadable;
    await _pick(tester, PhotoOrigin.camera);
    expect(find.text(a('assistant.photo.unreadable')), findsOneWidget);
    // Going back says nothing.
    h.photos!.problem = null;
    await _pick(tester, PhotoOrigin.camera);
    expect(key('photo-problem'), findsNothing);
    expect(_preview, findsNothing);
  });

  testWidgets('a photo of before is loaded once, and again after a failure', (tester) async {
    final h = AssistantHarness();
    const route = 'GET /assistant/messages/M1/photo';
    h.api.fails(route, 500, 'server_error');
    await h.openEarlier(tester, [
      messageJson('M1', isMine: true, hasPhoto: true),
      messageJson('M2', status: 'failed', error: 'unavailable'),
    ]);
    expect(key('photo-again'), findsOneWidget);
    h.api.on(route, (_) => pictureResponse);
    await tapVisible(tester, key('photo-again'));
    expect(find.byType(PhotoView), findsOneWidget);

    // Asking again takes the photo along.
    await tapVisible(tester, find.text(text('common.try_again')));
    final body = latin1.decode(h.api.sent('POST /assistant/conversations/C1/messages').single.bodyBytes);
    expect(body, contains('name="photo"'));
    expect(h.api.sent(route), hasLength(2));
  });

  testWidgets('no button without a camera, and speaking puts words into the box', (tester) async {
    final speech = FakeSpeech();
    final h = AssistantHarness(speech: speech);
    h.prefs.values['claude.voice_told'] = '1';
    await h.open(tester);
    expect(key('claude-photo'), findsNothing);
    await tester.tap(key('claude-voice'));
    await tester.pump();
    speech.hear('lunch 90');
    await speech.end();
    await tester.pumpAndSettle();
    expect(boxText(tester), 'lunch 90');
    expect(h.api.sent('POST /assistant/conversations'), isEmpty);
  });

  group('the photo of the phone', () {
    late FakeImages images;
    late Directory folder;
    var deleted = 0;
    final photos = PhonePhotos(prepare: () async {}, deleteCopies: () async => deleted++);

    setUp(() {
      ImagePickerPlatform.instance = images = FakeImages();
      folder = Directory.systemTemp.createTempSync('assistant_test');
      deleted = 0;
    });
    tearDown(() => folder.deleteSync(recursive: true));

    String write(List<int> bytes) => (File('${folder.path}/a.jpg')..writeAsBytesSync(bytes)).path;

    test('is 2,000 pixels at most, and does not say where it was taken', () async {
      images.next = () => [write(photoWithPlace)];
      final photo = await photos.pick(PhotoOrigin.camera);
      final asked = images.camera!;
      expect((asked.maxWidth, asked.maxHeight, asked.requestFullMetadata), (2000, 2000, false));
      expect(images.sources, [ImageSource.camera]);
      expect(pictureEnding(photo!.bytes), 'jpg');
      expect(latin1.decode(photo.bytes), isNot(contains('Secret')));
      expect(deleted, 1);
    });

    test('nothing chosen, refused, no picture, too big', () async {
      images.next = () => [];
      expect(await photos.pick(PhotoOrigin.gallery), isNull);

      Matcher fails(PhotoProblem problem) => throwsA(isA<PhotoFailure>().having((f) => f.problem, 'problem', problem));
      images.next = () => [write(utf8.encode('text'))];
      await expectLater(photos.pick(PhotoOrigin.gallery), fails(PhotoProblem.unreadable));
      images.next = () => [
        write([...photoWithPlace, ...Uint8List(ChatPhoto.maxBytes)]),
      ];
      await expectLater(photos.pick(PhotoOrigin.gallery), fails(PhotoProblem.unreadable));
      images.error = PlatformException(code: 'camera_access_denied');
      await expectLater(photos.pick(PhotoOrigin.camera), fails(PhotoProblem.refused));
      images.error = PlatformException(code: 'no_available_camera');
      await expectLater(photos.pick(PhotoOrigin.camera), fails(PhotoProblem.unreadable));
      expect(deleted, 5);
    });
  });
}
