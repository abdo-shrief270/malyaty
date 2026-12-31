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
    const stored = {
      'auth.token',
      'auth.user',
      'workspace.selected',
      'lock.settings',
      'lock.on',
      'app.locale',
      'app.installed',
    };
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
      for (final action in ['up', 'down', 'show', 'hide']) 'home.arrange.$action',
      for (final platform in ['web', 'android', 'ios']) 'devices.platform.$platform',
      for (final code in ['ar', 'en']) 'language.$code',
      for (final type in ['personal', 'business']) 'workspace.type.$type',
      for (final persona in ['essentials', 'freelancer', 'business']) ...[
        'workspace.persona.$persona',
        'workspace.persona.${persona}_help',
      ],
      for (final persona in ['essentials', 'freelancer']) 'workspace.name_default.$persona',
      for (final action in ['view', 'create', 'update', 'delete', 'approve', 'export', 'manage'])
        'permission.action.$action',
      for (final metric in ['ai_credits', 'storage_bytes', 'webhook_events', 'api_requests', 'members'])
        'usage.metric.$metric',
      for (final action in [
        'member.invited',
        'member.joined',
        'member.removed',
        'member.updated',
        'module.disabled',
        'module.enabled',
        'role.created',
        'role.deleted',
        'role.updated',
        'subscription.started',
        'ui_prefs.updated',
        'workspace.created',
        'workspace.deleted',
        'workspace.ownership_transferred',
        'workspace.restored',
        'workspace.updated',
      ])
        'activity.action.$action',
    ]) {
      expect(ar, contains(key));
    }

    // Nothing is translated that no screen shows.
    const dynamicPrefixes = {
      'activity.action',
      'date',
      'devices.platform',
      'home.widget',
      'language',
      'workspace.type',
      'workspace.persona',
      'workspace.name_default',
      'permission',
      'usage.metric',
    };
    final unused = ar.keys.where(
      (key) =>
          !used.contains(key) &&
          !const {'home.arrange.up', 'home.arrange.down', 'home.arrange.show', 'home.arrange.hide'}.contains(key) &&
          !key.startsWith('modules.') &&
          !key.startsWith('country.') &&
          !key.startsWith('currency.') &&
          !dynamicPrefixes.any((prefix) => key.startsWith('$prefix.')),
    );
    expect(unused, isEmpty);
  });

  test('every widget of the home screen has a name for arranging it, and no name is without one', () {
    final widgets = {for (final feature in featureRegistry) ...feature.homeWidgets.keys};
    for (final language in ['ar', 'en']) {
      final names = {
        ...AppStrings.values[language]!,
        for (final feature in featureRegistry) ...feature.strings[language]!,
      }.keys.where((key) => key.startsWith('home.widget.'));
      expect(names.toSet(), {for (final key in widgets) 'home.widget.$key'}, reason: language);
    }
  });

  test('Arabic has one word for one thing', () {
    // "Workspace" is always مساحة العمل: مساحة alone is a space of any kind. Storage space is the one exception.
    final bareSpace = RegExp('مساح(ة|ات|تك)(?! ?(ال)?عمل)');
    for (final MapEntry(:key, :value) in ar.entries) {
      if (key.startsWith('country.') || key.startsWith('currency.') || key == 'usage.metric.storage_bytes') continue;
      expect(value, isNot(contains(bareSpace)), reason: key);
      expect(value, isNot(contains('الدخول بخطوتين')), reason: '$key: it is التحقق بخطوتين');
    }
    expect(ar['two_factor.title'], 'التحقق بخطوتين');
    expect(ar['usage.plan'], contains('باقتك'));
    for (final key in ['error.quota', 'features.unavailable.plan', 'activity.action.subscription.started']) {
      expect(ar[key], isNot(contains('خطة')), reason: '$key: a plan is باقة');
    }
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
