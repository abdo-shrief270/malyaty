import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../core/api/api_client.dart';
import '../../../core/api/json.dart';
import '../../../core/session/session_providers.dart';
import '../domain/ai_consent.dart';

/// The agreement of packages/contracts/openapi/ai.yaml. It belongs to the user and not to a workspace.
class AiApi {
  const AiApi(this._api);

  final ApiClient _api;

  static const _consent = '/me/ai/consent';

  Future<AiConsent> show() async => _read(await _api.get('/me/ai', workspace: false));

  /// [version] is that of the text the user saw.
  Future<AiConsent> agree(int version) async =>
      _read(await _api.put(_consent, body: {'version': version}, workspace: false));

  Future<AiConsent> withdraw() async => _read(await _api.delete(_consent, workspace: false));

  static AiConsent _read(Json json) => AiConsent.fromJson(asJson(json['data']));
}

final aiApiProvider = Provider<AiApi>((ref) => AiApi(ref.watch(apiClientProvider)));
