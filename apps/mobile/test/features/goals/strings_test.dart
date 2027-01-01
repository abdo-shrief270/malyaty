import 'dart:io';

import 'package:flutter_test/flutter_test.dart';
import 'package:malyaty/app/app_strings.dart';
import 'package:malyaty/app/feature_registry.dart';
import 'package:malyaty/features/goals/goals_feature.dart';
import 'package:malyaty/features/goals/l10n/strings_ar.dart';
import 'package:malyaty/features/goals/l10n/strings_en.dart';
import 'package:malyaty/features/goals/presentation/parts.dart';

void main() {
  final contract = File('../../packages/contracts/openapi/goals.yaml').readAsStringSync();

  test('the feature is registered', () => expect(featureRegistry, contains(goalsFeature)));

  test('both languages have the same keys and placeholders, and take none of another feature or the shell', () {
    Set<String> placeholders(String text) => RegExp(r'\{(\w+)\}').allMatches(text).map((m) => m.group(1)!).toSet();
    expect(goalsAr.keys.toSet(), goalsEn.keys.toSet());
    final others = [
      AppStrings.values['ar']!,
      for (final feature in featureRegistry)
        if (feature != goalsFeature) feature.strings['ar']!,
    ];
    for (final key in goalsAr.keys) {
      expect(goalsAr[key]!.trim(), isNotEmpty, reason: key);
      // One and two are said without the number.
      if (!RegExp(r'\.(one|two)$').hasMatch(key)) {
        expect(placeholders(goalsAr[key]!), placeholders(goalsEn[key]!), reason: key);
      }
      for (final other in others) {
        expect(other, isNot(contains(key)));
      }
    }
  });

  test('every key the code uses exists, and every string is used', () {
    final sources = [
      for (final file in Directory('lib/features/goals').listSync(recursive: true).whereType<File>())
        if (file.path.endsWith('.dart') && !file.path.contains('l10n')) file.readAsStringSync(),
    ].join('\n');
    const permissions = {'goals.view', 'goals.create'};
    const notStrings = {'goals.home', 'goals.yaml', 'goals.put.unsure', 'goals.form.unsure', 'goals.about.months'};
    final used = RegExp(r"'(goals(?:\.[a-z0-9_]+)+)'").allMatches(sources).map((m) => m.group(1)!).toSet();
    final made = {
      'nav.goals',
      'home.widget.goals',
      for (var month = 1; month <= 12; month++) 'month.$month',
      for (final form in ['one', 'two', 'few', 'many', 'other']) 'goals.about.months.$form',
      for (final words in ['goals.put.unsure', 'goals.form.unsure'])
        for (final state in ['lost', 'running', 'stuck']) '$words.$state',
      for (final code in goalCodes.values) code,
    };
    final known = goalsAr.keys.toSet();
    expect(known, containsAll(made));
    expect(used.difference(known).difference(permissions).difference(notStrings), isEmpty);
    expect(known.where((k) => !used.contains(k) && !made.contains(k) && !k.startsWith('activity.action.')), isEmpty);
  });

  test('every refusal of the contract has a sentence', () {
    final codes = RegExp('`(goal_[a-z_]+)`').allMatches(contract).map((m) => m.group(1)!).toSet();
    expect(goalCodes.keys.toSet(), codes);
  });

  test('the states are those of the contract', () {
    final states = RegExp(r'GoalStatus: \{ type: string, enum: \[([^\]]+)\]')
        .firstMatch(contract)!
        .group(1)!
        .split(', ');
    expect(GoalStatus.values.map((status) => status.name).toSet(), states.toSet());
  });
}
