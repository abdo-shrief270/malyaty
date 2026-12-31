import 'dart:io';

import 'package:flutter_test/flutter_test.dart';
import 'package:malyaty/app/app_strings.dart';
import 'package:malyaty/app/feature.dart';
import 'package:malyaty/app/feature_registry.dart';
import 'package:malyaty/core/api/api_failure.dart';
import 'package:malyaty/features/invoicing/domain/invoice.dart';
import 'package:malyaty/features/invoicing/invoicing_feature.dart';
import 'package:malyaty/features/invoicing/l10n/strings_ar.dart';
import 'package:malyaty/features/invoicing/l10n/strings_en.dart';
import 'package:malyaty/features/invoicing/presentation/parts.dart';
import 'package:material_ui/material_ui.dart' show Locale;

final _contract = File('../../packages/contracts/openapi/invoicing.yaml').readAsStringSync();

void main() {
  test('the feature is registered', () => expect(featureRegistry, contains(invoicingFeature)));

  test('both languages have the same keys and placeholders, and take none of another feature or the shell', () {
    Set<String> placeholders(String text) => RegExp(r'\{(\w+)\}').allMatches(text).map((m) => m.group(1)!).toSet();
    expect(invoicingAr.keys.toSet(), invoicingEn.keys.toSet());
    final others = [
      AppStrings.values['ar']!,
      for (final feature in featureRegistry)
        if (feature != invoicingFeature) feature.strings['ar']!,
    ];
    for (final key in invoicingAr.keys) {
      expect(invoicingAr[key]!.trim(), isNotEmpty, reason: key);
      if (!key.endsWith('.one') && !key.endsWith('.two')) {
        expect(placeholders(invoicingAr[key]!), placeholders(invoicingEn[key]!), reason: key);
      }
      for (final other in others) {
        expect(other, isNot(contains(key)));
      }
    }
  });

  test('every key the code uses exists, and every string is used', () {
    final sources = Directory('lib/features/invoicing')
        .listSync(recursive: true)
        .whereType<File>()
        .where((f) => f.path.endsWith('.dart') && !f.path.contains('l10n'))
        .map((f) => f.readAsStringSync())
        .join('\n');
    final used = RegExp(r"'(invoices(?:\.[a-z0-9_]+)+)'").allMatches(sources).map((m) => m.group(1)!).toSet()
      // The name under which the phone keeps what the home page shows, and the start of the keys of a lost answer.
      ..removeAll(['invoices.home', for (final what in _lost) 'invoices.unsure.$what']);
    final strings = AppStrings(const Locale('en'), FeatureIndex(featureRegistry).strings);
    final counted = {
      for (final key in used)
        if (invoicingEn.containsKey('$key.other')) key,
    };
    expect({
      for (final key in used.difference(counted))
        if (strings.maybe(key) == null) key,
    }, isEmpty);

    // Put together at run time, or read by the shell.
    final made = {
      'nav.invoices',
      'home.widget.invoices_unpaid',
      for (final key in counted)
        for (final form in ['one', 'two', 'few', 'many', 'other']) '$key.$form',
      for (final show in InvoiceShow.values) 'invoices.chips.${show.name}',
      for (final status in ['draft', 'sent', 'issued', 'paid', 'void']) 'invoices.status.$status',
      for (final language in InvoiceLanguage.values) 'invoices.languages.${language.name}',
      for (var month = 1; month <= 12; month++) 'invoices.month.$month',
      for (final what in _lost)
        for (final part in ['lost', 'running', 'stuck']) 'invoices.unsure.$what.$part',
    };
    expect(invoicingAr.keys, containsAll(made));
    expect({
      for (final key in invoicingAr.keys)
        if (!used.contains(key) && !made.contains(key) && !key.startsWith('activity.action.')) key,
    }, isEmpty);
  });

  test('statuses, languages and filters are those of the contract', () {
    Set<String> values(String schema) =>
        RegExp('$schema:\\n\\s+type: string\\n\\s+enum: \\[([^\\]]+)\\]')
            .firstMatch(_contract)!
            .group(1)!
            .split(', ')
            .toSet();
    expect({for (final status in InvoiceStatus.values) status.api}, values('InvoiceStatus'));
    expect({for (final language in InvoiceLanguage.values) language.name}, values('InvoiceLanguage'));
    for (final show in InvoiceShow.values) {
      if (show.filter case final filter?) expect(_contract, contains(filter));
    }
  });

  test('every error code a person can meet has a sentence of its own', () {
    final codes = {
      for (final match in RegExp(
        r'`((?:work|milestone|invoice|email|due|contact|idempotency|exchange|amount|balance)_[a-z]+(?:_[a-z]+)*)`',
      ).allMatches(_contract))
        match.group(1)!,
    }..removeAll(const {'contact_id', 'due_id', 'due_on', 'invoice_id', 'milestone_id', 'invoice_settings'});
    final own = {
      for (final code in codes)
        if (const {
          'work_already_invoiced',
          'milestone_has_payments',
          'invoice_not_draft',
          'invoice_is_draft',
          'invoice_is_void',
          'invoice_total_zero',
          'email_not_verified',
          'due_has_payments',
        }.contains(code))
          code,
    };
    expect(own, hasLength(8), reason: '$codes');
    for (final language in ['ar', 'en']) {
      final strings = AppStrings(Locale(language), FeatureIndex(featureRegistry).strings);
      final said = {
        for (final code in {
          ...codes,
          // Of a payment (`POST /dues/{id}/settle`).
          'due_over_settled',
          'due_currency_mismatch',
          'contact_is_archived',
          'due_busy',
          'exchange_rate_missing',
          'amount_out_of_range',
          'balance_out_of_range',
        })
          code: invoiceFailureMessage(strings, ConflictFailure(code: code, message: 'From the API.')),
      };
      expect({
        for (final MapEntry(:key, :value) in said.entries)
          if (value == 'From the API.' || value == strings.t('error.generic')) key,
      }, isEmpty);
    }
  });

  test('the actions of the activity log are those of the API', () {
    final written = {
      for (final file in Directory('../api/app/Modules/Invoicing').listSync(recursive: true).whereType<File>())
        if (file.path.endsWith('.php'))
          for (final match in RegExp(
            r"'(invoice(?:_settings)?\.(?:created|updated|deleted|issued|emailed|voided))'",
          ).allMatches(file.readAsStringSync()))
            match.group(1)!,
    };
    expect({
      for (final key in invoicingAr.keys)
        if (key.startsWith('activity.action.')) key.substring('activity.action.'.length),
    }, written);
  });
}

const _lost = ['new', 'send', 'pay'];
