import 'dart:io';

import 'package:flutter_test/flutter_test.dart';
import 'package:malyaty/app/app_strings.dart';
import 'package:malyaty/app/feature_registry.dart';
import 'package:malyaty/features/onboarding/domain/draft.dart';
import 'package:malyaty/features/onboarding/l10n/strings_ar.dart';
import 'package:malyaty/features/onboarding/l10n/strings_en.dart';
import 'package:malyaty/features/onboarding/onboarding_feature.dart';

void main() {
  test('the feature is registered', () => expect(featureRegistry, contains(onboardingFeature)));

  test('both languages have the same keys and placeholders, and take none of the shell', () {
    Set<String> placeholders(String text) => RegExp(r'\{(\w+)\}').allMatches(text).map((m) => m.group(1)!).toSet();
    expect(onboardingAr.keys.toSet(), onboardingEn.keys.toSet());
    for (final key in onboardingAr.keys) {
      expect(onboardingAr[key]!.trim(), isNotEmpty, reason: key);
      expect(placeholders(onboardingAr[key]!), placeholders(onboardingEn[key]!), reason: key);
      expect(AppStrings.values['ar'], isNot(contains(key)));
    }
  });

  test('every key the code uses exists, and every string is used', () {
    final sources = Directory('lib/features/onboarding')
        .listSync(recursive: true)
        .whereType<File>()
        .where((f) => f.path.endsWith('.dart') && !f.path.contains('l10n'))
        .map((f) => f.readAsStringSync())
        .join('\n');
    final used = {
      ...RegExp(r"'(onboarding(?:\.[a-z0-9_]+)+)'").allMatches(sources).map((m) => m.group(1)!),
      // Put together at run time.
      for (final step in OnboardingStep.values) ...['onboarding.${step.name}.title', 'onboarding.${step.name}.text'],
      for (final purpose in Purpose.values) ...[
        'onboarding.purpose.${purpose.name}',
        'onboarding.purpose.${purpose.name}_text',
      ],
      for (final tile in AccountTile.values) 'onboarding.accounts.${tile.key}',
      for (final step in ['purpose', 'accounts']) 'onboarding.$step.placeholder',
    };
    expect(used, onboardingAr.keys.toSet());
  });
}
