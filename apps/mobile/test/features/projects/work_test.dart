import 'package:flutter_test/flutter_test.dart';
import 'package:malyaty/app/app_strings.dart';
import 'package:malyaty/app/feature.dart';
import 'package:malyaty/app/feature_registry.dart';
import 'package:malyaty/core/money/money.dart';
import 'package:malyaty/features/projects/projects_feature.dart';
import 'package:material_ui/material_ui.dart' show Locale;

import 'support.dart';

void main() {
  AppStrings words(String language) => AppStrings(Locale(language), FeatureIndex(featureRegistry).strings);

  test('a week starts on Saturday, a month on its first', () {
    // The harness's day is a Tuesday.
    expect(weekStart('2026-12-22'), '2026-12-19');
    expect(weekStart('2026-12-19'), '2026-12-19');
    expect(weekStart('2026-12-18'), '2026-12-12');
    expect(monthStart('2026-12-22'), '2026-12-01');
    expect(addDays('2026-12-31', 1), '2027-01-01');
    expect(addDays('2028-03-01', -1), '2028-02-29');
  });

  test('time in words', () {
    expect(duration(words('en'), 0), '0 h');
    expect(duration(words('en'), 45), '45 min');
    expect(duration(words('en'), 210), '3 h 30 min');
    expect(duration(words('en'), 75000), '1,250 h');
    expect(roughly(words('en'), 599), '9 h 59 min');
    expect(roughly(words('en'), 2270), '38 h');
    expect(duration(words('ar'), 210), contains('30'));
  });

  test('a count takes its form in Arabic', () {
    final ar = words('ar');
    final said = {
      for (final n in [1, 2, 3, 11, 100]) counted(ar, 'projects.earned.each_hour', n, {'amount': 'س'}),
    };
    expect(said, hasLength(5));
  });

  test('whole units keep the currency, and are rounded', () {
    expect(wholeUnits(const Money(22368, 'EGP'), 2), const Money(22400, 'EGP'));
    expect(wholeUnits(const Money(1499, 'KWD'), 3), const Money(1000, 'KWD'));
    expect(wholeUnits(const Money(77, 'JPY'), 0), const Money(77, 'JPY'));
  });

  test('a share is never more than all of it, nor less than none', () {
    expect(percentOf(1, 4), 25);
    expect(percentOf(7, 4), 100);
    expect(percentOf(1, 0), 0);
    expect(percentOf(-1, 4), 0);
  });

  test('what is still to come is what was agreed and nobody was asked for', () {
    Project project({int? price, String billing = 'fixed', List<Map<String, dynamic>> stages = const []}) =>
        Project.fromJson(projectJson('p', 'P', price: price, billing: billing, rate: 100, stages: stages));
    final stages = [stageJson('a', 'A', 1000, status: 'paid'), stageJson('b', 'B', 500)];
    // With stages it is what they say, without it is the rest of the price, and by the hour nobody knows.
    expect(project(price: 5000, stages: stages).stillToCome?.amount, 500);
    expect(project(price: 5000).stillToCome?.amount, 5000);
    expect(project(billing: 'hourly').stillToCome, isNull);
  });

  test('what stays on the phone has no notes and no stages', () {
    final kept = Project.forPhone(projectJson('p', 'P', notes: 'سر', stages: [stageJson('a', 'A', 1000)]));
    expect('$kept', isNot(contains('سر')));
    expect(Project.fromJson(kept).milestones, isNull);
    expect(Project.fromJson(kept).name, 'P');
  });
}
