import '../../../app/workspace/choice_screen.dart' show searchable;
import '../../../core/api/json.dart';
import '../../../core/text/digits.dart';

/// What a category is for. Its [name] is the API's value.
enum CategoryKind { expense, income }

/// What an expense is to the budget. Its [name] is the API's value.
enum BudgetGroup { needs, wants, savings }

/// A category of the workspace (`Category` in packages/contracts/openapi/categories.yaml).
class Category {
  const Category({
    required this.id,
    required this.kind,
    required this.name,
    this.parentId,
    this.icon,
    this.color,
    this.budgetGroup,
    this.systemKey,
    this.isCounted = true,
    this.isArchived = false,
    this.canUpdate = false,
    this.canArchive = false,
    this.canDelete = false,
  });

  factory Category.fromJson(Json json) {
    final can = asJson(json['can']);
    return Category(
      id: asString(json['id']),
      parentId: asStringOrNull(json['parent_id']),
      kind: json['kind'] == 'income' ? CategoryKind.income : CategoryKind.expense,
      name: asString(json['name']),
      icon: asStringOrNull(json['icon']),
      color: asStringOrNull(json['color']),
      budgetGroup: BudgetGroup.values.asNameMap()[json['budget_group']],
      systemKey: asStringOrNull(json['system_key']),
      // An answer kept on the phone from before there was such a thing has none.
      isCounted: json['is_counted'] != false,
      isArchived: asBool(json['is_archived']),
      canUpdate: asBool(can['update']),
      canArchive: asBool(can['archive']),
      canDelete: asBool(can['delete']),
    );
  }

  final String id;

  /// Null for a parent.
  final String? parentId;
  final CategoryKind kind;
  final String name;

  /// A Lucide name in kebab-case. Show it with `CategoryIcon`.
  final String? icon;

  /// `#RRGGBB`, for a dot or the tint of an icon only.
  final String? color;
  final BudgetGroup? budgetGroup;

  /// Set on the categories the app itself records in. Only their name and looks change here.
  final String? systemKey;

  /// False where money only changes hands, such as lent and paid back: neither income nor spending, and no choice in a
  /// picker.
  final bool isCounted;
  final bool isArchived;

  /// Also decides about restoring it.
  final bool canUpdate;
  final bool canArchive;
  final bool canDelete;

  bool get isSystem => systemKey != null;

  /// Whether there is anything to do with it at all.
  bool get hasActions => canUpdate || canArchive || canDelete;
}

/// A parent with its children, or a child that stands alone because its parent is not in the list.
class CategoryNode {
  const CategoryNode(this.category, this.children);

  final Category category;
  final List<Category> children;
}

/// Every category of the workspace, in the order to show them.
class CategoryList {
  const CategoryList(this.all, {this.fromCache = false});

  final List<Category> all;

  /// The last answer the phone saw, shown because the API could not be reached. Display only.
  final bool fromCache;

  Category? find(String? id) {
    if (id == null) return null;
    for (final category in all) {
      if (category.id == id) return category;
    }
    return null;
  }

  /// The children of [parentId], or with null the parents of [kind], archived ones included.
  List<Category> group(CategoryKind kind, String? parentId) => [
    for (final category in all)
      if (category.kind == kind && category.parentId == parentId) category,
  ];

  /// The tree of [kind] with only what [where] lets through and what matches [query]. A parent that matches brings all
  /// its children; a child that matches brings its parent.
  List<CategoryNode> tree(CategoryKind kind, {required bool Function(Category category) where, String query = ''}) {
    final shown = [
      for (final category in all)
        if (category.kind == kind && where(category)) category,
    ];
    final ids = {for (final category in shown) category.id};
    final wanted = searchKey(query);
    bool matches(Category category) => searchKey(category.name).contains(wanted);
    final nodes = <CategoryNode>[];
    for (final category in shown) {
      if (ids.contains(category.parentId)) continue;
      // Its parent was archived a moment ago and took it along: the next answer says so.
      if (category.parentId != null && !category.isArchived) continue;
      final children = [
        for (final child in shown)
          if (child.parentId == category.id) child,
      ];
      if (matches(category)) {
        nodes.add(CategoryNode(category, children));
      } else {
        final found = children.where(matches).toList();
        if (found.isNotEmpty) nodes.add(CategoryNode(category, found));
      }
    }
    return nodes;
  }
}

/// Text as names are compared here: like the shell's search, and with digits of any kind the same.
String searchKey(String text) => searchable(westernDigits(text.trim()));
