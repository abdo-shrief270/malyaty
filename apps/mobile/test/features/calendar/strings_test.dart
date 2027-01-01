import 'dart:io';

import 'package:flutter_test/flutter_test.dart';
import 'package:lucide_icons_flutter/lucide_icons.dart';
import 'package:malyaty/app/app_strings.dart';
import 'package:malyaty/app/feature_registry.dart';
import 'package:malyaty/features/calendar/calendar_feature.dart';
import 'package:malyaty/features/calendar/domain/calendar.dart';
import 'package:malyaty/features/calendar/l10n/strings_ar.dart';
import 'package:malyaty/features/calendar/l10n/strings_en.dart';

void main() {
  test('the feature is registered, with the icon of its entry', () {
    expect(featureRegistry, contains(calendarFeature));
    expect(calendarFeature.icons['calendar-days'], LucideIcons.calendarDays);
  });

  test('both languages have the same keys and placeholders, and take none of another feature or the shell', () {
    Set<String> placeholders(String text) => RegExp(r'\{(\w+)\}').allMatches(text).map((m) => m.group(1)!).toSet();
    expect(calendarAr.keys.toSet(), calendarEn.keys.toSet());
    final others = [
      AppStrings.values['ar']!,
      for (final feature in featureRegistry)
        if (feature != calendarFeature) feature.strings['ar']!,
    ];
    for (final key in calendarAr.keys) {
      expect(calendarAr[key]!.trim(), isNotEmpty, reason: key);
      // One and two are said without the number.
      if (!RegExp(r'\.(one|two)$').hasMatch(key)) {
        expect(placeholders(calendarAr[key]!), placeholders(calendarEn[key]!), reason: key);
      }
      for (final other in others) {
        expect(other, isNot(contains(key)));
      }
    }
  });

  test('every key the code uses exists, and every string is used', () {
    final sources = [
      for (final file in Directory('lib/features/calendar').listSync(recursive: true).whereType<File>())
        if (file.path.endsWith('.dart') && !file.path.contains('l10n')) file.readAsStringSync(),
    ].join('\n');
    final used = RegExp(r"'(calendar(?:\.[a-z0-9_]+)+)'").allMatches(sources).map((m) => m.group(1)!).toSet();
    final made = {
      'nav.calendar',
      'calendar.still_in',
      'calendar.still_out',
      for (var day = 1; day <= 7; day++) 'calendar.letter.$day',
      for (final count in ['one', 'two', 'few', 'many', 'other']) 'calendar.entries.$count',
      for (final part in FeedPart.values) ...['calendar.phone.${part.word}', 'calendar.phone.short.${part.word}'],
    };
    final known = calendarAr.keys.toSet();
    expect(made.difference(known), isEmpty);
    expect(
      used.difference(known).difference({'calendar.view', 'calendar.create', 'calendar.entries', 'calendar.yaml'}),
      isEmpty,
    );
    expect(known.where((k) => !used.contains(k) && !made.contains(k) && !k.startsWith('activity.action.')), isEmpty);
  });
}
