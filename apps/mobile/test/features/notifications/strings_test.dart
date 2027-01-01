import 'dart:convert';
import 'dart:io';

import 'package:flutter_test/flutter_test.dart';
import 'package:malyaty/app/app_strings.dart';
import 'package:malyaty/app/feature.dart';
import 'package:malyaty/app/feature_registry.dart';
import 'package:malyaty/features/notifications/domain/app_notification.dart';
import 'package:malyaty/features/notifications/domain/preferences.dart';
import 'package:malyaty/features/notifications/l10n/strings_ar.dart';
import 'package:malyaty/features/notifications/l10n/strings_en.dart';
import 'package:malyaty/features/notifications/notifications_feature.dart';
import 'package:malyaty/features/notifications/presentation/parts.dart';
import 'package:malyaty/features/notifications/presentation/targets.dart';
import 'package:material_ui/material_ui.dart' show Locale, SizedBox;

void main() {
  test('the feature is registered, and asks for no permission', () {
    expect(featureRegistry, contains(notificationsFeature));
    expect(notificationsFeature.headerActions.single.permission, isNull);
    expect(notificationsFeature.settingsSections.single.permission, isNull);
  });

  test('both languages have the same keys and placeholders, and take none of another feature or the shell', () {
    Set<String> placeholders(String text) => RegExp(r'\{(\w+)\}').allMatches(text).map((m) => m.group(1)!).toSet();
    expect(notificationsAr.keys.toSet(), notificationsEn.keys.toSet());
    final others = [
      AppStrings.values['ar']!,
      for (final feature in featureRegistry)
        if (feature != notificationsFeature) feature.strings['ar']!,
    ];
    for (final key in notificationsAr.keys) {
      expect(notificationsAr[key]!.trim(), isNotEmpty, reason: key);
      expect(placeholders(notificationsAr[key]!), placeholders(notificationsEn[key]!), reason: key);
      for (final other in others) {
        expect(other, isNot(contains(key)));
      }
    }
  });

  test('every key the code uses exists, and every string is used', () {
    final sources = Directory('lib/features/notifications')
        .listSync(recursive: true)
        .whereType<File>()
        .where((f) => f.path.endsWith('.dart') && !f.path.contains('l10n'))
        .map((f) => f.readAsStringSync())
        .join('\n');
    final used = RegExp(r"'(notifications\.[a-z_0-9.]+)'").allMatches(sources).map((m) => m.group(1)!).toSet();
    expect(used.difference(notificationsAr.keys.toSet()), isEmpty);
    final made = {
      for (final days in NotificationPreferences.daysToChoose) 'notifications.preferences.days.$days',
      for (final way in ['push', 'email']) 'notifications.preferences.$way',
    };
    expect(notificationsAr.keys.toSet().difference({...used, ...made}), isEmpty);
    expect(notificationsAr.keys, containsAll(made));
  });

  test('the words are those of the web', () {
    // The web speaks of the browser there.
    const own = {'notifications.push.failed'};
    for (final (language, words) in [('ar', notificationsAr), ('en', notificationsEn)]) {
      final file = File('../web/layers/notifications/i18n/locales/$language.json');
      final web = <String, String>{};
      void flatten(Map<String, dynamic> json, String before) => json.forEach(
        (key, value) =>
            value is Map<String, dynamic> ? flatten(value, '$before$key.') : web['$before$key'] = value as String,
      );
      flatten(jsonDecode(file.readAsStringSync()) as Map<String, dynamic>, '');
      for (final MapEntry(:key, :value) in words.entries) {
        if (web[key] case final there? when !own.contains(key)) expect(value, there, reason: '$language $key');
      }
    }
  });

  test('tones, days and what opens are those of the contract', () {
    final contract = File('../../packages/contracts/openapi/notifications.yaml').readAsStringSync();
    expect(contract, contains('enum: [${NotificationTone.values.map((tone) => tone.name).join(', ')}]'));
    expect(contract, contains('enum: [${NotificationPreferences.daysToChoose.join(', ')}]'));
    final kinds = RegExp(r'kind: \{ type: string, description: "([^"]+) Ignore').firstMatch(contract)!.group(1)!;
    final named = RegExp('`([a-z_]+)`').allMatches(kinds).map((m) => m.group(1)!).toList();
    expect(named, hasLength(8));
    final features = FeatureIndex([
      Feature(key: 'budgets', screens: {'budgets': (_) => const SizedBox()}),
    ]);
    for (final kind in named) {
      expect(targetOf(features, kind, 'id'), isNotNull, reason: kind);
    }
    expect(targetOf(features, 'rocket', 'id'), isNull);
    expect(targetOf(features, 'due', null), isNull);
    expect(targetOf(FeatureIndex(const []), 'budget_month', '2026-12'), isNull);
  });

  test('hours and moments as people say them', () {
    AppStrings strings(String language) => AppStrings(Locale(language), notificationsFeature.strings);
    expect(hourWords(strings('ar'), '09:00'), '9 صباحًا');
    expect(hourWords(strings('ar'), '21:30'), '9:30 مساءً');
    expect(hourWords(strings('en'), '12:00'), '12:00 in the afternoon');
    expect(hourWords(strings('en'), '00:00'), '12:00 in the morning');
    expect(hourWords(strings('en'), 'later'), 'later');
    final now = DateTime(2027, 1, 1, 8);
    expect(momentWords(strings('en'), DateTime(2027, 1, 1, 7, 5), now), '7:05');
    expect(momentWords(strings('en'), DateTime(2026, 12, 31, 23), now), 'Yesterday');
    expect(momentWords(strings('en'), DateTime(2026, 12, 28), now), 'Dec 28, 2026');
    expect(momentWords(strings('ar'), DateTime(2027, 1, 28), DateTime(2027, 3, 1)), '28 يناير');
  });

  test('only what changes is sent', () {
    expect(editsToJson({const GroupPush('dues'): false, const GroupEmail('dues'): true, const DaysBefore(): 7}), {
      'groups': [
        {'key': 'dues', 'push': false, 'email': true},
      ],
      'days_before': 7,
    });
    expect(editsToJson({const Digest('weekly'): false}), {
      'digests': {'weekly': false},
    });
  });

  test('nothing about push is written to a log', () {
    for (final folder in ['lib/core/push', 'lib/features/notifications']) {
      for (final file in Directory(folder).listSync(recursive: true).whereType<File>()) {
        expect(file.readAsStringSync(), isNot(matches(r'\b(print|debugPrint|log)\(')), reason: file.path);
      }
    }
  });
}
