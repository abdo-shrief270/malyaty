import 'package:flutter/widgets.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:malyaty/app/app_strings.dart';
import 'package:malyaty/app/feature.dart';
import 'package:malyaty/app/feature_registry.dart';
import 'package:malyaty/app/settings/module_names.dart';

/// Every key that `GET /modules` or a permission can name today has words in both languages.
void main() {
  const keys = [
    'accounts',
    'ai',
    'assistant',
    'attachments',
    'calendar',
    'categories',
    'contacts',
    'dashboard',
    'dues',
    'entitlements',
    'forecast',
    'invoicing',
    'multi_currency',
    'people_ledger',
    'planning',
    'projects',
    'reports',
    'scheduled',
    'shared_expenses',
    'tenancy',
    'time_tracking',
    'transactions',
  ];

  for (final language in ['ar', 'en']) {
    test('a module is never called by its key ($language)', () {
      final strings = AppStrings(Locale(language), FeatureIndex(featureRegistry).strings);
      for (final key in keys) {
        expect(strings.maybe('modules.$key.name'), isNotNull, reason: key);
        expect(moduleDescription(strings, key), isNotNull, reason: key);
      }
      expect(moduleName(strings, 'ai'), 'Claude');
    });
  }
}
