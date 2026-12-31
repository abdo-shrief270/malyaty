import 'package:flutter/widgets.dart' show Locale;
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:malyaty/app/app_strings.dart';
import 'package:malyaty/core/api/json.dart';
import 'package:malyaty/features/ai/l10n/strings_ar.dart';
import 'package:malyaty/features/ai/l10n/strings_en.dart';

import '../../support/fakes.dart';

/// `AiConsent` of packages/contracts/openapi/ai.yaml.
Json consentJson({bool available = true, bool agreed = false, int version = 1}) => {
  'is_available': available,
  'has_agreed': agreed,
  'agreed_at': agreed ? '2026-12-20T09:00:00Z' : null,
  'version': version,
};

/// The routes of ai.yaml on a [FakeApi].
class FakeClaude {
  FakeClaude(this.api, {bool available = true, bool agreed = false, int version = 1})
    : consent = consentJson(available: available, agreed: agreed, version: version) {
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
