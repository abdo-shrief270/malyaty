import 'dart:io';

import 'package:flutter_test/flutter_test.dart';
import 'package:malyaty/app/feature.dart';
import 'package:malyaty/app/feature_registry.dart';
import 'package:malyaty/features/assistant/assistant_feature.dart';
import 'package:malyaty/features/assistant/domain/chat_photo.dart';
import 'package:malyaty/features/assistant/domain/conversation.dart';
import 'package:malyaty/features/assistant/domain/insight.dart';
import 'package:malyaty/features/assistant/l10n/strings_ar.dart';
import 'package:lucide_icons_flutter/lucide_icons.dart';

void main() {
  test('every string is used, and those put together at run time exist', () {
    final sources = Directory('lib/features/assistant')
        .listSync(recursive: true)
        .whereType<File>()
        .where((file) => !file.path.contains('l10n'))
        .map((file) => file.readAsStringSync())
        .join('\n');
    final used = RegExp(r"'([a-z_]+(?:\.[a-z0-9_]+)+)'").allMatches(sources).map((match) => match.group(1)!).toSet();
    final made = [
      'nav.assistant',
      'home.widget.ask_assistant',
      'home.widget.month_insight',
      for (final starter in ['spent', 'food', 'owed', 'left', 'account']) 'assistant.starters.$starter',
      for (final problem in AnswerProblem.values) 'assistant.failed.${problem.api}',
      for (final origin in PhotoOrigin.values) 'assistant.photo.${origin.name}',
      for (final problem in PhotoProblem.values) 'assistant.photo.${problem.name}',
      for (final tone in [InsightTone.good, InsightTone.watch]) 'assistant.insight.${tone.name}',
      for (final reason in ReportReason.values) 'assistant.report.${reason.name}',
    ];
    expect(assistantAr.keys, containsAll(made));
    expect(assistantAr.keys.where((key) => !used.contains(key) && !made.contains(key)), isEmpty);
  });

  test('the states and kinds are those of the contract', () {
    final contract = File('../../packages/contracts/openapi/assistant.yaml').readAsStringSync();
    String list(Iterable<String> values) => 'enum: [${values.join(', ')}';
    expect(contract, contains('${list(InsightStatus.values.map((each) => each.name))}]'));
    expect(contract, contains('${list(InsightTone.values.map((each) => each.name))}]'));
    expect(contract, contains('${list(MessageStatus.values.map((each) => each.name))}]'));
    expect(contract, contains('${list(ActionStatus.values.map((each) => each.name))}]'));
    expect(contract, contains('${list(AnswerProblem.values.map((each) => each.api))}, null]'));
  });

  test('every icon of a card is known', () {
    final icons = FeatureIndex(featureRegistry);
    final others = ['briefcase', 'calendar-clock', 'clock', 'file-text', 'hand-coins', 'settings', 'wallet'];
    for (final name in [...assistantFeature.icons.keys, ...others, 'flag', 'mail', 'send']) {
      expect(icons.icon(name), isNot(LucideIcons.circle), reason: name);
    }
  });
}
