import 'package:flutter_test/flutter_test.dart';
import 'package:malyaty/features/holdings/holdings_feature.dart';
import 'package:material_ui/material_ui.dart' show SizedBox;

import '../goals/support.dart' show chooseDay;
import 'support.dart';

/// The page of one thing that is owned.
void main() {
  Future<OwnedHarness> open(
    WidgetTester tester,
    String id, {
    String language = 'ar',
    List<String> permissions = ownerRights,
    void Function(OwnedHarness h)? prepare,
  }) async {
    final h = OwnedHarness(language: language, permissions: permissions);
    prepare?.call(h);
    await h.start(tester, (context) => openHolding(context, id));
    return h;
  }

  for (final language in ['ar', 'en']) {
    testWidgets('gold: why it is worth that, and what it cost ($language)', (tester) async {
      final h = await open(tester, 'gold', language: language);
      expect(inside('holding-worth', '248,000'), findsOneWidget);
      expect(byKey('holding-value'), findsNothing, reason: 'its weight and the price say it');
      await scrollTo(tester, byKey('since-bought'));
      expect(inside('since-bought', '48,000'), findsOneWidget);
      expect(find.text(h.s('worth.price.is_world')), findsOneWidget);
      await tapKey(tester, 'type-price');
      expect(inside('price-known', '6,200'), findsOneWidget);
      expect(tester.takeException(), isNull);
    });
  }

  testWidgets('an own price, and back to the world price', (tester) async {
    final h = await open(tester, 'gold');
    await tapKey(tester, 'type-price');
    await tapKey(tester, 'price-save');
    expect(find.text(t('worth.price.missing')), findsOneWidget);
    await fill(tester, 'price-amount', '6400');
    await tapKey(tester, 'price-save');
    expect(find.text(t('worth.price.saved')), findsOneWidget);
    await scrollTo(tester, find.text(t('worth.price.is_own')));
    await tapKey(tester, 'type-price');
    await tapKey(tester, 'price-take-away');
    expect(h.api.lastBody('PUT /metal-prices/override'), {
      'metal': 'gold',
      'karat': 21,
      'price_on': today,
      'price_per_gram': null,
    });
  });

  testWidgets('a new estimate, today and on an earlier day', (tester) async {
    final h = await open(tester, 'car');
    await tapKey(tester, 'holding-value');
    await tapKey(tester, 'value-save');
    expect(find.text(t('worth.value.missing')), findsOneWidget);
    await fill(tester, 'value-amount', '460000');
    await tapKey(tester, 'value-save');
    // The workspace may have another day: the API says which one it is.
    expect(h.api.lastBody('POST /holdings/car/valuations'), {'amount': money(46000000)});
    expect(inside('holding-worth', '460,000'), findsOneWidget);
    await tapKey(tester, 'holding-value');
    await fill(tester, 'value-amount', '480000');
    await tapKey(tester, 'form-day');
    await chooseDay(tester, '15');
    await tapKey(tester, 'value-save');
    expect(h.api.lastBody('POST /holdings/car/valuations')['valued_on'], '2026-12-15');
  });

  testWidgets('a lost estimate is sent again with its key', (tester) async {
    final h = await open(tester, 'car');
    await tapKey(tester, 'holding-value');
    await fill(tester, 'value-amount', '460000');
    h.api.on('POST /holdings/car/valuations', (request) {
      h.value('car', request);
      return FakeApi.error(502, 'server_error', 'No.');
    });
    await tapKey(tester, 'value-save');
    expect(find.text(t('worth.value.unsure.lost')), findsOneWidget);
    h.knowsHolding('car');
    await tapKey(tester, 'value-save');
    expect(h.addedOnce, 1);
  });

  testWidgets('sold: since which day, what it brought, and still mine after all', (tester) async {
    final h = await open(tester, 'car');
    await tapKey(tester, 'holding-end');
    await tapKey(tester, 'end-save');
    expect(h.api.lastBody('PATCH /holdings/car'), {'is_archived': true});
    await scrollTo(tester, byKey('holding-ended'));
    await tapText(tester, t('worth.end.to_income'));
    await goBack(tester);
    await tapKey(tester, 'holding-restore');
    expect(h.api.lastBody('PATCH /holdings/car'), {'is_archived': false});
    expect(byKey('holding-ended'), findsNothing);
  });

  testWidgets('a deleted one closes its page, and a refusal stands at its button', (tester) async {
    final h = await open(tester, 'car');
    h.api.fails('DELETE /holdings/car', 403, 'forbidden');
    await tapKey(tester, 'holding-delete');
    await tapText(tester, t('worth.remove.action'));
    await scrollTo(tester, byKey('form-error'));
    expect(byKey('form-error'), findsOneWidget);
    h.knowsHolding('car');
    await tapKey(tester, 'holding-delete');
    await tapText(tester, t('worth.remove.action'));
    expect(byKey('holding-worth'), findsNothing);
    expect(find.text(t('worth.remove.done')), findsOneWidget);
  });

  testWidgets('the payouts: planned, or one sentence why not and one thing to do', (tester) async {
    final h = await open(tester, 'cert');
    await scrollTo(tester, byKey('payout-status'));
    expect(find.text(t('worth.payout.planned')), findsOneWidget);
    for (final (payout, sentence, button) in [
      (payoutJson(status: 'not_planned', plan: null), 'worth.payout.not_planned', 'payout-plan'),
      (payoutJson(status: 'module_off', plan: null), 'worth.payout.module_off', 'payout-features'),
      (payoutJson(status: 'incomplete', amount: null), 'worth.payout.incomplete.amount', 'payout-complete'),
      (payoutJson(status: 'incomplete', next: null), 'worth.payout.incomplete.day', 'payout-complete'),
      (payoutJson(status: 'incomplete', account: null), 'worth.payout.incomplete.account', 'payout-complete'),
      (payoutJson(status: 'incomplete'), 'worth.payout.incomplete.shared', 'payout-complete'),
      (payoutJson(status: 'incomplete', next: '2040-01-01'), 'worth.payout.incomplete.far', null),
      (payoutJson(status: 'ended'), 'worth.payout.ended', null),
      (null, 'worth.payout.nothing', 'payout-complete'),
    ]) {
      h
        ..changeHolding('cert', {'payout': payout})
        ..container.read(holdingChangesProvider.notifier).reload();
      await tester.pumpAndSettle();
      await scrollTo(tester, byKey('payout-status'));
      expect(find.text(t(sentence)), findsOneWidget, reason: sentence);
      for (final key in ['payout-plan', 'payout-features', 'payout-complete', 'payout-plan-open']) {
        expect(byKey(key), key == button ? findsOneWidget : findsNothing, reason: '$sentence $key');
      }
    }
    h
      ..changeHolding('cert', {'payout': payoutJson(status: 'not_planned', plan: null)})
      ..container.read(holdingChangesProvider.notifier).reload();
    await tester.pumpAndSettle();
    await tapKey(tester, 'payout-plan');
    expect(h.api.lastBody('PATCH /holdings/cert'), {'plan_payouts': true});
    expect(find.text(t('worth.payout.planned')), findsOneWidget);
  });

  testWidgets('a viewer sees it and can change nothing', (tester) async {
    await open(
      tester,
      'cert',
      permissions: ownerViewerRights,
      prepare: (h) => h.changeHolding('cert', {'payout': payoutJson(status: 'not_planned', plan: null)}),
    );
    await scrollTo(tester, byKey('payout-status'));
    expect(find.text(t('worth.payout.not_planned_viewer')), findsOneWidget);
    for (final key in ['holding-value', 'holding-edit', 'holding-end', 'holding-delete', 'payout-plan']) {
      expect(byKey(key), findsNothing, reason: key);
    }
  });

  testWidgets('what is gone says so, and its lists forget it', (tester) async {
    final h = OwnedHarness()..holdings = [];
    await h.start(tester, (context) => openHolding(context, 'car'));
    expect(find.text(t('worth.gone')), findsOneWidget);
    expect(byKey('holding-value'), findsNothing);
  });

  testWidgets('an old answer says so, and nothing is changed from it', (tester) async {
    final h = await open(tester, 'car');
    h.api.fails('GET /holdings/car', 502, 'server_error');
    h.container.read(holdingChangesProvider.notifier).reload();
    await tester.pumpAndSettle();
    await scrollTo(tester, find.text(t('home.offline')));
    expect(byKey('holding-value'), findsNothing);
    expect(byKey('holding-edit'), findsNothing);
    await tester.pumpWidget(const SizedBox());
  });
}
