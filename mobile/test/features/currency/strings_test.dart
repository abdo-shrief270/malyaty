import 'dart:io';

import 'package:flutter_test/flutter_test.dart';
import 'package:malyaty/app/app_strings.dart';
import 'package:malyaty/app/feature_registry.dart';
import 'package:malyaty/features/currency/currency_feature.dart';
import 'package:malyaty/features/currency/l10n/strings_ar.dart';
import 'package:malyaty/features/currency/l10n/strings_en.dart';

void main() {
  test('the feature is registered', () => expect(featureRegistry, contains(currencyFeature)));

  test('both languages have the same keys and placeholders, and take none of the shell', () {
    Set<String> placeholders(String text) => RegExp(r'\{(\w+)\}').allMatches(text).map((m) => m.group(1)!).toSet();
    expect(currencyAr.keys.toSet(), currencyEn.keys.toSet());
    for (final key in currencyAr.keys) {
      expect(currencyAr[key]!.trim(), isNotEmpty, reason: key);
      expect(placeholders(currencyAr[key]!), placeholders(currencyEn[key]!), reason: key);
      expect(AppStrings.values['ar'], isNot(contains(key)));
    }
  });

  test('every key the code uses exists, and every string is used', () {
    final sources = Directory('lib/features/currency')
        .listSync(recursive: true)
        .whereType<File>()
        .where((f) => f.path.endsWith('.dart') && !f.path.contains('l10n'))
        .map((f) => f.readAsStringSync())
        .join('\n');
    final used = RegExp(r"'((?:rates|amount)(?:\.[a-z0-9_]+)+)'").allMatches(sources).map((m) => m.group(1)!).toSet();
    expect(used.difference(currencyAr.keys.toSet()), isEmpty);
    expect(currencyAr.keys.where((key) => !used.contains(key) && !key.startsWith('activity.action.')), isEmpty);
  });

  test('the activity log has words for everything the module records', () {
    final recorded = Directory('../api/app/Modules/Currency/Actions')
        .listSync()
        .whereType<File>()
        .expand((f) => RegExp(r"->record\('([a-z_.]+)'").allMatches(f.readAsStringSync()))
        .map((m) => 'activity.action.${m.group(1)}');
    expect(recorded, isNotEmpty);
    expect(currencyAr.keys, containsAll(recorded));
  });
}
