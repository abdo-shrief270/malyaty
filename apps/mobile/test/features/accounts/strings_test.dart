import 'dart:io';

import 'package:flutter_test/flutter_test.dart';
import 'package:malyaty/app/app_strings.dart';
import 'package:malyaty/app/feature.dart';
import 'package:malyaty/app/feature_registry.dart';
import 'package:malyaty/core/api/api_failure.dart';
import 'package:malyaty/features/accounts/accounts_feature.dart';
import 'package:malyaty/features/accounts/l10n/strings_ar.dart';
import 'package:malyaty/features/accounts/l10n/strings_en.dart';
import 'package:malyaty/features/accounts/presentation/reconcile_screen.dart';
import 'package:material_ui/material_ui.dart' show Locale;

import 'support.dart';

void main() {
  test('the feature is registered under the keys of the API', () {
    expect(featureRegistry, contains(accountsFeature));
    final manifest = File('../api/app/Modules/Accounts/module.php').readAsStringSync();
    for (final key in [...accountsFeature.screens.keys, ...accountsFeature.homeWidgets.keys]) {
      expect(manifest, contains("['key' => '$key'"));
    }
  });

  test('both languages have the same keys and placeholders, and take none of the shell', () {
    Set<String> placeholders(String text) => RegExp(r'\{(\w+)\}').allMatches(text).map((m) => m.group(1)!).toSet();
    expect(accountsAr.keys.toSet(), accountsEn.keys.toSet());
    for (final key in accountsAr.keys) {
      expect(accountsAr[key]!.trim(), isNotEmpty, reason: key);
      expect(placeholders(accountsAr[key]!), placeholders(accountsEn[key]!), reason: key);
      expect(AppStrings.values['ar'], isNot(contains(key)));
    }
  });

  test('every key the code uses exists, and every string is used', () {
    final sources = Directory('lib/features/accounts')
        .listSync(recursive: true)
        .whereType<File>()
        .where((f) => f.path.endsWith('.dart') && !f.path.contains('l10n'))
        .map((f) => f.readAsStringSync())
        .join('\n');
    final used = RegExp(r"'(accounts(?:\.[a-z0-9_]+)+)'").allMatches(sources).map((m) => m.group(1)!).toSet();
    // Put together at run time.
    final made = {
      for (final type in AccountType.values) ...[
        'accounts.type.${type.key}',
        'accounts.type.${type.key}_help',
        'accounts.name_hint.${type.key}',
      ],
      for (final row in ['cash', 'bank', 'wallet', 'foreign']) ...[
        'accounts.start.name.$row',
        'accounts.start.row.$row',
        'accounts.start.row.${row}_help',
      ],
      for (final group in AccountGroup.values) 'accounts.group.${group.name}',
      for (final way in ['hide', 'share']) ...[
        'accounts.$way',
        for (final part in ['title', 'help', 'done']) 'accounts.${way}_$part',
      ],
      for (final way in ['more', 'less', 'owed_more', 'owed_less', 'ahead_more', 'ahead_less']) ...[
        'accounts.check.$way',
        'accounts.checks.$way',
      ],
    };
    const permissions = {'accounts.create', 'accounts.update'};
    expect(used.difference(accountsAr.keys.toSet()).difference(permissions), isEmpty);
    expect(accountsAr.keys, containsAll(made));
    final unused = accountsAr.keys.where(
      (key) =>
          key != 'nav.accounts' && !used.contains(key) && !made.contains(key) && !key.startsWith('activity.action.'),
    );
    expect(unused, isEmpty);
  });

  test('the activity log has words for everything the module records', () {
    final recorded = Directory('../api/app/Modules/Accounts/Actions')
        .listSync()
        .whereType<File>()
        .expand((f) => RegExp(r"->record\('([a-z_.]+)'").allMatches(f.readAsStringSync()))
        .map((m) => 'activity.action.${m.group(1)}');
    expect(recorded, isNotEmpty);
    expect(accountsAr.keys, containsAll(recorded));
  });

  test('every error code of a check has a sentence of its own in both languages', () {
    final contract = File('../../packages/contracts/openapi/accounts.yaml').readAsStringSync();
    final route = contract.substring(
      contract.indexOf('  /accounts/{id}/reconcile:'),
      contract.indexOf('  /accounts/{id}/reconciliations:'),
    );
    final codes = RegExp(r'`((?:account|adjustment|amount|balance|exchange)_[a-z]+(?:_[a-z]+)*)`')
        .allMatches(route.substring(route.indexOf('        "409":')))
        .map((m) => m.group(1)!)
        .toSet();
    expect(codes, {
      'balance_changed',
      'adjustment_pending',
      'account_is_archived',
      'exchange_rate_missing',
      'amount_out_of_range',
      'balance_out_of_range',
    });
    for (final language in ['ar', 'en']) {
      final strings = AppStrings(Locale(language), FeatureIndex(featureRegistry).strings);
      final said = {
        for (final code in codes) checkFailureMessage(strings, ConflictFailure(code: code, message: 'From the API.')),
      };
      expect(said, hasLength(codes.length));
      expect(said, isNot(contains(strings.t('error.generic'))));
      expect(said, isNot(contains('From the API.')));
    }
  });

  test('a search puts the exact name first, then names that start with it, and reads any digits', () {
    final accounts = [
      for (final (id, name) in [('a', 'بنك مصر توفير'), ('b', 'حساب بنك مصر'), ('c', 'بنك مصر')])
        Account.fromJson(accountJson(id, name, lastFour: '777$id'.replaceAll(RegExp('[a-c]'), '1'))),
      Account.fromJson(accountJson('d', 'كاش', currency: 'USD')),
    ];
    List<String> found(String query) => [for (final account in AccountList.search(accounts, query)) account.id];
    expect(found('بنك مصر'), ['c', 'a', 'b']);
    expect(found('٧٧٧١'), ['a', 'b', 'c']);
    expect(found('usd'), ['d']);
    expect(found('zzz'), isEmpty);
  });
}
