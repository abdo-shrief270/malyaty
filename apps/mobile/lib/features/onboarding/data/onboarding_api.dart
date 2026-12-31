import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../core/api/api_client.dart';
import '../../../core/api/idempotency_key.dart';
import '../../../core/api/json.dart';
import '../../../core/session/session_providers.dart';

/// The routes of packages/contracts/openapi/onboarding.yaml. They are requests of a user: there is no workspace yet.
class OnboardingApi {
  const OnboardingApi(this._api);

  final ApiClient _api;

  /// Makes the workspace with its accounts, all of it or nothing. The same [once] and body answer with the same one.
  Future<Workspace> complete(Json answers, IdempotencyKey once) async {
    final json = await _api.post('/onboarding/complete', body: answers, workspace: false, idempotency: once);
    return Workspace.fromJson(asJson(json['data']));
  }
}

final onboardingApiProvider = Provider<OnboardingApi>((ref) => OnboardingApi(ref.watch(apiClientProvider)));
