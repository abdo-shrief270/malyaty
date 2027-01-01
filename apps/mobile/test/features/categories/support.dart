import 'package:flutter_test/flutter_test.dart';
import 'package:malyaty/app/app_strings.dart';
import 'package:malyaty/features/categories/categories_feature.dart';
import 'package:malyaty/features/categories/l10n/strings_ar.dart';
import 'package:malyaty/features/categories/l10n/strings_en.dart';
import 'package:material_ui/material_ui.dart';

import '../../support/fakes.dart';
import '../../support/fixtures.dart';
import '../../support/harness.dart';

const allCategoryRights = [
  'categories.view',
  'categories.create',
  'categories.update',
  'categories.delete',
  'categories.manage',
];

/// The string for [key], the shell's or the feature's.
String t(String key, {String language = 'ar', Map<String, Object?> params = const {}}) =>
    AppStrings(Locale(language), const {'ar': categoriesAr, 'en': categoriesEn}).t(key, params);

Map<String, dynamic> categoryJson(
  String id,
  String name, {
  String? parent,
  String kind = 'expense',
  String? icon,
  String? color,
  String? group,
  String? system,
  bool counted = true,
  bool archived = false,
  bool can = true,
  bool? canArchive,
}) => {
  'id': id,
  'parent_id': parent,
  'kind': kind,
  'name': name,
  'icon': icon,
  'color': color,
  'budget_group': group,
  'system_key': system,
  'is_counted': counted,
  'is_archived': archived,
  'sort': 0,
  'can': {'update': can, 'archive': canArchive ?? (can && system == null), 'delete': can && system == null},
  'created_at': '2026-12-01T10:00:00Z',
};

/// [can] false is what a viewer gets: nothing may be changed.
Map<String, dynamic> categoriesJson({bool can = true}) => {
  'data': [
    categoryJson('food', 'الطعام', icon: 'utensils', color: '#C2410C', group: 'needs', can: can),
    categoryJson(
      'groceries',
      'بقالة',
      parent: 'food',
      icon: 'shopping-cart',
      color: '#C2410C',
      group: 'needs',
      can: can,
    ),
    categoryJson('cafes', 'مقاهٍ', parent: 'food', icon: 'coffee', color: '#C2410C', group: 'wants', can: can),
    categoryJson('sweets', 'حلويات', parent: 'food', archived: true, can: can),
    categoryJson('home', 'البيت', icon: 'house', color: '#1D55E8', group: 'needs', can: can),
    categoryJson('old', 'سيارة قديمة', icon: 'from-the-future', archived: true, can: can),
    categoryJson('parts', 'قطع غيار', parent: 'old', archived: true, can: can),
    categoryJson(
      'fees',
      'رسوم البنوك',
      icon: 'landmark',
      color: '#525E76',
      group: 'needs',
      system: 'bank_fees',
      can: can,
    ),
    categoryJson('salary', 'الراتب', kind: 'income', icon: 'banknote', color: '#0B6B45', can: can),
  ],
};

Map<String, dynamic> tagJson(String id, String name, {bool update = true, bool delete = true}) => {
  'id': id,
  'name': name,
  'can': {'update': update, 'delete': delete},
  'created_at': '2026-12-01T10:00:00Z',
};

Map<String, dynamic> tagsJson(List<Map<String, dynamic>> tags, {String? next}) => {
  'data': tags,
  'meta': {'next_cursor': next},
};

/// A harness with this feature and an API that knows categories and tags.
Harness categoriesHarness({String language = 'ar', List<String> permissions = allCategoryRights}) {
  final h = Harness(language: language, features: [categoriesFeature]);
  h.api
    ..json('GET /me/capabilities', capabilitiesJson(permissions: permissions))
    ..json('GET /categories', categoriesJson(can: permissions.contains('categories.manage')))
    ..json('GET /tags', tagsJson([tagJson('t1', 'المدرسة'), tagJson('t2', 'الساحل')]));
  return h;
}

final moreTab = find.byKey(const ValueKey('nav-\u0000more'));

/// Starts the app and opens "Categories and tags".
Future<Harness> openCategories(
  WidgetTester tester, {
  String language = 'ar',
  List<String> permissions = allCategoryRights,
  bool small = true,
  void Function(FakeApi api)? prepare,
}) async {
  final h = categoriesHarness(language: language, permissions: permissions);
  prepare?.call(h.api);
  await h.pump(tester, small: small);
  await tester.tap(moreTab);
  await tester.pumpAndSettle();
  await tapVisible(tester, find.byKey(const Key('more-categories')));
  return h;
}

Finder category(String id) => find.byKey(ValueKey('category-$id'));

/// Opens the main category [parent] and then the form of [id] inside it.
Future<void> openInside(WidgetTester tester, String parent, String id) async {
  await tapVisible(tester, find.byKey(ValueKey('category-open-$parent')));
  await tapVisible(tester, category(id));
}

/// Types a search and waits for the pause after which the API is asked.
Future<void> search(WidgetTester tester, String key, String value) async {
  await scrollTo(tester, find.byKey(Key(key)));
  await type(tester, key, value);
  await tester.pump(const Duration(milliseconds: 400));
  await tester.pumpAndSettle();
}
