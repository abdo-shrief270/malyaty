import 'dart:io';

import 'package:flutter/widgets.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:malyaty/app/app_strings.dart';
import 'package:malyaty/app/feature.dart';
import 'package:malyaty/app/feature_registry.dart';
import 'package:malyaty/core/api/api_failure.dart';
import 'package:malyaty/features/people_ledger/people_ledger_feature.dart';
import 'package:malyaty/features/people_ledger/presentation/words.dart';
import 'package:malyaty/features/shared_expenses/presentation/parts.dart';
import 'package:malyaty/features/shared_expenses/shared_expenses_feature.dart';

/// The words of both features of WP-203.
void main() {
  for (final (feature, module) in [(peopleLedgerFeature, 'PeopleLedger'), (sharedExpensesFeature, 'SharedExpenses')]) {
    final ar = feature.strings['ar']!;
    final en = feature.strings['en']!;

    group(feature.key, () {
      test('every key of the manifest is drawn here', () {
        final manifest = File('../api/app/Modules/$module/module.php').readAsStringSync();
        for (final key in [...feature.screens.keys, ...feature.homeWidgets.keys, ...feature.quickActions.keys]) {
          expect(manifest, contains("'$key'"));
        }
      });

      test('both languages have the same keys and placeholders, and take none of another feature or the shell', () {
        Set<String> placeholders(String text) => RegExp(r'\{(\w+)\}').allMatches(text).map((m) => m.group(1)!).toSet();
        expect(ar.keys.toSet(), en.keys.toSet());
        final others = [
          AppStrings.values['ar']!,
          for (final other in featureRegistry)
            if (other != feature) other.strings['ar']!,
        ];
        for (final key in ar.keys) {
          expect(ar[key]!.trim(), isNotEmpty, reason: key);
          expect(placeholders(ar[key]!), placeholders(en[key]!), reason: key);
          for (final other in others) {
            expect(other, isNot(contains(key)));
          }
        }
      });

      test('every key the code uses exists, and every string is used', () {
        final sources = [
          for (final folder in [feature.key, if (feature == peopleLedgerFeature) 'shared_expenses'])
            for (final file in Directory('lib/features/$folder').listSync(recursive: true).whereType<File>())
              if (file.path.endsWith('.dart') && !file.path.contains('l10n')) file.readAsStringSync(),
        ].join('\n');
        final all = {
          ...AppStrings.values['ar']!.keys,
          for (final other in featureRegistry) ...other.strings['ar']!.keys,
        };
        final said = RegExp(r"\bt\(\s*'([a-z0-9_.A-Z]+)'").allMatches(sources).map((m) => m.group(1)!).toSet();
        expect(said.difference(all), isEmpty);
        // Put together at run time: `'splits.methods.${method.name}'` uses whatever fits it.
        final made = [
          for (final match in RegExp(r"'([a-zA-Z_.]*\$[^']*)'").allMatches(sources))
            RegExp(
              '^${match.group(1)!.startsWith(r'$') ? r'[a-zA-Z_.]+' : ''}'
              '${match.group(1)!.split(RegExp(r'\$\{[^}]*\}|\$\w+')).map(RegExp.escape).join('[a-zA-Z_]+')}\$',
            ),
        ];
        final unused = [
          for (final key in ar.keys)
            if (!sources.contains("'$key'") &&
                !key.startsWith(
                  RegExp(r'(activity\.action|nav|home\.widget|people\.loan\.cancel\.not|people\.story)\.'),
                ) &&
                !made.any((pattern) => pattern.pattern.length > 12 && pattern.hasMatch(key)))
              key,
        ];
        expect(unused, isEmpty);
      });
    });
  }

  test('every error code of the contracts has a sentence of its own in both languages', () {
    for (final (file, say) in [('people_ledger', peopleFailureMessage), ('shared_expenses', splitFailureMessage)]) {
      final contract = File('../../packages/contracts/openapi/$file.yaml').readAsStringSync();
      final codes = RegExp(
        r'`(?:4\d\d )?((?:loan|split|expense|due|transaction|amount|balance|exchange|idempotency)_[a-z_]+)`',
      ).allMatches(contract).map((m) => m.group(1)!).where((code) => _codes.contains(code)).toSet();
      expect(codes, hasLength(greaterThanOrEqualTo(5)), reason: '$codes');
      for (final language in ['ar', 'en']) {
        final strings = AppStrings(Locale(language), FeatureIndex(featureRegistry).strings);
        for (final code in codes) {
          final said = say(strings, ConflictFailure(code: code, message: 'From the API.'));
          // Why another record needs the transaction is the API's to say.
          if (code != 'transaction_in_use') expect(said, isNot('From the API.'), reason: '$file $code');
        }
      }
    }
  });
}

/// The codes among the words in the contracts that look like one.
const _codes = {
  'loan_needs_approval',
  'loan_transaction_hidden',
  'split_needs_approval',
  'expense_already_split',
  'expense_has_several_lines',
  'expense_is_not_spending',
  'expense_pays_due',
  'due_has_payments',
  'due_busy',
  'transaction_in_use',
  'transaction_needs_approval',
  'exchange_rate_missing',
  'amount_out_of_range',
  'balance_out_of_range',
  'idempotency_in_progress',
  'idempotency_key_reused',
};
