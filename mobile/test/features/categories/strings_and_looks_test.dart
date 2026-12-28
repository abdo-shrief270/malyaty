import 'dart:io';

import 'package:flutter_test/flutter_test.dart';
import 'package:malyaty/app/app_strings.dart';
import 'package:malyaty/app/feature_registry.dart';
import 'package:malyaty/features/categories/categories_feature.dart';
import 'package:malyaty/features/categories/l10n/strings_ar.dart';
import 'package:malyaty/features/categories/l10n/strings_en.dart';
import 'package:malyaty/features/categories/presentation/category_looks.dart';

void main() {
  test('the feature is registered', () => expect(featureRegistry, contains(categoriesFeature)));

  test('both languages have the same keys and placeholders, and take none of the shell', () {
    Set<String> placeholders(String text) => RegExp(r'\{(\w+)\}').allMatches(text).map((m) => m.group(1)!).toSet();
    expect(categoriesAr.keys.toSet(), categoriesEn.keys.toSet());
    for (final key in categoriesAr.keys) {
      expect(categoriesAr[key]!.trim(), isNotEmpty, reason: key);
      expect(placeholders(categoriesAr[key]!), placeholders(categoriesEn[key]!), reason: key);
      expect(AppStrings.values['ar'], isNot(contains(key)));
    }
  });

  test('every key the code uses exists, and every string is used', () {
    final sources = Directory('lib/features/categories')
        .listSync(recursive: true)
        .whereType<File>()
        .where((f) => f.path.endsWith('.dart') && !f.path.contains('l10n'))
        .map((f) => f.readAsStringSync())
        .join('\n');
    const permissions = {
      'categories.view',
      'categories.create',
      'categories.update',
      'categories.delete',
      'categories.manage',
    };
    final used = RegExp(r"'((?:categories|tags)(?:\.[a-z0-9_]+)+)'")
        .allMatches(sources)
        .map((m) => m.group(1)!)
        .toSet();
    // `categories.delete` is a string of the feature and a permission too.
    expect(used.difference(categoriesAr.keys.toSet()).difference(permissions), isEmpty);

    // Put together at run time.
    final made = [
      for (final tab in ['expense', 'income', 'tags']) 'categories.tab.$tab',
      for (final kind in CategoryKind.values) 'categories.kind.${kind.name}',
      for (final group in [for (final group in BudgetGroup.values) group.name, 'none']) ...[
        'categories.group.$group',
        'categories.group.${group}_help',
      ],
      for (final name in categoryIcons.keys) 'categories.icon.$name',
      for (final name in categoryColors.keys) 'categories.color.$name',
    ];
    expect(categoriesAr.keys, containsAll(made));
    final unused = categoriesAr.keys.where(
      (key) => !used.contains(key) && !made.contains(key) && !key.startsWith('activity.action.'),
    );
    expect(unused, isEmpty);
  });

  test('every icon and colour of the default categories is one the app offers', () {
    const support = '../api/app/Modules/Categories/Support';
    final sources = [
      for (final name in ['DefaultCategories', 'SystemCategories']) File('$support/$name.php').readAsStringSync(),
    ].join('\n');
    final icons = {
      ...RegExp("'icon' => '([^']+)'").allMatches(sources).map((m) => m.group(1)!),
      ...RegExp("self::[A-Z_]+ => '([a-z0-9-]+)'").allMatches(sources).map((m) => m.group(1)!),
      ...RegExp(r"defaults\.[^)]*?, '([a-z0-9-]+)', \$grey").allMatches(sources).map((m) => m.group(1)!),
    };
    expect(icons, hasLength(greaterThan(50)));
    expect(icons.difference(categoryIcons.keys.toSet()), isEmpty);
    final colors = RegExp("'(#[0-9A-F]{6})'").allMatches(sources).map((m) => m.group(1)!).toSet();
    expect(colors.difference(categoryColors.values.toSet()), isEmpty);
  });

  test('a colour that cannot be read is no colour', () {
    expect(parseCategoryColor('#0B6B45')?.toARGB32(), 0xFF0B6B45);
    for (final wrong in [null, '', 'red', '#FFF', '#GGGGGG']) {
      expect(parseCategoryColor(wrong), isNull);
    }
  });
}
