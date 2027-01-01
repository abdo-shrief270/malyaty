import 'dart:io';

import 'package:flutter_test/flutter_test.dart';
import 'package:malyaty/app/app_strings.dart';
import 'package:malyaty/app/feature_registry.dart';
import 'package:malyaty/features/cost_centers/cost_centers_feature.dart';
import 'package:malyaty/features/cost_centers/l10n/strings_ar.dart';
import 'package:malyaty/features/cost_centers/l10n/strings_en.dart';
import 'package:malyaty/features/cost_centers/presentation/parts.dart';

void main() {
  final sources = [
    for (final file in Directory('lib/features/cost_centers').listSync(recursive: true).whereType<File>())
      if (file.path.endsWith('.dart') && !file.path.contains('l10n')) file.readAsStringSync(),
  ].join('\n');

  test('the feature is registered', () => expect(featureRegistry, contains(costCentersFeature)));

  test('both languages have the same keys and placeholders, and take none of another feature or the shell', () {
    Set<String> placeholders(String text) => RegExp(r'\{(\w+)\}').allMatches(text).map((m) => m.group(1)!).toSet();
    expect(costCentersAr.keys.toSet(), costCentersEn.keys.toSet());
    final others = [
      AppStrings.values['ar']!,
      for (final feature in featureRegistry)
        if (feature != costCentersFeature) feature.strings['ar']!,
    ];
    for (final key in costCentersAr.keys) {
      expect(costCentersAr[key]!.trim(), isNotEmpty, reason: key);
      // One and two are said without the number.
      if (!RegExp(r'\.(one|two)$').hasMatch(key)) {
        expect(placeholders(costCentersAr[key]!), placeholders(costCentersEn[key]!), reason: key);
      }
      for (final other in others) {
        expect(other, isNot(contains(key)));
      }
    }
  });

  test('every key the code uses exists, and every string is used', () {
    const notStrings = {'cost_centers.log.unsure', 'cost_centers.view', 'cost_centers.create', 'cost_centers.home'};
    final known = costCentersAr.keys.toSet();
    // A key that is put together in the code stands for every one it can become.
    final patterns = [
      for (final match in RegExp(r"'(cost_centers\.(?:[^'\n$]|\$\{[^}]*\}|\$\w+)*\$[^'\n]*)'").allMatches(sources))
        RegExp('^${match.group(1)!.split(RegExp(r'\$\{[^}]*\}|\$\w+')).map(RegExp.escape).join('.+')}\$'),
    ];
    final used = RegExp(r"'(cost_centers(?:\.[a-z0-9_]+)+)'").allMatches(sources).map((m) => m.group(1)!).toSet();
    for (final match in RegExp(r"unsureNew\(\s*'([^']+)'").allMatches(sources)) {
      used.addAll([
        for (final state in ['lost', 'running', 'stuck', 'look', 'again']) '${match.group(1)}.$state',
      ]);
    }
    bool isCounted(String key) => known.contains('$key.other');
    expect(used.where((key) => !known.contains(key) && !isCounted(key) && !notStrings.contains(key)), isEmpty);
    for (final pattern in patterns) {
      expect(known.where(pattern.hasMatch), isNotEmpty, reason: pattern.pattern);
    }
    bool isUsed(String key) =>
        used.contains(key) ||
        used.contains(key.replaceFirst(RegExp(r'\.(one|two|few|many|other)$'), '')) ||
        patterns.any((pattern) => pattern.hasMatch(key));
    expect(known.where((key) => key.startsWith('cost_centers.') && !isUsed(key)), isEmpty);
    expect(known.where((key) => !key.startsWith('cost_centers.') && !key.startsWith('activity.action.')).toSet(), {
      'nav.cost_centers',
      'home.widget.asset_reminders',
    });
  });

  test('every refusal of the contract has a sentence', () {
    final contract = File('../../packages/contracts/openapi/cost_centers.yaml').readAsStringSync();
    for (final code in costCenterCodes.keys) {
      expect(contract, contains(code));
    }
    for (final code in RegExp(
      '`(cost_center_i[a-z_]+|reminder_[il][a-z_]+|transaction_has_log)`',
    ).allMatches(contract)) {
      expect(costCenterCodes, contains(code.group(1)));
    }
  });
}
