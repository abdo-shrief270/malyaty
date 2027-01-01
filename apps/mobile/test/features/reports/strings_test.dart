import 'dart:io';

import 'package:flutter_test/flutter_test.dart';
import 'package:malyaty/app/app_strings.dart';
import 'package:malyaty/app/feature_registry.dart';
import 'package:malyaty/features/reports/domain/report_query.dart';
import 'package:malyaty/features/reports/l10n/strings_ar.dart';
import 'package:malyaty/features/reports/l10n/strings_en.dart';
import 'package:malyaty/features/reports/reports_feature.dart';

void main() {
  test('the feature is registered under the keys of the manifest', () {
    expect(featureRegistry, contains(reportsFeature));
    final manifest = File('../api/app/Modules/Reports/module.php').readAsStringSync();
    for (final key in [...reportsFeature.screens.keys, ...reportsFeature.homeWidgets.keys]) {
      expect(manifest, contains("'$key'"));
    }
    expect(reportsFeature.homeWidgets, hasLength(2));
  });

  test('both languages have the same keys and placeholders, and take none of another feature or the shell', () {
    Set<String> placeholders(String text) => RegExp(r'\{(\w+)\}').allMatches(text).map((m) => m.group(1)!).toSet();
    expect(reportsAr.keys.toSet(), reportsEn.keys.toSet());
    final others = [
      AppStrings.values['ar']!,
      for (final feature in featureRegistry)
        if (feature != reportsFeature) feature.strings['ar']!,
    ];
    for (final key in reportsAr.keys) {
      expect(reportsAr[key]!.trim(), isNotEmpty, reason: key);
      expect(placeholders(reportsAr[key]!), placeholders(reportsEn[key]!), reason: key);
      for (final other in others) {
        expect(other, isNot(contains(key)));
      }
    }
  });

  test('every key the code uses exists, and every string is used', () {
    final sources = Directory('lib/features/reports')
        .listSync(recursive: true)
        .whereType<File>()
        .where((f) => f.path.endsWith('.dart') && !f.path.contains('l10n'))
        .map((f) => f.readAsStringSync())
        .join('\n');
    final all = {
      ...AppStrings.values['ar']!.keys,
      for (final feature in featureRegistry) ...feature.strings['ar']!.keys,
    };
    final said = RegExp(r"\bt\(\s*'([a-z0-9_.A-Z]+)'").allMatches(sources).map((m) => m.group(1)!).toSet();
    expect(said.difference(all), isEmpty);

    // Put together at run time.
    const comparisons = ['less', 'more', 'same', 'nothing'];
    final made = [
      for (final widget in reportsFeature.homeWidgets.keys) 'home.widget.$widget',
      for (final interval in ReportInterval.values) ...[
        'reports.view.trend_${interval.name}',
        'reports.interval.${interval.name}',
        'reports.picture.trend_${interval.name}',
      ],
      for (final kind in ['expense', 'income']) ...[
        'reports.kind.$kind',
        'reports.filter.category_$kind',
        'reports.${kind}_sum',
        'reports.${kind}_none',
        for (final how in comparisons) 'reports.compare.${kind}_$how',
      ],
      for (final how in comparisons) 'reports.widget.spent_$how',
      for (final name in ['account', 'tag', 'contact']) 'reports.filter.$name',
      for (final choice in PeriodChoice.values)
        if (choice != PeriodChoice.own) ...['reports.period.${choice.name}', 'reports.period.${choice.name}_in'],
      for (final how in ['more', 'less', 'even']) 'reports.trend_$how',
      for (final how in ['have', 'had']) ...['reports.flow.$how', 'reports.flow.${how}_below'],
      for (final line in [
        'start',
        'opening',
        'income',
        'expense',
        'loans_in',
        'loans_out',
        'moved_in',
        'moved_out',
        'rate',
        'rate_missing',
        'end',
        'end_over',
      ])
        'reports.flow.$line',
    ];
    expect(reportsAr.keys, containsAll(made));
    expect(reportsAr.keys.where((key) => !sources.contains("'$key'") && !made.contains(key)), isEmpty);
  });

  test('the values of the choices are those of the contract', () {
    final contract = File('../../packages/contracts/openapi/reports.yaml').readAsStringSync();
    for (final interval in ReportInterval.values) {
      expect(contract, contains(interval.name));
    }
    expect(contract, matches(RegExp(r'enum: \[month, week\]|enum: \[week, month\]')));
    for (final view in ReportView.values) {
      final query = ReportQuery(view: view, period: ReportPeriod.of(PeriodChoice.thisYear, '2026-12-22'));
      expect(contract, contains('${query.path}:'));
      for (final name in query.parameters.keys) {
        expect(contract, contains(name), reason: '${query.path} $name');
      }
    }
  });
}
