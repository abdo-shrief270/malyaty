import 'dart:io';

import 'package:flutter_test/flutter_test.dart';
import 'package:malyaty/app/app_strings.dart';
import 'package:malyaty/app/feature.dart';
import 'package:malyaty/app/feature_registry.dart';
import 'package:malyaty/core/api/api_failure.dart';
import 'package:malyaty/features/projects/l10n/strings_ar.dart';
import 'package:malyaty/features/projects/l10n/strings_en.dart';
import 'package:malyaty/features/projects/projects_feature.dart';
import 'package:material_ui/material_ui.dart' show Locale;

void main() {
  final contract = File('../../packages/contracts/openapi/projects.yaml').readAsStringSync();

  test('the feature is registered', () => expect(featureRegistry, contains(projectsFeature)));

  test('both languages have the same keys and placeholders, and take none of another feature or the shell', () {
    Set<String> placeholders(String text) => RegExp(r'\{(\w+)\}').allMatches(text).map((m) => m.group(1)!).toSet();
    expect(projectsAr.keys.toSet(), projectsEn.keys.toSet());
    final others = [
      AppStrings.values['ar']!,
      for (final feature in featureRegistry)
        if (feature != projectsFeature) feature.strings['ar']!,
    ];
    for (final key in projectsAr.keys) {
      expect(projectsAr[key]!.trim(), isNotEmpty, reason: key);
      // One and two are said without the number in Arabic.
      if (!RegExp(r'\.(zero|one|two)$').hasMatch(key)) {
        expect(placeholders(projectsAr[key]!), placeholders(projectsEn[key]!), reason: key);
      }
      for (final other in others) {
        expect(other, isNot(contains(key)));
      }
    }
  });

  test('every key the code uses exists, and every string is used', () {
    final sources = [
      // Time and invoices use the words about work too.
      for (final feature in ['projects', 'time_tracking'])
        for (final file in Directory('lib/features/$feature').listSync(recursive: true).whereType<File>())
          if (file.path.endsWith('.dart') && !file.path.contains('l10n')) file.readAsStringSync(),
    ].join('\n');
    final permissions = {
      for (final action in ['view', 'create', 'update', 'delete', 'manage']) 'projects.$action',
    };
    const notStrings = {'projects.home'};
    final known = projectsAr.keys.toSet();
    final used = RegExp(r"'((?:projects|work)(?:\.[a-z0-9_]+)+)'").allMatches(sources).map((m) => m.group(1)!).toSet();
    const forms = ['zero', 'one', 'two', 'few', 'many', 'other'];
    // Put together at run time, or read by the shell.
    final made = {
      'nav.projects',
      'home.widget.projects_active',
      for (final status in ProjectStatus.values) 'projects.status.${status.name}',
      for (final show in ['active', 'lead', 'done', 'all']) 'projects.chips.$show',
      for (final billing in BillingType.values) ...[
        'projects.billing.${billing.name}',
        'projects.form.${billing.name}',
        'projects.form.${billing.name}_hint',
      ],
      for (final key in ['name', 'contact', 'rate', 'ends_before']) 'projects.form.missing.$key',
      for (final key in ['starts_on', 'ends_on']) 'projects.form.$key',
      for (final key in ['each_hour', 'each_hour_after'])
        for (final form in forms.skip(1)) 'projects.earned.$key.$form',
      for (final key in ['each_time', 'each_time_after']) 'projects.earned.$key',
      for (final form in forms) 'projects.widget.stages.$form',
    };
    expect(known, containsAll(made));
    expect(used.difference(known).difference(permissions).difference(notStrings), {'projects.widget.stages'});
    expect(known.where((k) => !used.contains(k) && !made.contains(k) && !k.startsWith('activity.action.')), isEmpty);
  });

  test('states and ways to be paid are those of the contract', () {
    Set<String> values(String schema) =>
        RegExp('$schema:\\n\\s+type: string\\n\\s+enum: \\[([^\\]]+)\\]')
            .firstMatch(contract)!
            .group(1)!
            .split(', ')
            .toSet();
    expect({for (final status in ProjectStatus.values) status.name}, values('ProjectStatus'));
    expect({for (final billing in BillingType.values) billing.name}, values('ProjectBillingType'));
    expect(contract, contains('enum: [${MilestoneStatus.values.map((status) => status.name).join(', ')}]'));
  });

  test('every error code of the contract has a sentence of its own', () {
    final codes = RegExp(r'`(?:409 )?((?:project_(?:is|in)|milestone_(?:is|on|not)|due_has|idempotency_in)_[a-z_]+)`')
        .allMatches(contract)
        .map((m) => m.group(1)!)
        .toSet();
    expect(codes, {
      'project_is_billed',
      'project_in_use',
      'milestone_is_fixed',
      'milestone_on_invoice',
      'milestone_not_planned',
      'milestone_not_due',
      'due_has_payments',
      'idempotency_in_progress',
    });
    for (final language in ['ar', 'en']) {
      final strings = AppStrings(Locale(language), FeatureIndex(featureRegistry).strings);
      final said = {
        for (final code in {...codes, 'idempotency_key_reused'})
          workFailureMessage(strings, ConflictFailure(code: code, message: 'From the API.')),
      };
      expect(said, hasLength(codes.length + 1));
      expect(said, isNot(contains('From the API.')));
    }
  });

  test('the actions of the activity log are those of the API', () {
    final written = <String>{
      for (final file in Directory('../api/app/Modules/Projects/Actions').listSync().whereType<File>())
        for (final match in RegExp(
          r"'((?:project|milestone)\.(?:created|updated|deleted|due|undone))'",
        ).allMatches(file.readAsStringSync()))
          match.group(1)!,
    };
    expect({
      for (final key in projectsAr.keys)
        if (key.startsWith('activity.action.')) key.substring('activity.action.'.length),
    }, written);
  });
}
