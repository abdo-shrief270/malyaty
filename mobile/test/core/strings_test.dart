import 'dart:io';

import 'package:flutter/widgets.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:malyaty/app/app_strings.dart';
import 'package:malyaty/app/feature_registry.dart';

void main() {
  final ar = AppStrings.values['ar']!;
  final en = AppStrings.values['en']!;
  Set<String> placeholders(String text) => RegExp(r'\{(\w+)\}').allMatches(text).map((m) => m.group(1)!).toSet();

  test('every string exists in Arabic and English, with the same placeholders', () {
    expect(ar.keys.toSet().difference(en.keys.toSet()), isEmpty, reason: 'missing in English');
    expect(en.keys.toSet().difference(ar.keys.toSet()), isEmpty, reason: 'missing in Arabic');
    for (final key in ar.keys) {
      expect(ar[key]!.trim(), isNotEmpty, reason: key);
      expect(en[key]!.trim(), isNotEmpty, reason: key);
      expect(placeholders(ar[key]!), placeholders(en[key]!), reason: key);
    }
  });

  test('the features bring both languages too', () {
    for (final feature in featureRegistry) {
      expect(feature.strings['ar']?.keys.toSet(), feature.strings['en']?.keys.toSet(), reason: feature.key);
    }
  });

  test('every key the code uses exists', () {
    final sources = Directory('lib')
        .listSync(recursive: true)
        .whereType<File>()
        .where((f) => f.path.endsWith('.dart') && !f.path.contains('l10n'))
        .map((f) => f.readAsStringSync())
        .join('\n');

    // Whatever is quoted and starts with the first word of a known key is meant as a key...
    final prefixes = ar.keys.map((key) => key.split('.').first).toSet();
    // ...except the names of stored values.
    const stored = {'auth.token', 'auth.user', 'workspace.selected', 'lock.settings', 'app.locale', 'app.installed'};
    final used = RegExp(r"'([a-z_]+(?:\.[a-z0-9_]+)+)'")
        .allMatches(sources)
        .map((m) => m.group(1)!)
        .where((key) => prefixes.contains(key.split('.').first) && !key.endsWith('.dart') && !stored.contains(key))
        .toSet();
    expect(used.length, greaterThan(200));
    expect(used.difference(ar.keys.toSet()), isEmpty);

    // Keys put together at run time: every value the contracts allow.
    for (final key in [
      for (var month = 1; month <= 12; month++) 'date.month.$month',
      for (final platform in ['web', 'android', 'ios']) 'devices.platform.$platform',
      for (final code in ['ar', 'en']) 'language.$code',
      for (final type in ['personal', 'business']) ...['workspace.type.$type', 'workspace.type.${type}_help'],
      for (final action in ['view', 'create', 'update', 'delete', 'approve', 'export', 'manage'])
        'permission.action.$action',
      for (final metric in ['ai_credits', 'storage_bytes', 'webhook_events', 'api_requests', 'members'])
        'usage.metric.$metric',
    ]) {
      expect(ar, contains(key));
    }

    // Nothing is translated that no screen shows.
    const dynamicPrefixes = {'date', 'devices.platform', 'language', 'workspace.type', 'permission', 'usage.metric'};
    final unused = ar.keys.where(
      (key) =>
          !used.contains(key) &&
          !key.startsWith('modules.') &&
          !key.startsWith('country.') &&
          !dynamicPrefixes.any((prefix) => key.startsWith('$prefix.')),
    );
    expect(unused, isEmpty);
  });

  test('replaces placeholders and shows a missing key as itself', () {
    const strings = AppStrings(Locale('en'));
    expect(strings.t('home.greeting', {'name': 'Sara'}), 'Hi Sara');
    expect(strings.t('no.such.key'), 'no.such.key');
    expect(strings.maybe('no.such.key'), isNull);
  });

  test('the product name is written only in the string files', () {
    final names = RegExp('Malyaty|ماليّاتي');
    for (final file in Directory('lib').listSync(recursive: true).whereType<File>()) {
      if (file.path.contains('l10n')) continue;
      expect(names.hasMatch(file.readAsStringSync()), isFalse, reason: file.path);
    }
  });

  test('layout uses start and end, never left and right', () {
    final sided = RegExp(
      r'EdgeInsets\.only\([^)]*(left|right):|EdgeInsets\.fromLTRB|Alignment\.(center|top|bottom)(Left|Right)|'
      r'TextAlign\.(left|right)|Positioned\(\s*(left|right):|BorderRadius\.only',
    );
    for (final file in Directory('lib').listSync(recursive: true).whereType<File>()) {
      expect(sided.hasMatch(file.readAsStringSync()), isFalse, reason: file.path);
    }
  });
}
