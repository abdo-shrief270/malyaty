import 'dart:io';

import 'package:flutter_test/flutter_test.dart';
import 'package:malyaty/app/app_strings.dart';
import 'package:malyaty/app/feature_registry.dart';
import 'package:malyaty/features/attachments/attachments_feature.dart';
import 'package:malyaty/features/attachments/l10n/strings_ar.dart';
import 'package:malyaty/features/attachments/l10n/strings_en.dart';

void main() {
  test('the feature is registered', () => expect(featureRegistry, contains(attachmentsFeature)));

  test('both languages have the same keys and placeholders, and take none of the shell', () {
    Set<String> placeholders(String text) => RegExp(r'\{(\w+)\}').allMatches(text).map((m) => m.group(1)!).toSet();
    expect(attachmentsAr.keys.toSet(), attachmentsEn.keys.toSet());
    for (final key in attachmentsAr.keys) {
      expect(attachmentsAr[key]!.trim(), isNotEmpty, reason: key);
      expect(placeholders(attachmentsAr[key]!), placeholders(attachmentsEn[key]!), reason: key);
      expect(AppStrings.values['ar'], isNot(contains(key)));
    }
  });

  test('every key the code uses exists, and every string is used', () {
    final sources = Directory('lib/features/attachments')
        .listSync(recursive: true)
        .whereType<File>()
        .where((f) => f.path.endsWith('.dart') && !f.path.contains('l10n'))
        .map((f) => f.readAsStringSync())
        .join('\n');
    const permissions = {'attachments.view', 'attachments.create', 'attachments.delete'};
    final used = RegExp(r"'(attachments(?:\.[a-z0-9_]+)+)'").allMatches(sources).map((m) => m.group(1)!).toSet();
    // `attachments.delete` is a string of the feature and a permission too.
    expect(used.difference(attachmentsAr.keys.toSet()).difference(permissions), isEmpty);
    final made = [
      for (final kind in AttachmentKind.values) 'attachments.kind.${kind.name}',
      for (final look in FileLook.values)
        if (look != FileLook.image) 'attachments.look.${look.name}',
      for (final origin in FileOrigin.values) 'attachments.from.${origin.name}',
    ];
    expect(attachmentsAr.keys, containsAll(made));
    expect(
      attachmentsAr.keys.where((k) => !used.contains(k) && !made.contains(k) && !k.startsWith('activity.action.')),
      isEmpty,
    );
  });

  test('the kinds are those of the contract', () {
    final contract = File('../../packages/contracts/openapi/attachments.yaml').readAsStringSync();
    final kinds = RegExp(r'enum: \[(receipt[^\]]+)\]').firstMatch(contract)!.group(1)!.split(', ');
    expect({for (final kind in AttachmentKind.values) kind.name}, kinds.toSet());
  });
}
