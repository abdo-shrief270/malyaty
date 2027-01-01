import 'dart:async';

import 'package:flutter/widgets.dart' show Locale;
import 'package:flutter_test/flutter_test.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_riverpod/misc.dart' show Override;
import 'package:http/http.dart' as http;
import 'package:malyaty/app/app_strings.dart';
import 'package:malyaty/app/feature.dart';
import 'package:malyaty/core/api/json.dart';
import 'package:malyaty/core/lock/pin_hasher.dart';
import 'package:malyaty/core/session/session_providers.dart';
import 'package:malyaty/core/storage/storage_providers.dart';
import 'package:malyaty/features/ai/ai_feature.dart';
import 'package:malyaty/features/ai/l10n/strings_ar.dart';
import 'package:malyaty/features/ai/l10n/strings_en.dart';

import '../../support/fakes.dart';
import '../../support/harness.dart';

/// `AiConsent` of packages/contracts/openapi/ai.yaml.
Json consentJson({
  bool available = true,
  bool agreed = false,
  bool agreedBefore = false,
  int version = claudeTextVersion,
}) => {
  'is_available': available,
  'has_agreed': agreed,
  'agreed_before': agreedBefore,
  'agreed_at': agreed ? '2026-12-20T09:00:00Z' : null,
  'version': version,
};

/// The routes of ai.yaml on a [FakeApi].
class FakeClaude {
  FakeClaude(
    this.api, {
    bool available = true,
    bool agreed = false,
    bool agreedBefore = false,
    int version = claudeTextVersion,
  }) : consent = consentJson(available: available, agreed: agreed, agreedBefore: agreedBefore, version: version) {
    api
      ..on('GET /me/ai', (_) => _answer())
      ..on('PUT /me/ai/consent', (_) => _set(agreed: true))
      ..on('DELETE /me/ai/consent', (_) => _set(agreed: false));
  }

  final FakeApi api;
  Json consent;

  http.Response _answer() => FakeApi.jsonResponse({'data': consent});
  http.Response _set({required bool agreed}) {
    consent = consentJson(agreed: agreed, version: consent['version'] as int);
    return _answer();
  }
}

/// The dots of `ClaudeThinking` turn for ever, which `pumpAndSettle` would wait for.
void standStill(WidgetTester tester) {
  tester.platformDispatcher.accessibilityFeaturesTestValue = const FakeAccessibilityFeatures(disableAnimations: true);
  addTearDown(tester.platformDispatcher.clearAccessibilityFeaturesTestValue);
}

String c(String key, {String language = 'ar', Map<String, Object?> params = const {}}) =>
    AppStrings(Locale(language), const {'ar': aiAr, 'en': aiEn}).t(key, params);

/// The phone's speech recognition. A test says what it hears.
class FakeSpeech implements Speech {
  StreamController<String>? _session;
  final languages = <String>[];
  int stopped = 0;

  /// The microphone is open.
  bool get isOpen => _session != null;

  @override
  Stream<String> listen(String language) {
    languages.add(language);
    final session = StreamController<String>(onCancel: () => _session = null);
    _session = session;
    return session.stream;
  }

  @override
  Future<void> stop() async {
    stopped++;
    await end();
  }

  void hear(String words) => _session!.add(words);

  void fail(SpeechProblem problem) => _session!.addError(SpeechFailure(problem));

  /// Not awaited to the end by `close`: that is done once the box has heard it.
  Future<void> end() async => unawaited(_session?.close());
}

/// The shell's harness with [speech] for the phone's, and what else a feature replaces.
class AiHarness extends Harness {
  AiHarness({this.speech, super.language, super.features = const [], this.overrides = const []});

  final FakeSpeech? speech;
  final List<Override> overrides;

  late final index = FeatureIndex(features.isEmpty ? [aiFeature] : features);

  // The shell's harness takes no overrides of a feature.
  @override
  ProviderContainer get container => _container;

  late final _container = ProviderContainer(
    retry: noRetry,
    overrides: [
      secureStoreProvider.overrideWithValue(secure),
      keyValueStoreProvider.overrideWithValue(prefs),
      httpClientProvider.overrideWithValue(api.client),
      deviceIdentityProvider.overrideWithValue(const FakeDeviceIdentity()),
      biometricAuthenticatorProvider.overrideWithValue(biometrics),
      pinHasherProvider.overrideWithValue(PinHasher(iterations: 2)),
      clockProvider.overrideWithValue(() => now),
      bootClockProvider.overrideWithValue(bootClock),
      deviceTimezoneProvider.overrideWithValue(timezone),
      featuresProvider.overrideWithValue(index),
      speechProvider.overrideWithValue(speech),
      ...overrides,
    ],
  );
}
