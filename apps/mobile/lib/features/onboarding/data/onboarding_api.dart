import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../core/api/api_client.dart';
import '../../../core/api/idempotency_key.dart';
import '../../../core/api/json.dart';
import '../../../core/session/session_providers.dart';

/// The routes of packages/contracts/openapi/onboarding.yaml. They are requests of a user: there is no workspace yet.
class OnboardingApi {
  const OnboardingApi(this._api);

  final ApiClient _api;

  /// The API itself waits 40 seconds for Claude.
  static const _readingTime = Duration(seconds: 50);

  /// What Claude finds in [text] beside the [answers] so far. [question] is the one on the screen. Stores nothing.
  Future<Json> interpret({required String question, required String text, required Json answers}) async {
    final json = await _api.post(
      '/onboarding/interpret',
      body: {'question': question, 'text': text, 'answers': answers},
      workspace: false,
      timeout: _readingTime,
    );
    return asJson(json['data']);
  }

  /// Makes the workspace with its accounts, all of it or nothing. The same [once] and body answer with the same one.
  Future<Workspace> complete(Json answers, IdempotencyKey once) async {
    final json = await _api.post('/onboarding/complete', body: answers, workspace: false, idempotency: once);
    return Workspace.fromJson(asJson(json['data']));
  }
}

final onboardingApiProvider = Provider<OnboardingApi>((ref) => OnboardingApi(ref.watch(apiClientProvider)));
