import 'dart:convert';
import 'dart:io';

import 'package:flutter_test/flutter_test.dart';
import 'package:malyaty/app/app_strings.dart';
import 'package:malyaty/app/feature.dart';
import 'package:malyaty/app/feature_registry.dart';
import 'package:malyaty/features/scheduled/domain/scheduled_draft.dart';
import 'package:malyaty/features/scheduled/domain/scheduled_item.dart';
import 'package:malyaty/features/scheduled/l10n/strings_ar.dart';
import 'package:malyaty/features/scheduled/l10n/strings_en.dart';
import 'package:malyaty/features/scheduled/presentation/parts.dart';
import 'package:malyaty/features/scheduled/scheduled_feature.dart';
import 'package:material_ui/material_ui.dart' show Locale;

void main() {
  test('the feature is registered under the keys of the manifest', () {
    expect(featureRegistry, contains(scheduledFeature));
    final manifest = File('../api/app/Modules/Scheduled/module.php').readAsStringSync();
    for (final key in [...scheduledFeature.screens.keys, ...scheduledFeature.homeWidgets.keys]) {
      expect(manifest, contains("'$key'"));
    }
  });

  test('both languages have the same keys and placeholders, and take none of another feature or the shell', () {
    Set<String> placeholders(String text) => RegExp(r'\{(\w+)\}').allMatches(text).map((m) => m.group(1)!).toSet();
    expect(scheduledAr.keys.toSet(), scheduledEn.keys.toSet());
    final others = [
      AppStrings.values['ar']!,
      for (final feature in featureRegistry)
        if (feature != scheduledFeature) feature.strings['ar']!,
    ];
    for (final key in scheduledAr.keys) {
      expect(scheduledAr[key]!.trim(), isNotEmpty, reason: key);
      // Arabic has a word of its own for two of them.
      if (!key.startsWith('scheduled.rhythm.')) {
        expect(placeholders(scheduledAr[key]!), placeholders(scheduledEn[key]!), reason: key);
      }
      for (final other in others) {
        expect(other, isNot(contains(key)));
      }
    }
  });

  test('every key the code uses exists, and every string is used', () {
    final sources = Directory('lib/features/scheduled')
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

    // Put together at run time, or read by the shell.
    final made = [
      for (final widget in scheduledFeature.homeWidgets.keys) 'home.widget.$widget',
      'nav.scheduled',
      for (final direction in FlowDirection.values)
        for (final key in [
          'directions.*',
          'each_time.*',
          'states.posted.*',
          'confirm.*.action',
          'confirm.*.title',
          'confirm.*.done',
          'confirm.account.*',
          'facts.account_*',
          'form.account.*',
          'form.title_hint.*',
          'plan.progress.*',
          'plan.ways.*',
          'plan.principal.*',
          'plan.principal_hint.*',
          'settle.action.*',
          'settle.title.*',
          'settle.text_loan.*',
          'settle.amount.*',
          'settle.done.*',
        ])
          'scheduled.${key.replaceFirst('*', direction.name)}',
      for (final frequency in Frequency.values) ...[
        'scheduled.units.${frequency.name}',
        for (final form in ['one', 'two', 'few', 'many', 'other']) 'scheduled.rhythm.${frequency.name}.$form',
      ],
      for (final kind in ScheduledKind.values) 'scheduled.kinds.${kind.api}',
      for (final end in ScheduleEnd.values) 'scheduled.ends.${end.name}',
      for (final mode in PostingMode.values) ...[
        'scheduled.modes.${mode.api}.title',
        'scheduled.modes.${mode.api}.hint',
      ],
      for (final problem in OccurrenceProblem.values) 'scheduled.problems.${problem.api}',
      for (final status in [ScheduledStatus.paused, ScheduledStatus.completed]) ...[
        'scheduled.statuses.${status.name}',
        'scheduled.status_text.${status.name}',
      ],
      for (final method in LoanMethod.values) ...[
        'scheduled.plan.methods.${method.name}.title',
        'scheduled.plan.methods.${method.name}.hint',
      ],
      for (final sort in ['loan_out', 'loan_in', 'parts', 'gameya']) ...[
        'scheduled.plan.still.$sort',
        'scheduled.plan.facts.total_$sort',
      ],
      for (final fact in ['each', 'count', 'rate', 'fee', 'turn', 'payout']) 'scheduled.plan.facts.$fact',
      for (final sum in ['total_outflow', 'total_inflow', 'total_gameya', 'interest', 'fee', 'above', 'payout'])
        'scheduled.plan.preview.$sum',
      'scheduled.form.title_hint.loan',
      'scheduled.form.title_hint.gameya',
      for (final what in ['skip', 'reopen', 'pause', 'resume', 'remove']) 'scheduled.$what.done',
    ];
    expect(scheduledAr.keys, containsAll(made));
    expect(
      scheduledAr.keys.where(
        (key) => !sources.contains("'$key'") && !made.contains(key) && !key.startsWith('activity.action.'),
      ),
      isEmpty,
    );
  });

  test('the words are those of the web', () {
    // The phone has no second page to open.
    const own = {'scheduled.unsure.look'};
    for (final (language, words) in [('ar', scheduledAr), ('en', scheduledEn)]) {
      final web = <String, String>{};
      void flatten(Map<String, dynamic> json, String before) => json.forEach(
        (key, value) =>
            value is Map<String, dynamic> ? flatten(value, '$before$key.') : web['$before$key'] = value as String,
      );
      flatten(
        jsonDecode(File('../web/layers/scheduled/i18n/locales/$language.json').readAsStringSync())
            as Map<String, dynamic>,
        '',
      );
      for (final MapEntry(:key, :value) in words.entries) {
        final there = web[key.replaceFirst('activity.action.', 'activity.actions.')];
        if (there != null && !own.contains(key)) expect(value, there, reason: '$language $key');
      }
      // The name of the module in the settings.
      final shell = asMap(jsonDecode(File('../web/i18n/locales/$language.json').readAsStringSync()), 'modules');
      final module = asMap(shell, 'scheduled');
      expect(AppStrings.values[language]!['modules.scheduled.name'], module['name']);
      expect(AppStrings.values[language]!['modules.scheduled.description'], module['description']);
      expect(words['nav.scheduled'], module['name']);
    }
  });

  test('kinds, rhythms, statuses and problems are those of the contract', () {
    final contract = File('../../packages/contracts/openapi/scheduled.yaml').readAsStringSync();
    Matcher lists(Iterable<String> names) => contains('enum: [${names.join(', ')}');
    String part(String name) => contract.substring(contract.indexOf('    $name:'));
    Set<String> values(String schema) =>
        RegExp(r'enum: \[([^\]]+)\]').firstMatch(part(schema))!.group(1)!.split(', ').toSet();
    expect({for (final kind in ScheduledKind.values) kind.api}, values('ScheduledKind'));
    expect({for (final direction in FlowDirection.values) direction.name}, values('ScheduledDirection'));
    expect({for (final frequency in Frequency.values) frequency.name}, values('ScheduledFrequency'));
    expect({for (final mode in PostingMode.values) mode.api}, values('ScheduledPostingMode'));
    expect({for (final status in ScheduledStatus.values) status.name}, values('ScheduledItemStatus'));
    expect(part('ScheduledOccurrence'), lists(OccurrenceStatus.values.map((status) => status.name)));
    expect(part('ScheduledOccurrence'), lists(OccurrenceProblem.values.map((problem) => problem.api)));
    expect(contract, contains('maximum: $maxInterval'));
    expect(contract, contains('maximum: $maxTimes'));
    expect({for (final method in LoanMethod.values) method.name}, values('LoanInput'));
    expect(contract, contains('maxLength: $maxTitle'));
  });

  test('says how often in both languages', () {
    String said(String language, Frequency frequency, int interval) => rhythmWords(
      AppStrings(Locale(language), FeatureIndex(featureRegistry).strings),
      (frequency: frequency, interval: interval),
    );
    expect(said('ar', Frequency.monthly, 1), 'كل شهر');
    expect(said('ar', Frequency.monthly, 2), 'كل شهرين');
    expect(said('ar', Frequency.monthly, 6), 'كل 6 أشهر');
    expect(said('ar', Frequency.custom, 45), 'كل 45 يومًا');
    expect(said('en', Frequency.quarterly, 1), 'Every 3 months');
    expect(said('en', Frequency.weekly, 2), 'Every 2 weeks');
  });

  test('the actions of the activity log are those of the API', () {
    final sources = Directory('../api/app/Modules/Scheduled')
        .listSync(recursive: true)
        .whereType<File>()
        .where((file) => file.path.endsWith('.php'))
        .map((file) => file.readAsStringSync())
        .join('\n');
    for (final key in scheduledAr.keys.where((key) => key.startsWith('activity.action.'))) {
      expect(sources, contains(key.split('.').last), reason: key);
    }
    final whole = RegExp(r"'(scheduled_item\.[a-z_]+)'").allMatches(sources).map((match) => match.group(1)!);
    for (final action in whole.toSet()) {
      expect(scheduledAr, contains('activity.action.$action'));
    }
  });
}

Map<String, dynamic> asMap(Object? json, String key) => (json! as Map<String, dynamic>)[key] as Map<String, dynamic>;
