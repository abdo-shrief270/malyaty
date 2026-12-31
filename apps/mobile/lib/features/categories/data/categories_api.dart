import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../core/api/api_client.dart';
import '../../../core/api/api_failure.dart';
import '../../../core/api/json.dart';
import '../../../core/session/session_providers.dart';
import '../domain/category.dart';
import '../domain/tag.dart';

/// The routes of packages/contracts/openapi/categories.yaml.
class CategoriesApi {
  const CategoriesApi(this._api);

  final ApiClient _api;

  // Categories ---------------------------------------------------------------------------------------------------

  /// Every category, archived ones too, as the API sent it: the display cache keeps the same text.
  Future<Json> listRaw() => _api.get('/categories');

  static List<Category> parseList(Json json) => asJsonList(json['data']).map(Category.fromJson).toList();

  Future<Category> create(Json body) async => _category(await _api.post('/categories', body: body));

  /// [changes] holds only what changes.
  Future<Category> update(String id, Json changes) async =>
      _category(await _api.patch('/categories/$id', body: changes));

  Future<void> delete(String id) => _api.delete('/categories/$id');

  /// [ids] names every category of one group, archived ones included.
  Future<void> reorder(List<String> ids) => _api.post('/categories/reorder', body: {'ids': ids});

  static Category _category(Json json) => Category.fromJson(_saved(json));

  /// What a write answers with. Without an id nobody knows what became of it: the same as no answer.
  static Json _saved(Json json) {
    final data = asJson(json['data']);
    return asString(data['id']).isEmpty ? throw const ServerFailure(code: 'unexpected_response') : data;
  }

  // Tags ---------------------------------------------------------------------------------------------------------

  /// One page, by name. [name] keeps the tags that contain it.
  Future<Json> tagsRaw({String name = '', String? cursor}) =>
      _api.get('/tags', query: {'limit': '50', 'cursor': cursor, if (name.isNotEmpty) 'filter[name]': name});

  static ({List<Tag> tags, String? nextCursor}) parseTags(Json json) => (
    tags: asJsonList(json['data']).map(Tag.fromJson).toList(),
    nextCursor: asStringOrNull(asJson(json['meta'])['next_cursor']),
  );

  Future<Tag> createTag(String name) async => Tag.fromJson(_saved(await _api.post('/tags', body: {'name': name})));

  Future<Tag> renameTag(String id, String name) async =>
      Tag.fromJson(_saved(await _api.patch('/tags/$id', body: {'name': name})));

  Future<void> deleteTag(String id) => _api.delete('/tags/$id');
}

final categoriesApiProvider = Provider<CategoriesApi>((ref) => CategoriesApi(ref.watch(apiClientProvider)));
