import 'dart:io';

import 'package:flutter_test/flutter_test.dart';
import 'package:malyaty/app/app_strings.dart';
import 'package:malyaty/app/feature.dart';
import 'package:malyaty/app/feature_registry.dart';
import 'package:malyaty/core/api/api_failure.dart';
import 'package:malyaty/features/contacts/contacts_feature.dart';
import 'package:malyaty/features/contacts/domain/due.dart';
import 'package:malyaty/features/contacts/l10n/strings_ar.dart';
import 'package:malyaty/features/contacts/l10n/strings_en.dart';
import 'package:malyaty/features/contacts/presentation/parts.dart';
import 'package:material_ui/material_ui.dart' show Locale;

void main() {
  test('the feature is registered', () => expect(featureRegistry, contains(contactsFeature)));

  test('both languages have the same keys and placeholders, and take none of another feature or the shell', () {
    Set<String> placeholders(String text) => RegExp(r'\{(\w+)\}').allMatches(text).map((m) => m.group(1)!).toSet();
    expect(contactsAr.keys.toSet(), contactsEn.keys.toSet());
    final others = [
      AppStrings.values['ar']!,
      for (final feature in featureRegistry)
        if (feature != contactsFeature) feature.strings['ar']!,
    ];
    for (final key in contactsAr.keys) {
      expect(contactsAr[key]!.trim(), isNotEmpty, reason: key);
      expect(placeholders(contactsAr[key]!), placeholders(contactsEn[key]!), reason: key);
      for (final other in others) {
        expect(other, isNot(contains(key)));
      }
    }
  });

  test('every key the code uses exists, and every string is used', () {
    final sources = Directory('lib/features/contacts')
        .listSync(recursive: true)
        .whereType<File>()
        .where((f) => f.path.endsWith('.dart') && !f.path.contains('l10n'))
        .map((f) => f.readAsStringSync())
        .join('\n');
    final permissions = {
      for (final module in ['contacts', 'dues'])
        for (final action in ['view', 'create', 'update', 'delete', 'manage']) '$module.$action',
    };
    final used = RegExp(r"'((?:contacts|dues|balance)(?:\.[a-z0-9_]+)+)'")
        .allMatches(sources)
        .map((m) => m.group(1)!)
        .toSet();
    // `contacts.delete` is a string of the feature and a permission too.
    expect(used.difference(contactsAr.keys.toSet()).difference(permissions), isEmpty);

    // Put together at run time, or read by the shell.
    final made = [
      'nav.contacts',
      'nav.dues',
      for (final direction in DueDirection.values) 'home.widget.dues_${direction.name}',
      'modules.dues.name',
      'modules.dues.description',
      for (final role in ContactRole.values) ...['contacts.role.${role.name}', 'contacts.only.${role.name}'],
      for (final direction in DueDirection.values)
        for (final key in ['', 'total_', 'total_paid_', 'empty_', 'pay.']) 'dues.$key${direction.name}',
      for (final direction in DueDirection.values) ...['dues.${direction.name}_help', 'dues.${direction.name}_past'],
      for (final state in DueState.values) 'dues.state.${state.name}',
      for (final kind in DueKind.values) 'dues.kind.${kind.api}',
    ];
    expect(contactsAr.keys, containsAll(made));
    expect(
      contactsAr.keys.where((k) => !used.contains(k) && !made.contains(k) && !k.startsWith('activity.action.')),
      isEmpty,
    );
  });

  test('kinds, directions, states and roles are those of the contract', () {
    final contract = File('../../packages/contracts/openapi/contacts.yaml').readAsStringSync();
    Set<String> values(String schema) =>
        RegExp('$schema:\\n\\s+type: string\\n\\s+enum: \\[([^\\]]+)\\]')
            .firstMatch(contract)!
            .group(1)!
            .split(', ')
            .toSet();
    expect({for (final kind in DueKind.values) kind.api}, values('DueKind'));
    expect({for (final direction in DueDirection.values) direction.name}, values('DueDirection'));
    expect({for (final status in DueStatus.values) status.name}, values('DueStatus'));
    expect(contract, contains('enum: [${ContactRole.values.map((role) => role.name).join(', ')}]'));
  });

  test('every error code of the contract has a sentence of its own', () {
    final contract = File('../../packages/contracts/openapi/contacts.yaml').readAsStringSync();
    final codes = RegExp(r'`(?:409 )?((?:contact|due)_(?:in|has)_[a-z]+)`')
        .allMatches(contract)
        .map((m) => m.group(1)!);
    expect(codes.toSet(), {'contact_in_use', 'due_has_payments', 'due_has_origin', 'due_in_use'});
    for (final language in ['ar', 'en']) {
      final said = {
        for (final code in {
          ...codes,
          'loan_is_recorded',
          'loan_is_taken_back',
          'idempotency_in_progress',
          'idempotency_key_reused',
        })
          contactsFailureMessage(
            AppStrings(Locale(language), const {'ar': contactsAr, 'en': contactsEn}),
            ConflictFailure(code: code, message: 'From the API.'),
          ),
      };
      expect(said, hasLength(8));
      expect(said, isNot(contains('From the API.')));
    }
  });

  test('every error code of a payment has a sentence of its own', () {
    final contract = File('../../packages/contracts/openapi/contacts.yaml').readAsStringSync();
    final start = contract.indexOf('      operationId: settleDue');
    final route = contract.substring(
      contract.indexOf('        "409":', start),
      contract.indexOf('  /dues/{id}/payments/{payment}:', start),
    );
    final codes = {
      'due_busy',
      for (final match in RegExp(
        r'`((?:contact|due|transaction|amount|balance|exchange|idempotency)_[a-z]+(?:_[a-z]+)*)`',
      ).allMatches(route))
        match.group(1)!,
    }.difference({'transaction_id'});
    expect(codes, hasLength(14));
    for (final language in ['ar', 'en']) {
      final strings = AppStrings(Locale(language), FeatureIndex(featureRegistry).strings);
      final said = {
        for (final code in codes)
          contactsFailureMessage(strings, ConflictFailure(code: code, message: 'From the API.')),
      };
      expect(said, hasLength(codes.length));
      expect(said, isNot(contains('From the API.')));
      expect(said, isNot(contains(strings.t('error.generic'))));
    }
  });

  test('the actions of the activity log are those of the API', () {
    final written = <String>{};
    for (final name in ['ContactTest', 'DueTest', 'SettleTest']) {
      final source = File('../api/app/Modules/Contacts/Tests/$name.php').readAsStringSync();
      written.addAll(
        RegExp(r"'((?:contact|due)\.(?:created|updated|deleted|payment_added|payment_removed))'")
            .allMatches(source)
            .map((m) => m.group(1)!),
      );
    }
    expect({
      for (final key in contactsAr.keys)
        if (key.startsWith('activity.action.')) key.substring('activity.action.'.length),
    }, written);
  });
}
