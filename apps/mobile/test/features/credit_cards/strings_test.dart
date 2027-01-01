import 'dart:convert';
import 'dart:io';

import 'package:flutter_test/flutter_test.dart';
import 'package:malyaty/app/app_strings.dart';
import 'package:malyaty/app/feature_registry.dart';
import 'package:malyaty/features/credit_cards/credit_cards_feature.dart';
import 'package:malyaty/features/credit_cards/domain/card.dart';
import 'package:malyaty/features/credit_cards/l10n/strings_ar.dart';
import 'package:malyaty/features/credit_cards/l10n/strings_en.dart';

void main() {
  final contract = File('../../packages/contracts/openapi/credit_cards.yaml').readAsStringSync();

  test('the feature is registered', () => expect(featureRegistry, contains(creditCardsFeature)));

  test('both languages have the same keys and placeholders, and take none of another feature or the shell', () {
    Set<String> placeholders(String text) => RegExp(r'\{(\w+)\}').allMatches(text).map((m) => m.group(1)!).toSet();
    expect(creditCardsAr.keys.toSet(), creditCardsEn.keys.toSet());
    final others = [
      AppStrings.values['ar']!,
      for (final feature in featureRegistry)
        if (feature != creditCardsFeature) feature.strings['ar']!,
    ];
    for (final key in creditCardsAr.keys) {
      expect(creditCardsAr[key]!.trim(), isNotEmpty, reason: key);
      // One and two are said without the number.
      if (!RegExp(r'\.(one|two)$').hasMatch(key)) {
        expect(placeholders(creditCardsAr[key]!), placeholders(creditCardsEn[key]!), reason: key);
      }
      for (final other in others) {
        expect(other, isNot(contains(key)));
      }
    }
  });

  test('every key the code uses exists, and every string is used', () {
    final sources = [
      for (final file in Directory('lib/features/credit_cards').listSync(recursive: true).whereType<File>())
        if (file.path.endsWith('.dart') && !file.path.contains('l10n')) file.readAsStringSync(),
    ].join('\n');
    final used = RegExp(r"'(cards(?:\.[a-z0-9_]+)+)'").allMatches(sources).map((m) => m.group(1)!).toSet();
    const forms = ['one', 'two', 'few', 'many', 'other'];
    final made = {
      'nav.cards',
      'home.widget.card_due',
      for (final counted in ['cards.pay.in', 'cards.pay.late', 'cards.rewards.points'])
        for (final form in forms) '$counted.$form',
      for (final what in ['used', 'kept', 'available']) 'cards.limit.$what',
      for (final status in StatementStatus.values) 'cards.statements.states.${status.name}',
      for (final kind in SuggestionKind.values) ...[
        'cards.suggestions.${kind.api}',
        'cards.suggestions.names.${kind.api}',
        'cards.fee.title.${kind.api}',
      ],
      for (final what in ['record', 'no']) 'cards.suggestions.$what',
      for (final type in RewardType.values) 'cards.settings.rewards.${type.name}',
      for (final type in ['cashback', 'points']) ...[
        'cards.rewards.title.$type',
        'cards.rewards.add_title.$type',
        'cards.settings.rate.$type',
        'cards.settings.rate_hint.$type',
      ],
    };
    const beginnings = {'cards.pay.in', 'cards.pay.late', 'cards.rewards.points'};
    final known = creditCardsAr.keys.toSet();
    expect(made.difference(known), isEmpty);
    expect(used.difference(known).difference(beginnings), isEmpty);
    expect(known.where((k) => !used.contains(k) && !made.contains(k) && !k.startsWith('activity.action.')), isEmpty);
  });

  test('the words are those of the web', () {
    const own = {'nav.cards', 'home.widget.card_due', 'cards.open', 'cards.day'};
    for (final (language, strings) in [('ar', creditCardsAr), ('en', creditCardsEn)]) {
      Map<String, String> flat(Map<String, dynamic> json, [String start = '']) => {
        for (final MapEntry(:key, :value) in json.entries)
          if (value is Map<String, dynamic>) ...flat(value, '$start$key.') else '$start$key': '$value',
      };
      final web = flat(
        jsonDecode(File('../web/layers/credit_cards/i18n/locales/$language.json').readAsStringSync())
            as Map<String, dynamic>,
      );
      for (final MapEntry(:key, :value) in strings.entries) {
        if (own.contains(key)) continue;
        expect(value, web[key.replaceFirst('activity.action.', 'activity.actions.')], reason: '$language $key');
      }
    }
  });

  test('the values are those of the contract', () {
    Set<String> of(String start) =>
        RegExp('$start: \\{ type: string, enum: \\[([^\\]]+)\\]').firstMatch(contract)!.group(1)!.split(', ').toSet();
    expect({for (final kind in SuggestionKind.values) kind.api}, of('CardSuggestionKind'));
    expect({for (final type in RewardType.values) type.name}, of('reward_type'));
    expect(contract, contains('enum: [open, partial, paid, overdue]'));
  });
}
