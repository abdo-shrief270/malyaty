import 'dart:io';

import 'package:flutter_test/flutter_test.dart';
import 'package:malyaty/app/app_strings.dart';
import 'package:malyaty/app/feature_registry.dart';
import 'package:malyaty/features/forecast/domain/chart.dart';
import 'package:malyaty/features/forecast/forecast_feature.dart';
import 'package:malyaty/features/forecast/l10n/strings_ar.dart';
import 'package:malyaty/features/forecast/l10n/strings_en.dart';

void main() {
  test('the feature is registered', () => expect(featureRegistry, contains(forecastFeature)));

  test('both languages have the same keys and placeholders, and take none of another feature or the shell', () {
    Set<String> placeholders(String text) => RegExp(r'\{(\w+)\}').allMatches(text).map((m) => m.group(1)!).toSet();
    expect(forecastAr.keys.toSet(), forecastEn.keys.toSet());
    final others = [
      AppStrings.values['ar']!,
      for (final feature in featureRegistry)
        if (feature != forecastFeature) feature.strings['ar']!,
    ];
    for (final key in forecastAr.keys) {
      expect(forecastAr[key]!.trim(), isNotEmpty, reason: key);
      // One and two are said without the number.
      if (!RegExp(r'\.(one|two)$').hasMatch(key)) {
        expect(placeholders(forecastAr[key]!), placeholders(forecastEn[key]!), reason: key);
      }
      for (final other in others) {
        expect(other, isNot(contains(key)));
      }
    }
  });

  test('every key the code uses exists, and every string is used', () {
    final sources = [
      for (final file in Directory('lib/features/forecast').listSync(recursive: true).whereType<File>())
        if (file.path.endsWith('.dart') && !file.path.contains('l10n')) file.readAsStringSync(),
    ].join('\n');
    String contract(String name) => File('../../packages/contracts/openapi/$name.yaml').readAsStringSync();
    Set<String> enumIn(String text, String pattern) =>
        RegExp('$pattern.*?enum: \\[([^\\]]+)\\]', dotAll: true).firstMatch(text)!.group(1)!.split(', ').toSet();
    const permissions = {'forecast.view', 'planning.view', 'planning.create'};
    const notStrings = {
      'forecast.settings',
      'forecast.when.in',
      'forecast.lowest.before',
      'forecast.yaml',
      'forecast.dart',
      'planning.yaml',
    };
    const counts = ['one', 'two', 'few', 'many', 'other'];
    final used = RegExp(r"'((?:forecast|planning)(?:\.[a-z0-9_]+)+)'")
        .allMatches(sources)
        .map((m) => m.group(1)!)
        .toSet();
    final groups = enumIn(contract('forecast'), 'ForecastGroup:');
    final reasons = enumIn(contract('planning'), r'item_missing`?.*?reason:');
    expect(groups, contains('gameya'));
    final made = {
      'nav.forecast',
      for (final widget in forecastFeature.homeWidgets.keys)
        if (!widget.contains('.')) 'home.widget.$widget',
      for (final span in [3, 6, 12]) 'forecast.spans.$span',
      for (final unit in ChartUnit.values) 'forecast.chart.unit.${unit.name}',
      for (final preset in ['purchase', 'monthly', 'repeating']) 'planning.presets.$preset',
      for (final preset in ['purchase', 'monthly']) 'planning.form.titles.$preset',
      for (final words in ['forecast.when.in', 'forecast.lowest.before'])
        for (final count in counts) '$words.$count',
      for (final way in ['in', 'out']) ...['forecast.movement.done.$way', 'forecast.kinds.$way'],
      for (final group in groups)
        if (group != 'income') 'forecast.groups.$group',
      for (final reason in reasons) 'planning.ignored.$reason',
    };
    // The kinds are open words in the contract: each one has a name, or the general one.
    bool isKind(String key) => key.startsWith('forecast.kinds.');
    final known = forecastAr.keys.toSet();
    expect(made.difference(known), isEmpty);
    expect(used.difference(known).difference(permissions).difference(notStrings), isEmpty);
    expect(
      known.where((k) => !used.contains(k) && !made.contains(k) && !isKind(k) && !k.startsWith('activity.action.')),
      isEmpty,
    );
  });
}
