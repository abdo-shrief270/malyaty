import 'dart:io';

import 'package:flutter_test/flutter_test.dart';
import 'package:malyaty/app/app_strings.dart';
import 'package:malyaty/app/feature_registry.dart';
import 'package:malyaty/core/api/api_failure.dart';
import 'package:malyaty/features/transactions/l10n/strings_ar.dart';
import 'package:malyaty/features/transactions/l10n/strings_en.dart';
import 'package:malyaty/features/transactions/presentation/parts.dart';
import 'package:malyaty/features/transactions/transactions_feature.dart';
import 'package:material_ui/material_ui.dart' show Locale;

void main() {
  test('the feature is registered under the keys of the manifest', () {
    expect(featureRegistry, contains(transactionsFeature));
    final manifest = File('../api/app/Modules/Transactions/module.php').readAsStringSync();
    for (final key in [
      ...transactionsFeature.screens.keys,
      ...transactionsFeature.homeWidgets.keys,
      ...transactionsFeature.quickActions.keys,
      ...transactionsFeature.icons.keys,
    ]) {
      expect(manifest, contains("'$key'"));
    }
    expect(transactionsFeature.quickActions, hasLength(3));
  });

  test('both languages have the same keys and placeholders, and take none of another feature or the shell', () {
    Set<String> placeholders(String text) => RegExp(r'\{(\w+)\}').allMatches(text).map((m) => m.group(1)!).toSet();
    expect(transactionsAr.keys.toSet(), transactionsEn.keys.toSet());
    final others = [
      AppStrings.values['ar']!,
      for (final feature in featureRegistry)
        if (feature != transactionsFeature) feature.strings['ar']!,
    ];
    for (final key in transactionsAr.keys) {
      expect(transactionsAr[key]!.trim(), isNotEmpty, reason: key);
      expect(placeholders(transactionsAr[key]!), placeholders(transactionsEn[key]!), reason: key);
      for (final other in others) {
        expect(other, isNot(contains(key)));
      }
    }
  });

  test('every key the code uses exists, and every string is used', () {
    final sources = Directory('lib/features/transactions')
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
    final made = [
      for (final type in TransactionType.values) 'transactions.type.${type.name}',
      for (final status in TransactionStatus.values) 'transactions.status.${status.name}',
      for (final status in ['recorded', 'waiting', 'draft']) 'transactions.status.${status}_help',
      for (final way in ['to', 'from']) ...['transactions.moved_$way', 'transactions.moved_${way}_hidden'],
      for (final kind in ['expense', 'income']) 'transactions.filter.category_$kind',
      for (final action in ['category', 'contact', 'addTags', 'removeTags', 'post', 'submit', 'cancel', 'delete'])
        'transactions.many.$action',
      for (final what in ['post', 'delete']) ...['transactions.many.${what}_title', 'transactions.many.${what}_help'],
      for (final button in ['post', 'submit', 'edit', 'share', 'cancel', 'delete']) 'transactions.$button',
    ];
    expect(transactionsAr.keys, containsAll(made));
    expect(
      transactionsAr.keys.where(
        (key) => !sources.contains("'$key'") && !made.contains(key) && !key.startsWith('activity.action.'),
      ),
      isEmpty,
    );
  });

  test('types and statuses are those of the contract', () {
    final contract = File('../../packages/contracts/openapi/transactions.yaml').readAsStringSync();
    Set<String> values(String schema) =>
        RegExp('$schema:\\s+(?:\\{ )?type: string,?\\s+enum: \\[([^\\]]+)\\]')
            .firstMatch(contract)!
            .group(1)!
            .split(', ')
            .toSet();
    expect({for (final type in TransactionType.values) type.name}, values('TransactionType'));
    expect({for (final status in TransactionStatus.values) status.api}, values('TransactionStatus'));
  });

  test('every error code of the contract has a sentence of its own in both languages', () {
    final contract = File('../../packages/contracts/openapi/transactions.yaml').readAsStringSync();
    final codes = RegExp(
      r'`(?:4\d\d )?((?:transaction|transfer|visibility|amount|balance|bulk|exchange|idempotency)_[a-z_]+)`',
    ).allMatches(contract).map((m) => m.group(1)!).toSet();
    expect(codes, hasLength(greaterThanOrEqualTo(13)));
    for (final language in ['ar', 'en']) {
      final strings = AppStrings(Locale(language), {
        language: {for (final feature in featureRegistry) ...feature.strings[language]!},
      });
      final said = {
        for (final code in codes)
          transactionsFailureMessage(strings, ConflictFailure(code: code, message: 'From the API.')),
      };
      // Why another record needs it is the API's to say.
      expect(said.remove('From the API.'), isTrue);
      expect(said, hasLength(codes.length - 1));
    }
  });

  test('the actions of the activity log are those of the API', () {
    final sources = [
      for (final folder in ['Actions', 'Support'])
        for (final file in Directory('../api/app/Modules/Transactions/$folder').listSync().whereType<File>())
          file.readAsStringSync(),
    ].join('\n');
    final written = {
      for (final match in RegExp(r"record\((?:\$\w+, )?'([a-z_]+\.[a-z_]+)'").allMatches(sources)) match.group(1)!,
      // `"transaction.{$action}"`
      for (final action in ['updated', 'submitted', 'posted', 'voided'])
        if (sources.contains("'$action'")) 'transaction.$action',
      // The categories module writes it for everything that has tags.
      'transaction.tags_changed',
    };
    expect({
      for (final key in transactionsAr.keys)
        if (key.startsWith('activity.action.')) key.substring('activity.action.'.length),
    }, written);
  });
}
