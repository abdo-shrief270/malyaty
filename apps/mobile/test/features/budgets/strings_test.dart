import 'dart:io';

import 'package:flutter_test/flutter_test.dart';
import 'package:malyaty/app/app_strings.dart';
import 'package:malyaty/app/feature_registry.dart';
import 'package:malyaty/features/budgets/budgets_feature.dart';
import 'package:malyaty/features/budgets/domain/budget.dart';
import 'package:malyaty/features/budgets/domain/plan_month.dart';
import 'package:malyaty/features/budgets/l10n/strings_ar.dart';
import 'package:malyaty/features/budgets/l10n/strings_en.dart';
import 'package:malyaty/features/budgets/presentation/parts.dart';
import 'package:malyaty/features/categories/categories_feature.dart' show BudgetGroup;

void main() {
  final contract = File('../../packages/contracts/openapi/budgets.yaml').readAsStringSync();

  test('the feature is registered', () => expect(featureRegistry, contains(budgetsFeature)));

  test('both languages have the same keys and placeholders, and take none of another feature or the shell', () {
    Set<String> placeholders(String text) => RegExp(r'\{(\w+)\}').allMatches(text).map((m) => m.group(1)!).toSet();
    expect(budgetsAr.keys.toSet(), budgetsEn.keys.toSet());
    final others = [
      AppStrings.values['ar']!,
      for (final feature in featureRegistry)
        if (feature != budgetsFeature) feature.strings['ar']!,
    ];
    for (final key in budgetsAr.keys) {
      expect(budgetsAr[key]!.trim(), isNotEmpty, reason: key);
      // One and two are said without the number.
      if (!RegExp(r'\.(one|two)$').hasMatch(key)) {
        expect(placeholders(budgetsAr[key]!), placeholders(budgetsEn[key]!), reason: key);
      }
      for (final other in others) {
        expect(other, isNot(contains(key)));
      }
    }
  });

  test('every key the code uses exists, and every string is used', () {
    final sources = [
      for (final file in Directory('lib/features/budgets').listSync(recursive: true).whereType<File>())
        if (file.path.endsWith('.dart') && !file.path.contains('l10n')) file.readAsStringSync(),
    ].join('\n');
    const permissions = {'budgets.view', 'budgets.create', 'budgets.update', 'budgets.manage'};
    const notStrings = {'budgets.home', 'budgets.yaml', 'budgets.limits.per_day'};
    final used = RegExp(r"'(budgets(?:\.[a-z0-9_]+)+)'").allMatches(sources).map((m) => m.group(1)!).toSet();
    final made = {
      'nav.budgets',
      'home.widget.budgets',
      for (final form in ['one', 'two', 'few', 'many', 'other']) 'budgets.limits.per_day.$form',
      for (final month in MonthIs.values) 'budgets.limits.left_${month.name}',
      for (final group in BudgetGroup.values) 'budgets.groups.${group.name}',
      for (final period in BudgetPeriod.values) 'budgets.projects.periods.${period.name}',
      for (final scope in LimitScope.values)
        for (final part in const [
          'title',
          'add_title',
          'added',
          'empty',
          'unnamed',
          'names_failed',
          'one',
          'missing',
          'pick',
        ])
          'budgets.${scope.words}.$part',
      for (final way in BudgetMode.ways)
        for (final part in ['title', 'text']) 'budgets.ways.${way.api}.$part',
      ...budgetCodes.values,
    };
    final known = budgetsAr.keys.toSet();
    expect(known, containsAll(made));
    expect(used.difference(known).difference(permissions).difference(notStrings), isEmpty);
    expect(known.where((k) => !used.contains(k) && !made.contains(k) && !k.startsWith('activity.action.')), isEmpty);
  });

  test('every refusal of the contract has a sentence', () {
    final codes = RegExp('`(budget_[a-z_]+)`').allMatches(contract).map((m) => m.group(1)!).toSet();
    // The group of a category is a field.
    expect(budgetCodes.keys.toSet(), codes.difference({'budget_group'}));
  });

  test('the ways are those of the contract', () {
    final modes = RegExp(r'BudgetMode:[\s\S]*?enum: \[([^\]]+)\]').firstMatch(contract)!.group(1)!.split(', ');
    expect(BudgetMode.values.map((mode) => mode.api).toSet(), modes.toSet());
  });
}
