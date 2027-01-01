import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:malyaty/features/credit_cards/credit_cards_feature.dart';
import 'package:malyaty/features/credit_cards/domain/card.dart';
import 'package:malyaty/features/credit_cards/domain/settings_draft.dart';
import 'package:malyaty/features/scheduled/scheduled_feature.dart' show scheduledChangesProvider;
import 'package:material_ui/material_ui.dart';

import 'support.dart';

const _save = 'PUT /accounts/visa/card';

void main() {
  Future<CardHarness> edit(WidgetTester tester, {CardHarness? h, bool small = false}) async {
    final harness = h ?? CardHarness();
    await harness.start(tester, (context) => openCard(context, 'visa'), small: small);
    await tapKey(tester, 'card-settings');
    return harness;
  }

  String textOf(WidgetTester tester, String key) =>
      tester.widget<TextField>(find.descendant(of: byKey(key), matching: find.byType(TextField))).controller!.text;

  testWidgets('starts with what the API says now, and sends everything', (tester) async {
    final h = CardHarness();
    await h.start(tester, (context) => openCard(context, 'visa'), small: false);
    // Somebody else changed it since the page was loaded.
    h.cards = [cardJson('visa', 'بطاقة', settings: settingsJson(limit: 6000000, interest: '3.2500'))];
    await tapKey(tester, 'card-settings');
    expect(byKey('settings-from-now'), findsOneWidget);
    expect(textOf(tester, 'settings-limit'), '60,000');
    expect(textOf(tester, 'settings-monthly_interest_rate'), '3.25');
    await fill(tester, 'settings-due_day', '٢٨');
    await tapKey(tester, 'settings-save');
    expect(h.api.lastBody(_save), settingsJson(limit: 6000000, dueDay: 28));
    // What can be spent and the calendar listen to this, and go by the card's days.
    expect(h.container.read(scheduledChangesProvider), isNotNull);
    expect(find.text(t('cards.settings.done')), findsOneWidget);
    expect(byKey('settings-save'), findsNothing);
  });

  testWidgets('what is wrong is said, and brought into view', (tester) async {
    final h = await edit(tester);
    await fill(tester, 'settings-limit', '');
    await fill(tester, 'settings-statement_day', '32');
    await fill(tester, 'settings-min_payment_percent', '0');
    await fill(tester, 'settings-monthly_interest_rate', '100');
    await fill(tester, 'settings-late_fee', '1.2345');
    await tapKey(tester, 'settings-save');
    expect(h.api.sent(_save), isEmpty);
    expect(inside('settings-limit', t('validation.required')).hitTestable(), findsOneWidget);
    expect(inside('settings-statement_day', t('cards.settings.missing.day')), findsOneWidget);
    expect(
      inside('settings-min_payment_percent', t('cards.settings.missing.least', params: {'count': 2})),
      findsOneWidget,
    );
    expect(
      inside('settings-monthly_interest_rate', t('cards.settings.missing.percent', params: {'count': 4})),
      findsOneWidget,
    );
    // What is corrected is red no more.
    await fill(tester, 'settings-statement_day', '31');
    expect(inside('settings-statement_day', t('cards.settings.missing.day')), findsNothing);
  });

  testWidgets('a yearly fee needs its month, and no fee has none', (tester) async {
    final h = CardHarness()
      ..cards = [cardJson('visa', 'بطاقة', settings: settingsJson(annualFee: 0, annualMonth: null, reward: 'none'))];
    await edit(tester, h: h);
    expect(byKey('settings-annual_fee_month'), findsNothing);
    await fill(tester, 'settings-annual_fee', '600');
    await tapKey(tester, 'settings-save');
    expect(inside('settings-annual_fee_month', t('cards.settings.missing.month')), findsOneWidget);
    await tapKey(tester, 'settings-annual_fee_month');
    await tapKey(tester, 'month-3');
    await tapKey(tester, 'reward-points');
    expect(find.text(t('cards.settings.rate.points')), findsOneWidget);
    await fill(tester, 'settings-reward_rate', '2');
    await tapKey(tester, 'settings-save');
    final body = h.api.lastBody(_save);
    expect((body['annual_fee_month'], body['reward_type'], body['reward_rate']), (3, 'points', '2'));
  });

  testWidgets('a refusal of the API stands at its field', (tester) async {
    final h = await edit(tester);
    h.api.fails(
      _save,
      422,
      'validation_failed',
      details: {
        'fields': {
          'limit.amount': ['الحد أكبر مما نقبل.'],
        },
      },
    );
    await fill(tester, 'settings-cash_advance_fee_percent', '4');
    await tapKey(tester, 'settings-save');
    expect(inside('settings-limit', 'الحد أكبر').hitTestable(), findsOneWidget);
  });

  testWidgets('after an answer that did not come it looks whether it is saved', (tester) async {
    final h = await edit(tester);
    h.api.on(_save, (request) {
      h.save('visa', request);
      throw http.ClientException('lost');
    });
    await fill(tester, 'settings-due_day', '28');
    await tapKey(tester, 'settings-save');
    expect(find.text(t('cards.settings.done')), findsOneWidget);
    expect(byKey('settings-save'), findsNothing);
  });

  testWidgets('and says so when it is not, also after the next refusal', (tester) async {
    final h = await edit(tester);
    h.api.on(_save, (_) => throw http.ClientException('lost'));
    await fill(tester, 'settings-due_day', '28');
    await tapKey(tester, 'settings-save');
    expect(find.text(t('projects.unsure.change')), findsOneWidget);
    h.api.fails(_save, 429, 'rate_limited');
    await tapKey(tester, 'settings-save');
    expect(byKey('settings-unsure'), findsOneWidget);
  });

  testWidgets('does not open with an old answer', (tester) async {
    final h = CardHarness();
    await h.start(tester, (context) => openCard(context, 'visa'), small: false);
    h.api.fails('GET /accounts/visa/card', 503, 'unavailable');
    await tapKey(tester, 'card-settings');
    expect(byKey('settings-save'), findsNothing);
    h.api.json('GET /accounts/visa/card', {'data': h.cards.first});
    await tapText(tester, t('common.try_again'));
    expect(byKey('settings-save'), findsOneWidget);
  });

  testWidgets('who may not change it any more is told', (tester) async {
    final h = CardHarness();
    await h.start(tester, (context) => openCard(context, 'visa'), small: false);
    h.cards = [cardJson('visa', 'بطاقة', can: false)];
    await tapKey(tester, 'card-settings');
    expect(find.text(t('cards.no_change')), findsOneWidget);
  });

  testWidgets('typed changes are not lost without a question', (tester) async {
    await edit(tester);
    await fill(tester, 'settings-due_day', '28');
    await goBack(tester);
    expect(find.text(t('leave.title')), findsOneWidget);
  });

  for (final language in ['ar', 'en']) {
    testWidgets('fits a small phone with large text ($language)', (tester) async {
      await edit(tester, h: CardHarness(language: language), small: true);
      await scrollTo(tester, byKey('settings-reward_rate'));
      await fill(tester, 'settings-limit', '');
      await tapKey(tester, 'settings-save');
      expect(tester.takeException(), isNull);
    });
  }

  test('a percentage is read as people type it', () {
    expect(CardPercent.least.read('٢٫٥'), '2.5');
    expect(CardPercent.least.read('2.555'), isNull);
    expect(CardPercent.least.read(''), isNull);
    expect(CardPercent.interest.read(''), '0');
    expect(CardPercent.interest.read('99.9999'), '99.9999');
    expect(CardPercent.cashFee.read('100.01'), isNull);
    expect(CardPercent.cashFee.read('abc'), isNull);
  });

  test('the same settings are known as saved, however the API writes them', () {
    final draft = SettingsDraft('EGP', CardSettings.fromJson(settingsJson(interest: '3.2500', cashFee: '3.00')));
    expect(draft.isSavedAs(CardSettings.fromJson(settingsJson())), isTrue);
    expect(draft.isSavedAs(CardSettings.fromJson(settingsJson(dueDay: 26))), isFalse);
    expect(draft.isSavedAs(null), isFalse);
  });

  test('the parts of the limit are never more than all of it', () {
    CreditCard card(int used, int kept, {int limit = 100}) => CreditCard.fromJson(
      cardJson(
        'c',
        'c',
        settings: settingsJson(limit: limit),
        used: used,
        kept: kept,
      ),
    );
    expect(limitParts(card(17, 36)), (used: 17, kept: 36));
    expect(limitParts(card(150, 50)), (used: 100, kept: 0));
    expect(limitParts(card(80, 50)), (used: 80, kept: 20));
  });
}
