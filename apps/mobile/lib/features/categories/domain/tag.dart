import '../../../core/api/json.dart';

/// A tag as other modules carry it: `{ id, name }`. What the tag picker takes and returns.
class TagSummary {
  const TagSummary({required this.id, required this.name});

  factory TagSummary.fromJson(Json json) => TagSummary(id: asString(json['id']), name: asString(json['name']));

  final String id;
  final String name;
}

/// A tag of the workspace with what the caller may do with it (`Tag` in packages/contracts/openapi/categories.yaml).
class Tag extends TagSummary {
  const Tag({required super.id, required super.name, this.canUpdate = false, this.canDelete = false});

  factory Tag.fromJson(Json json) {
    final can = asJson(json['can']);
    return Tag(
      id: asString(json['id']),
      name: asString(json['name']),
      canUpdate: asBool(can['update']),
      canDelete: asBool(can['delete']),
    );
  }

  final bool canUpdate;

  /// False without `categories.manage` as soon as anything carries the tag.
  final bool canDelete;
}

/// The longest name the API takes, and the longest search.
const maxTagLength = 50;
