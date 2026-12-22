import '../api/api_client.dart';
import '../api/json.dart';
import 'capabilities.dart';
import 'workspace.dart';

/// The routes the shell itself needs to know where the user is: the workspace list, creating a workspace and the
/// capabilities of the current one (contracts/openapi/tenancy.yaml and entitlements.yaml).
class WorkspaceApi {
  const WorkspaceApi(this._api);

  final ApiClient _api;

  /// `GET /me/workspaces`: the raw answer, so it can be cached for display as it came.
  Future<Json> listRaw() => _api.get('/me/workspaces', workspace: false);

  /// `POST /workspaces`. The caller becomes the owner. The other settings take the user's defaults.
  Future<Workspace> create({required String type, required String name, String? baseCurrency}) async {
    final json = await _api.post(
      '/workspaces',
      body: {'type': type, 'name': name, 'base_currency': ?baseCurrency},
      workspace: false,
    );
    return Workspace.fromJson(asJson(json['data']));
  }

  /// `GET /me/capabilities` for the workspace of the header. The answer is the object itself, without `data`.
  Future<Json> capabilitiesRaw() => _api.get('/me/capabilities');

  static List<Workspace> parseList(Json json) => asJsonList(json['data']).map(Workspace.fromJson).toList();

  static Capabilities parseCapabilities(Json json, {bool fromCache = false}) =>
      Capabilities.fromJson(json, fromCache: fromCache);
}
