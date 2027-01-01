import 'dart:async';
import 'dart:convert';

import 'package:flutter/services.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:malyaty/features/ai/data/phone_speech.dart';
import 'package:malyaty/features/ai/domain/speech.dart';

/// The native side of `speech_to_text`.
class _Phone {
  static const _channel = MethodChannel('plugin.csdcorp.com/speech_to_text');
  final calls = <MethodCall>[];

  /// The answer to `initialize`: whether the app may listen.
  Object isReady = true;

  void attach() => TestDefaultBinaryMessengerBinding.instance.defaultBinaryMessenger.setMockMethodCallHandler(
    _channel,
    (call) async {
      calls.add(call);
      return switch (call.method) {
        'initialize' => isReady is Exception ? throw isReady : isReady,
        'has_permission' => false,
        'listen' => true,
        _ => null,
      };
    },
  );

  Future<void> says(String method, Object argument) =>
      TestDefaultBinaryMessengerBinding.instance.defaultBinaryMessenger.handlePlatformMessage(
        _channel.name,
        const StandardMethodCodec().encodeMethodCall(MethodCall(method, argument)),
        (_) {},
      );

  Future<void> words(String words, {bool isLast = false}) => says(
    'textRecognition',
    jsonEncode({
      'alternates': [
        {'recognizedWords': words, 'confidence': 0.9},
      ],
      'resultType': isLast ? 2 : 0,
    }),
  );

  Future<void> error(String message) => says('notifyError', jsonEncode({'errorMsg': message, 'permanent': true}));

  int count(String method) => calls.where((call) => call.method == method).length;
}

void main() {
  TestWidgetsFlutterBinding.ensureInitialized();
  final phone = _Phone();
  // One for all, as in the app: the package tells one listener.
  final speech = PhoneSpeech();
  late List<Object> heard;

  /// Listens, and writes down the words, the failures and the end.
  Future<void> listen(WidgetTester tester, {String language = 'ar'}) async {
    heard = [];
    speech
        .listen(language)
        .listen(
          heard.add,
          onError: (Object error) => heard.add((error as SpeechFailure).problem),
          onDone: () => heard.add('end'),
        );
    await tester.pump();
  }

  setUp(() {
    phone
      ..calls.clear()
      ..isReady = true
      ..attach();
  });

  // First: once the phone said yes, the package does not ask it again.
  testWidgets('a phone that does not allow it, and one that cannot', (tester) async {
    phone.isReady = false;
    await listen(tester);
    expect(heard, [SpeechProblem.refused, 'end']);
    phone.isReady = PlatformException(code: 'recognizerNotAvailable');
    await listen(tester);
    expect(heard, [SpeechProblem.unavailable, 'end']);
    expect(phone.count('listen'), 0);
  });

  testWidgets('gives the words as they come, in the language of the app, and ends with the last', (tester) async {
    await listen(tester);
    expect((phone.calls.lastWhere((call) => call.method == 'listen').arguments as Map)['localeId'], 'ar-EG');
    await phone.says('notifyStatus', 'listening');
    await phone.words('دفعت');
    await phone.words('دفعت خمسين', isLast: true);
    await phone.says('notifyStatus', 'done');
    await tester.pump();
    expect(heard, ['دفعت', 'دفعت خمسين', 'end']);
    await tester.pump(const Duration(minutes: 2));
  });

  testWidgets('ends by itself when the phone says nothing more after it was stopped', (tester) async {
    await listen(tester, language: 'en');
    await phone.says('notifyStatus', 'listening');
    await speech.stop();
    await tester.pump(const Duration(seconds: 2));
    expect(heard, isEmpty);
    await tester.pump(const Duration(seconds: 2));
    expect(heard, ['end']);
    expect(phone.count('stop'), 1);
  });

  testWidgets('silence is no failure, a lost connection is one', (tester) async {
    await listen(tester);
    await phone.error('error_speech_timeout');
    await tester.pump();
    expect(heard, ['end']);
    await listen(tester);
    await phone.error('error_network');
    await tester.pump();
    expect(heard, [SpeechProblem.failed, 'end']);
    await tester.pump(const Duration(minutes: 2));
  });

  testWidgets('cancelling closes the microphone, and a late word of it is not heard', (tester) async {
    final words = <String>[];
    final first = speech.listen('ar').listen(words.add);
    await tester.pump();
    unawaited(first.cancel());
    await tester.pump();
    expect(phone.count('cancel'), 1);
    await listen(tester);
    await phone.words('جديد');
    await tester.pump();
    expect(words, isEmpty);
    expect(heard, ['جديد']);
    await tester.pump(const Duration(minutes: 2));
  });

  test('takes another country for the same language', () {
    expect(PhoneSpeech.localeFrom(['en-US', 'ar_SA'], 'ar-EG'), 'ar_SA');
    expect(PhoneSpeech.localeFrom(['ar_SA', 'ar_EG'], 'ar-EG'), 'ar_EG');
    expect(PhoneSpeech.localeFrom(['en-US'], 'ar-EG'), isNull);
  });
}
