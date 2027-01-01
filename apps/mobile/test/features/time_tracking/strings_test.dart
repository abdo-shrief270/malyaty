import 'dart:io';

import 'package:flutter_test/flutter_test.dart';
import 'package:malyaty/app/app_strings.dart';
import 'package:malyaty/app/feature.dart';
import 'package:malyaty/app/feature_registry.dart';
import 'package:malyaty/core/api/api_failure.dart';
import 'package:malyaty/features/projects/projects_feature.dart';
import 'package:malyaty/features/time_tracking/domain/worked.dart';
import 'package:malyaty/features/time_tracking/l10n/strings_ar.dart';
import 'package:malyaty/features/time_tracking/l10n/strings_en.dart';
import 'package:malyaty/features/time_tracking/presentation/parts.dart';
import 'package:malyaty/features/time_tracking/time_tracking_feature.dart';
import 'package:material_ui/material_ui.dart' show Locale;

import 'support.dart' show timeJson;

void main() {
  test('it is registered after projects, whose screens it adds to', () {
    expect(featureRegistry.indexOf(timeTrackingFeature), greaterThan(featureRegistry.indexOf(projectsFeature)));
  });

  test('projects do not know it', () {
    for (final file in Directory('lib/features/projects').listSync(recursive: true).whereType<File>()) {
      expect(file.readAsStringSync(), isNot(contains('time_tracking_feature.dart')), reason: file.path);
    }
  });

  test('both languages have the same keys and placeholders, and take none of another feature or the shell', () {
    Set<String> placeholders(String text) => RegExp(r'\{(\w+)\}').allMatches(text).map((m) => m.group(1)!).toSet();
    expect(timeAr.keys.toSet(), timeEn.keys.toSet());
    final others = [
      AppStrings.values['ar']!,
      for (final feature in featureRegistry)
        if (feature != timeTrackingFeature) feature.strings['ar']!,
    ];
    for (final key in timeAr.keys) {
      expect(timeAr[key]!.trim(), isNotEmpty, reason: key);
      expect(placeholders(timeAr[key]!), placeholders(timeEn[key]!), reason: key);
      for (final other in others) {
        expect(other, isNot(contains(key)));
      }
    }
  });

  test('every key the code uses exists, and every string is used', () {
    final sources = Directory('lib/features/time_tracking')
        .listSync(recursive: true)
        .whereType<File>()
        .where((f) => f.path.endsWith('.dart') && !f.path.contains('l10n'))
        .map((f) => f.readAsStringSync())
        .join('\n');
    final used = RegExp(r"'(time(?:\.[a-z0-9_]+)+)'").allMatches(sources).map((m) => m.group(1)!).toSet();
    // The quick action, and names on the phone.
    const notStrings = {'time.create', 'time.home'};
    final made = {
      'nav.time',
      'home.widget.time_week',
      for (final field in ['hours', 'minutes']) 'time.form.$field',
      for (final problem in DurationProblem.values) 'time.form.missing.${problem.name}',
      for (var day = 1; day <= 7; day++) 'time.weekday.$day',
    };
    expect(used.difference(timeAr.keys.toSet()).difference(notStrings), isEmpty);
    expect(timeAr.keys, containsAll(made));
    expect(
      timeAr.keys.where((k) => !used.contains(k) && !made.contains(k) && !k.startsWith('activity.action.')),
      isEmpty,
    );
  });

  test('the error code of the contract has a sentence of its own', () {
    final contract = File('../../packages/contracts/openapi/time_tracking.yaml').readAsStringSync();
    final codes = RegExp(r'`(time_entry_[a-z]+)`').allMatches(contract).map((m) => m.group(1)!).toSet();
    // `time_entry_ids` is a field of an invoice.
    expect(codes.difference({'time_entry_ids'}), timeCodes.keys.toSet());
    for (final language in ['ar', 'en']) {
      final strings = AppStrings(Locale(language), FeatureIndex(featureRegistry).strings);
      for (final code in timeCodes.keys) {
        final said = workFailureMessage(
          strings,
          ConflictFailure(code: code, message: 'No.'),
          codes: timeCodes,
        );
        expect(said, strings.t('time.error.invoiced'));
      }
    }
  });

  test('the actions of the activity log are those of the API', () {
    final written = <String>{
      for (final file in Directory('../api/app/Modules/TimeTracking/Actions').listSync().whereType<File>())
        for (final match in RegExp(r"'(time_entry\.[a-z_]+)'").allMatches(file.readAsStringSync())) match.group(1)!,
    };
    expect({
      for (final key in timeAr.keys)
        if (key.startsWith('activity.action.')) key.substring('activity.action.'.length),
    }, written);
  });

  // The time that is typed -------------------------------------------------------------------------------------

  test('hours and minutes as they are typed', () {
    for (final (hours, minutes, all) in [
      ('3', '30', 210),
      ('3', '', 180),
      ('', '90', 90),
      ('٢', '١٥', 135),
      ('24', '', 1440),
      (' 1 ', '0', 60),
    ]) {
      expect(readDuration(hours, minutes), (minutes: all, problem: null), reason: '$hours:$minutes');
    }
    for (final (hours, minutes, problem) in [
      ('', '', DurationProblem.missing),
      ('0', '0', DurationProblem.missing),
      ('1.5', '', DurationProblem.hours),
      ('-1', '', DurationProblem.hours),
      ('1', '60', DurationProblem.minutes),
      ('', 'x', DurationProblem.minutes),
      ('24', '1', DurationProblem.long),
      ('', '1441', DurationProblem.long),
    ]) {
      expect(readDuration(hours, minutes), (minutes: null, problem: problem), reason: '$hours:$minutes');
    }
  });

  test('days keep the order of the API, and only a whole day has a sum', () {
    final entries = [
      for (final (id, minutes, day) in [('a', 60, '2026-12-22'), ('b', 30, '2026-12-22'), ('c', 20, '2026-12-20')])
        TimeEntry.fromJson(timeJson(id, minutes, day: day)),
    ];
    expect(
      [for (final day in timeDays(entries, hasMore: false)) (day.day, day.minutes)],
      [('2026-12-22', 90), ('2026-12-20', 20)],
    );
    expect(timeDays(entries, hasMore: true).last.minutes, isNull);
    expect(timeDays(entries, hasMore: true).first.minutes, 90);
  });

  test('time that can go on an invoice, by project, the most first', () {
    final open = openByProject([
      TimeEntry.fromJson(timeJson('a', 60, project: 'talks', projectName: 'Talks')),
      TimeEntry.fromJson(timeJson('b', 45)),
      TimeEntry.fromJson(timeJson('c', 45)),
    ]);
    expect([for (final (:project, :minutes) in open) '${project.id} $minutes'], ['shop 90', 'talks 60']);
  });
}
