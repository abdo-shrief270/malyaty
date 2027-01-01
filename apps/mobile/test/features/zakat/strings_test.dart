import 'dart:io';

import 'package:flutter_test/flutter_test.dart';
import 'package:malyaty/app/app_strings.dart';
import 'package:malyaty/app/feature_registry.dart';
import 'package:malyaty/features/zakat/zakat_feature.dart';
import 'package:malyaty/features/zakat/l10n/strings_ar.dart';
import 'package:malyaty/features/zakat/l10n/strings_en.dart';
import 'package:malyaty/features/zakat/presentation/parts.dart';

void main() {
  final sources = [
    for (final file in Directory('lib/features/zakat').listSync(recursive: true).whereType<File>())
      if (file.path.endsWith('.dart') && !file.path.contains('l10n')) file.readAsStringSync(),
  ].join('\n');

  test('the feature is registered', () => expect(featureRegistry, contains(zakatFeature)));

  test('both languages have the same keys and placeholders, and take none of another feature or the shell', () {
    Set<String> placeholders(String text) => RegExp(r'\{(\w+)\}').allMatches(text).map((m) => m.group(1)!).toSet();
    expect(zakatAr.keys.toSet(), zakatEn.keys.toSet());
    final others = [
      AppStrings.values['ar']!,
      for (final feature in featureRegistry)
        if (feature != zakatFeature) feature.strings['ar']!,
    ];
    for (final key in zakatAr.keys) {
      expect(zakatAr[key]!.trim(), isNotEmpty, reason: key);
      // One and two are said without the number.
      if (!RegExp(r'\.(one|two)$').hasMatch(key)) {
        expect(placeholders(zakatAr[key]!), placeholders(zakatEn[key]!), reason: key);
      }
      for (final other in others) {
        expect(other, isNot(contains(key)));
      }
    }
  });

  test('every key the code uses exists, and every string is used', () {
    const notStrings = {'zakat.pay.unsure', 'zakat.view', 'zakat.create'};
    final known = zakatAr.keys.toSet();
    // A key that is put together in the code stands for every one it can become.
    final patterns = [
      for (final match in RegExp(r"'(zakat\.(?:[^'\n$]|\$\{[^}]*\}|\$\w+)*\$[^'\n]*)'").allMatches(sources))
        RegExp('^${match.group(1)!.split(RegExp(r'\$\{[^}]*\}|\$\w+')).map(RegExp.escape).join('.+')}\$'),
    ];
    final used = RegExp(r"'(zakat(?:\.[a-z0-9_]+)+)'").allMatches(sources).map((m) => m.group(1)!).toSet();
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
    expect(known.where((key) => key.startsWith('zakat.') && !isUsed(key)), isEmpty);
    expect(known.where((key) => !key.startsWith('zakat.') && !key.startsWith('activity.action.')).toSet(), {
      'nav.zakat',
    });
  });

  test('every refusal of the contract has a sentence', () {
    final contract = File('../../packages/contracts/openapi/zakat.yaml').readAsStringSync();
    for (final code in zakatCodes.keys) {
      expect(contract, contains(code));
    }
    for (final code in RegExp('`(zakat_[a-z_]+|metal_price_missing)`').allMatches(contract)) {
      expect(zakatCodes, contains(code.group(1)));
    }
  });
}
