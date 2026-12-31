import '../api/api_client.dart';
import '../api/json.dart';
import 'capabilities.dart';
import 'workspace.dart';

/// The routes the shell itself needs to know where the user is: the workspace list, creating a workspace and the
/// capabilities of the current one (packages/contracts/openapi/tenancy.yaml and entitlements.yaml).
class WorkspaceApi {
  const WorkspaceApi(this._api);

  final ApiClient _api;

  /// `GET /me/workspaces`: the raw answer, so it can be cached for display as it came.
  Future<Json> listRaw() => _api.get('/me/workspaces', workspace: false);

  /// `POST /workspaces`. The caller becomes the owner. What is left out takes the API's defaults; the base currency can
  /// never be changed afterwards.
  Future<Workspace> create({
    required String type,
    required String persona,
    required String name,
    String? baseCurrency,
    String? country,
    String? timezone,
  }) async {
    final json = await _api.post(
      '/workspaces',
      body: {
        'type': type,
        'persona': persona,
        'name': name,
        'base_currency': ?baseCurrency,
        'country': ?country,
        'timezone': ?timezone,
      },
      workspace: false,
    );
    return Workspace.fromJson(asJson(json['data']));
  }

  /// `PATCH /workspaces/{id}`: needs `tenancy.manage`. The type and the base currency never change, and [persona] only
  /// between `essentials` and `freelancer`.
  Future<Workspace> update(
    String id, {
    required String name,
    required String country,
    required String timezone,
    required String locale,
    String? persona,
  }) async {
    final json = await _api.patch(
      '/workspaces/$id',
      body: {'name': name, 'country': country, 'timezone': timezone, 'locale': locale, 'persona': ?persona},
    );
    return Workspace.fromJson(asJson(json['data']));
  }

  /// `DELETE /workspaces/{id}`: the owner only. `403 two_factor_required` asks for a fresh second factor first.
  Future<void> delete(String id) => _api.delete('/workspaces/$id');

  /// `GET /me/capabilities` for the workspace of the header. The answer is the object itself, without `data`.
  Future<Json> capabilitiesRaw() => _api.get('/me/capabilities');

  static List<Workspace> parseList(Json json) => asJsonList(json['data']).map(Workspace.fromJson).toList();

  static Capabilities parseCapabilities(Json json, {bool fromCache = false}) =>
      Capabilities.fromJson(json, fromCache: fromCache);
}
