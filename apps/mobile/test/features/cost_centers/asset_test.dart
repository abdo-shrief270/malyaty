import 'package:flutter_test/flutter_test.dart';
import 'package:malyaty/features/cost_centers/cost_centers_feature.dart';
import 'package:malyaty/features/cost_centers/presentation/assets_screen.dart';
import 'package:malyaty/features/transactions/transactions_feature.dart';
import 'package:material_ui/material_ui.dart';

import 'support.dart';

/// The page of a car or another thing, and the list of them.
void main() {
  Future<AssetHarness> open(
    WidgetTester tester, {
    String id = 'car',
    String language = 'ar',
    List<String> permissions = assetRights,
    void Function(AssetHarness h)? prepare,
  }) async {
    final h = AssetHarness(language: language, permissions: permissions);
    prepare?.call(h);
    await h.start(tester, (context) => openAsset(context, id));
    return h;
  }

  /// Behind the navigation, as the page somebody comes to.
  Future<AssetHarness> visit(
    WidgetTester tester, {
    bool isOnly = false,
    List<String> permissions = assetRights,
    void Function(AssetHarness h)? prepare,
  }) async {
    final h = AssetHarness(permissions: permissions, isOnly: isOnly);
    prepare?.call(h);
    await h.start(
      tester,
      (context) => Navigator.of(context).push(MaterialPageRoute<void>(builder: (_) => const AssetsScreen())),
    );
    return h;
  }

  for (final language in ['ar', 'en']) {
    testWidgets('what it costs, its fuel, what to remember and where it went ($language)', (tester) async {
      final h = await open(tester, language: language);
      expect(find.textContaining('31,400'), findsOneWidget);
      // Of an average the nearest whole amount.
      expect(find.textContaining('2,617'), findsOneWidget);
      expect(inside('tile-per-100', '8.4'), findsOneWidget);
      expect(inside('tile-per-km', '1.26'), findsOneWidget);
      await scrollTo(tester, byKey('tile-odometer'));
      expect(inside('tile-odometer', '90,750'), findsOneWidget);
      await scrollTo(tester, byKey('reminder-oil'));
      expect(inside('reminder-oil', '1,250'), findsOneWidget);
      await scrollTo(tester, byKey('reminder-insurance'));
      expect(inside('reminder-insurance', '18,000'), findsOneWidget);
      await scrollTo(tester, byKey('log-l2'));
      expect(inside('log-l2', '40.5'), findsOneWidget);
      expect(inside('log-l2', '750'), findsOneWidget);
      // Only the odometer was read: that is no fuel.
      expect(byKey('log-l3'), findsNothing);
      await scrollTo(tester, byKey('cost-none'));
      expect(inside('cost-none', h.s('cost_centers.no_category')), findsOneWidget);
      expect(h.api.sent('GET /cost-centers/car/logs'), isEmpty);
      expect(tester.takeException(), isNull);
    });
  }

  testWidgets('where it went leads to its expenses of the year', (tester) async {
    final h = await open(tester);
    await scrollTo(tester, byKey('asset-categories'));
    await tapVisible(
      tester,
      find.descendant(of: byKey('asset-categories'), matching: find.text(h.s('cost_centers.see_all'))),
    );
    final asked = h.api.sent('GET /transactions').last.url.queryParameters;
    expect(asked, containsPair('filter[cost_center_id]', 'car'));
    expect(asked, containsPair('filter[type]', 'expense'));
    expect(asked, containsPair('filter[status]', 'posted'));
    expect(asked.values, containsAll(['2026-01-01', '2026-12-31']));
  });

  testWidgets('a figure that is not known says why, and nothing spent is no average', (tester) async {
    await open(
      tester,
      prepare: (h) => h
        ..noFuel = 'too_few_full_tanks'
        ..noFuelMoney = 'no_fuel_money'
        ..cost = 0
        ..perMonth = null
        ..changeAsset('car', {'odometer': null}),
    );
    expect(find.text(t('cost_centers.cost.none')), findsOneWidget);
    expect(find.text(t('cost_centers.fuel.missing.too_few_full_tanks')), findsOneWidget);
    expect(find.text(t('cost_centers.fuel.missing.no_fuel_money')), findsOneWidget);
    await scrollTo(tester, byKey('tile-odometer'));
    expect(find.text(t('cost_centers.fuel.no_odometer')), findsOneWidget);
    await scrollTo(tester, find.text(t('cost_centers.cost.where_empty')));
  });

  testWidgets('without a whole month behind it there is no average', (tester) async {
    await open(tester, prepare: (h) => h.perMonth = null);
    expect(find.text(t('cost_centers.cost.this_month.car')), findsOneWidget);
  });

  testWidgets('a home has no fuel, and a cost is added to it', (tester) async {
    final h = await open(tester, id: 'flat');
    expect(byKey('tile-odometer'), findsNothing);
    expect(byKey('asset-log'), findsNothing);
    expect(find.text(t('cost_centers.reminder.empty')), findsOneWidget);
    await tapKey(tester, 'asset-cost');
    await fill(tester, 'entry-amount', '90');
    await tapKey(tester, 'entry-save');
    expect(h.api.lastBody('POST /transactions')['lines'], [
      {'category_id': null, 'cost_center_id': 'flat'},
    ]);
    // Its costs are others now.
    expect(h.api.sent('GET /cost-centers/flat/summary'), hasLength(2));
  });

  testWidgets('a viewer sees it and is offered nothing', (tester) async {
    final h = await open(tester, permissions: assetViewerRights);
    for (final key in ['asset-log', 'asset-cost', 'asset-edit', 'asset-archive', 'asset-delete']) {
      expect(byKey(key), findsNothing, reason: key);
    }
    expect(find.text(h.s('cost_centers.reminder.add')), findsNothing);
    await tapKey(tester, 'reminder-oil');
    for (final key in ['reminder-done', 'reminder-later', 'reminder-edit', 'reminder-delete']) {
      expect(byKey(key), findsNothing, reason: key);
    }
  });

  testWidgets('whoever may not see transactions gets the rest without the money', (tester) async {
    final h = await open(
      tester,
      permissions: [
        for (final right in assetRights)
          if (!right.startsWith('transactions.')) right,
      ],
    );
    expect(byKey('asset-cost-hero'), findsNothing);
    expect(byKey('tile-per-100'), findsNothing);
    expect(byKey('tile-odometer'), findsOneWidget);
    await scrollTo(tester, byKey('log-l1'));
    expect(byKey('log-l3'), findsNothing);
    expect(byKey('reminder-tyres'), findsNothing);
    expect(byKey('asset-categories'), findsNothing);
    expect(byKey('asset-cost'), findsNothing);
    expect(h.api.sent('GET /cost-centers/car/summary'), isEmpty);
  });

  testWidgets('it is changed: only what is different is sent', (tester) async {
    final h = await open(tester);
    await tapKey(tester, 'asset-edit');
    await fill(tester, 'asset-name', '');
    await tapKey(tester, 'asset-save');
    expect(find.text(t('cost_centers.form.missing_name')), findsOneWidget);
    await fill(tester, 'asset-name', 'إلنترا');
    expect(find.text(t('cost_centers.form.missing_name')), findsNothing);
    await tapKey(tester, 'asset-save');
    expect(h.api.lastBody('PATCH /cost-centers/car'), {'name': 'إلنترا'});
    expect(find.text('إلنترا'), findsWidgets);
  });

  testWidgets('put away and brought back', (tester) async {
    final h = await open(tester);
    await tapKey(tester, 'asset-archive');
    await tapText(tester, h.s('cost_centers.archive.action'));
    expect(h.api.lastBody('PATCH /cost-centers/car'), {'is_archived': true});
    expect(find.text(h.s('cost_centers.archive.done')), findsOneWidget);
    expect(byKey('asset-edit'), findsNothing);
  });

  testWidgets('what is in the archive takes nothing new until it is back', (tester) async {
    final h = await open(tester, id: 'old');
    expect(byKey('asset-log'), findsNothing);
    expect(byKey('asset-cost'), findsNothing);
    expect(find.text(h.s('cost_centers.reminder.add')), findsNothing);
    await tapKey(tester, 'asset-restore');
    expect(byKey('asset-archived'), findsNothing);
    expect(byKey('asset-log'), findsOneWidget);
  });

  testWidgets('deleted: it closes, and a refusal stands at its button', (tester) async {
    final h = await open(tester);
    Future<void> delete() async {
      await tapKey(tester, 'asset-delete');
      await tester.tap(find.descendant(of: find.byType(AlertDialog), matching: find.text(h.s('cost_centers.delete'))));
      await tester.pumpAndSettle();
    }

    h.api.fails('DELETE /cost-centers/car', 409, 'cost_center_in_use');
    await delete();
    expect(find.text(t('cost_centers.error.in_use')), findsOneWidget);
    h.knowsAsset('car');
    await delete();
    expect(find.text(t('cost_centers.remove.done')), findsOneWidget);
    expect(byKey('asset-delete'), findsNothing);
  });

  testWidgets('what somebody else deleted is gone here too', (tester) async {
    final h = await visit(tester);
    await tapKey(tester, 'asset-car');
    h.removeAsset('car');
    await pullDown(tester);
    expect(find.text(t('cost_centers.gone')), findsOneWidget);
    expect(byKey('asset-log'), findsNothing);
    // One is left, so that one takes the place of the list.
    await goBack(tester);
    expect(find.text('شقة مدينة نصر'), findsOneWidget);
    expect(byKey('asset-edit'), findsOneWidget);
  });

  testWidgets('an old answer says so, and nothing is recorded from it', (tester) async {
    final h = await open(tester);
    h.api.offline = true;
    await pullDown(tester);
    expect(find.text(h.s('home.offline')), findsOneWidget);
    expect(find.textContaining('31,400'), findsOneWidget);
    for (final key in ['asset-log', 'asset-cost', 'asset-edit', 'asset-delete']) {
      expect(byKey(key), findsNothing, reason: key);
    }
  });

  testWidgets('it fails, and comes when it is asked for again; another workspace closes it', (tester) async {
    final h = await open(tester, prepare: (h) => h.api.fails('GET /cost-centers/car/summary', 500, 'server_error'));
    expect(byKey('asset-cost-hero'), findsNothing);
    h.knowsAsset('car');
    await tapText(tester, h.s('common.try_again'));
    expect(byKey('asset-cost-hero'), findsOneWidget);
    h.switchWorkspace('01WSSHOP');
    await tester.pumpAndSettle();
    expect(byKey('asset-cost-hero'), findsNothing);
    expect(h.api.sent('GET /cost-centers/car/summary'), hasLength(2));
  });

  group('the list', () {
    testWidgets('names them all and leads to each and to the archive', (tester) async {
      await visit(tester);
      expect(inside('asset-car', '90,750'), findsOneWidget);
      expect(byKey('asset-old'), findsNothing);
      await tapKey(tester, 'assets-archive');
      expect(byKey('asset-old'), findsOneWidget);
      await goBack(tester);
      await tapKey(tester, 'asset-flat');
      expect(byKey('asset-edit'), findsOneWidget);
    });

    testWidgets('of one is its page, until there is another', (tester) async {
      final h = await visit(tester, isOnly: true);
      expect(byKey('asset-cost-hero'), findsOneWidget);
      await tapKey(tester, 'assets-add');
      await tapKey(tester, 'asset-type-property');
      expect(byKey('asset-plate'), findsNothing);
      await fill(tester, 'asset-name', 'شقة الإسكندرية');
      await tapKey(tester, 'asset-save');
      expect(h.api.lastBody('POST /cost-centers'), {'type': 'property', 'name': 'شقة الإسكندرية'});
      expect(byKey('asset-car'), findsOneWidget);
      expect(find.text('شقة الإسكندرية'), findsOneWidget);
    });

    testWidgets('of one is there without a connection too', (tester) async {
      final h = await visit(tester, isOnly: true);
      await goBack(tester);
      h.api.offline = true;
      tester
          .state<NavigatorState>(find.byType(Navigator).first)
          .push(MaterialPageRoute<void>(builder: (_) => const AssetsScreen()))
          .ignore();
      await tester.pumpAndSettle();
      expect(find.text(h.s('home.offline')), findsOneWidget);
      expect(find.textContaining('31,400'), findsOneWidget);
      expect(byKey('asset-log'), findsNothing);
    });

    testWidgets('is empty: the first one takes its place', (tester) async {
      await visit(tester, prepare: (h) => h.assets = []);
      expect(find.text(t('cost_centers.empty')), findsOneWidget);
      await tapKey(tester, 'assets-add');
      await fill(tester, 'asset-name', 'السيارة الجديدة');
      await tapKey(tester, 'asset-save');
      expect(byKey('asset-cost-hero'), findsOneWidget);
      await goBack(tester);
      expect(byKey('asset-cost-hero'), findsNothing);
    });

    testWidgets('is empty for a viewer', (tester) async {
      await visit(tester, permissions: assetViewerRights, prepare: (h) => h.assets = []);
      expect(find.text(t('cost_centers.empty_viewer')), findsOneWidget);
      expect(byKey('assets-add'), findsNothing);
    });

    testWidgets('a new one that got no answer is looked for first', (tester) async {
      final h = await visit(tester);
      await tapKey(tester, 'assets-add');
      await fill(tester, 'asset-name', 'مولد');
      h.api.fails('POST /cost-centers', 502, 'server_error');
      await tapKey(tester, 'asset-save');
      expect(byKey('form-unsure'), findsOneWidget);
      // It is said until somebody knows better.
      h.api.fails('POST /cost-centers', 409, 'conflict');
      await tapKey(tester, 'asset-save');
      await scrollTo(tester, byKey('form-unsure'));
      await tapText(tester, t('cost_centers.log.unsure.look'));
      expect(byKey('asset-car'), findsOneWidget);
    });
  });

  testWidgets('transactions name it, pick it and lead to it', (tester) async {
    final h = AssetHarness();
    h.change('e1', {
      'lines': [lineJson('l1', 12050, costCenter: 'car')],
    });
    await h.start(tester, (context) => openTransaction(context, 'e1'));
    await tapKey(tester, 'entry-cost-center-car');
    expect(byKey('asset-cost-hero'), findsOneWidget);
  });

  testWidgets('a cost is for one that is picked, or for a new one', (tester) async {
    final h = AssetHarness();
    await h.start(tester, addTransaction);
    await fill(tester, 'entry-amount', '90');
    await tapKey(tester, 'entry-more');
    await tapKey(tester, 'entry-cost-center');
    expect(byKey('pick-asset-old'), findsNothing);
    await tapKey(tester, 'asset-picker-add');
    await fill(tester, 'asset-name', 'دراجة');
    await tapKey(tester, 'asset-save');
    expect(inside('entry-cost-center', 'دراجة'), findsOneWidget);
    await tapKey(tester, 'entry-save');
    expect(h.api.lastBody('POST /transactions')['lines'], [
      {'category_id': null, 'cost_center_id': 'made3'},
    ]);
  });
}
