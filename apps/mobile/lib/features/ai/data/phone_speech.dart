import 'dart:async';

import 'package:flutter/foundation.dart';
import 'package:speech_to_text/speech_recognition_error.dart';
import 'package:speech_to_text/speech_to_text.dart';

import '../domain/speech.dart';

/// The speech recognition of the phone (`speech_to_text`): Google's or the maker's on Android, Apple's on an iPhone.
class PhoneSpeech implements Speech {
  final _phone = SpeechToText();

  /// The one that is listened to now. The package has one microphone and tells one listener.
  StreamController<String>? _session;
  bool _isStopped = false;
  Timer? _ending;

  /// The microphone of the last one is being closed. What the phone still says about it must not end the next one.
  Future<void>? _closing;

  /// Phones listen for a minute at the most.
  static const _longest = Duration(minutes: 1);
  static const _pause = Duration(seconds: 4);

  /// How long the last words may take after the microphone is closed.
  static const _lastWords = Duration(seconds: 3);

  @override
  Stream<String> listen(String language) {
    late final StreamController<String> session;
    session = StreamController<String>(
      onListen: () => _start(session, language),
      onCancel: () {
        if (_session != session) return;
        _forget();
        _closing = _phone.cancel();
      },
    );
    return session.stream;
  }

  @override
  Future<void> stop() async {
    if (_session == null) return;
    _isStopped = true;
    // Some phones say nothing more when nothing was said.
    _endSoon(_lastWords);
    await _phone.stop();
  }

  Future<void> _start(StreamController<String> session, String language) async {
    final before = _session;
    _forget();
    _session = session;
    _isStopped = false;
    if (before != null) {
      unawaited(before.close());
      _closing = _phone.cancel();
    }
    bool isCurrent() => _session == session && session.hasListener;
    final String? locale;
    try {
      await _closing;
      final isReady = await _phone.initialize(
        onError: _onError,
        onStatus: _onStatus,
        // A headset would need one more permission.
        options: [SpeechToText.androidNoBluetooth],
      );
      if (!isCurrent()) return;
      if (!isReady) return _fail(await _phone.hasPermission ? SpeechProblem.unavailable : SpeechProblem.refused);
      locale = await _localeOf(language);
    } on Exception {
      // Without a recognition service on the phone it throws.
      if (isCurrent()) _fail(SpeechProblem.unavailable);
      return;
    }
    if (!isCurrent()) return;
    if (locale == null) return _fail(SpeechProblem.unavailable);
    // While the phone was still asking for the permission.
    if (_isStopped) return _end();
    try {
      _endSoon(_longest + _lastWords);
      await _phone.listen(
        onResult: (result) {
          if (isCurrent() && result.recognizedWords.isNotEmpty) session.add(result.recognizedWords);
        },
        listenOptions: SpeechListenOptions(
          cancelOnError: true,
          listenMode: ListenMode.dictation,
          pauseFor: _pause,
          listenFor: _longest,
          localeId: locale,
        ),
      );
    } on Exception {
      if (isCurrent()) _fail(SpeechProblem.failed);
    }
  }

  /// An iPhone names every language it knows, and stays silent for another. Android does not name all of them, so what it
  /// is asked for is the language in the country the phone is set to.
  Future<String?> _localeOf(String language) async {
    final country = PlatformDispatcher.instance.locales
        .where((locale) => locale.languageCode == language && (locale.countryCode?.isNotEmpty ?? false))
        .firstOrNull
        ?.countryCode;
    final wanted = '$language-${country ?? (language == 'ar' ? 'EG' : 'US')}';
    if (defaultTargetPlatform != TargetPlatform.iOS) return wanted;
    return localeFrom([for (final locale in await _phone.locales()) locale.localeId], wanted);
  }

  /// [wanted], such as `ar-EG`, as [known] writes it. Else another country's way to speak the same language.
  @visibleForTesting
  static String? localeFrom(List<String> known, String wanted) {
    String plain(String id) => id.replaceAll('_', '-').toLowerCase();
    final language = '${wanted.split('-').first}-';
    return known.where((id) => plain(id) == wanted.toLowerCase()).firstOrNull ??
        known.where((id) => '${plain(id)}-'.startsWith(language)).firstOrNull;
  }

  void _onStatus(String status) {
    if (status == SpeechToText.doneStatus) {
      _end();
    } else if (status == SpeechToText.notListeningStatus) {
      _endSoon(_lastWords);
    }
  }

  void _onError(SpeechRecognitionError error) {
    switch (error.errorMsg) {
      // Nobody spoke, or nothing that was understood. That is no failure: the stream ends without words.
      case 'error_no_match' || 'error_speech_timeout' || 'error_retry' || 'error_request_cancelled':
        _end();
      case 'error_permission' || 'error_speech_recognizer_request_not_authorized' || 'error_speech_recognizer_disabled':
        _fail(SpeechProblem.refused);
      case 'error_language_not_supported' || 'error_language_unavailable' || 'error_assets_not_installed':
        _fail(SpeechProblem.unavailable);
      default:
        _fail(SpeechProblem.failed);
    }
  }

  void _endSoon(Duration after) {
    _ending?.cancel();
    if (_session != null) _ending = Timer(after, _end);
  }

  void _fail(SpeechProblem problem) {
    _session?.addError(SpeechFailure(problem));
    _end();
  }

  void _end() {
    final session = _session;
    _forget();
    unawaited(session?.close());
  }

  void _forget() {
    _ending?.cancel();
    _ending = null;
    _session = null;
  }
}
