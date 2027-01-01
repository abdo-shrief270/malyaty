import 'dart:async';

import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:malyaty/features/accounts/accounts_feature.dart' show accountsLoaderProvider;
import 'package:malyaty/features/cost_centers/cost_centers_feature.dart';
import 'package:material_ui/material_ui.dart';

import 'support.dart';

/// Fuel and the odometer: written down, corrected and deleted.
void main() {
  const create = 'POST /cost-centers/car/logs';

  Future<AssetHarness> open(
    WidgetTester tester, {
    String language = 'ar',
    String? key = 'asset-log',
    List<String> permissions = assetRights,
    void Function(AssetHarness h)? prepare,
  }) async {
    final h = AssetHarness(language: language, permissions: permissions);
    prepare?.call(h);
    await h.start(tester, (context) => openAsset(context, 'car'));
    if (key != null) await tapKey(tester, key);
    return h;
  }

  /// From the home page, as somebody starts.
  Future<AssetHarness> quick(WidgetTester tester, {bool isOnly = false, void Function(AssetHarness h)? prepare}) async {
    final h = AssetHarness(isOnly: isOnly);
    prepare?.call(h);
    await h.pump(tester, small: true);
    await tapVisible(tester, find.text(t('cost_centers.log.action')));
    return h;
  }

  for (final language in ['ar', 'en']) {
    testWidgets('fuel with what was paid and the odometer ($language)', (tester) async {
      final h = await open(tester, language: language);
      await fill(tester, 'log-litres', '41,5');
      await fill(tester, 'log-amount', '630');
      await fill(tester, 'log-odometer', '91250');
      expect(
        find.text(
          h.s('cost_centers.log.since', {
            'distance': h.s('cost_centers.km', {'count': '500'}),
          }),
        ),
        findsOneWidget,
      );
      expect(inside('log-save', '630'), findsOneWidget);
      await tapKey(tester, 'log-save');
      // The workspace may have another day: the API says which one it is.
      expect(h.api.lastBody(create), {
        'odometer': 91250,
        'fuel_liters': '41.5',
        'is_full_tank': true,
        'amount': money(63000),
        'account_id': 'cash',
      });
      expect(find.text(h.s('cost_centers.log.done')), findsOneWidget);
      await scrollTo(tester, byKey('tile-odometer'));
      expect(inside('tile-odometer', '91,250'), findsOneWidget);
      expect(tester.takeException(), isNull);
    });
  }

  testWidgets('the odometer alone: no tank, no money', (tester) async {
    final h = await open(tester);
    await tapKey(tester, 'log-save');
    expect(find.text(t('cost_centers.log.missing.both')), findsOneWidget);
    await fill(tester, 'log-odometer', '91000');
    expect(find.text(t('cost_centers.log.missing.both')), findsNothing);
    await tapKey(tester, 'log-save');
    expect(h.api.lastBody(create), {'odometer': 91000});
  });

  testWidgets('what is no number says so at its field', (tester) async {
    final h = await open(tester);
    await fill(tester, 'log-litres', '41.555');
    await fill(tester, 'log-odometer', '90.5');
    await tapKey(tester, 'log-save');
    expect(find.text(t('cost_centers.log.missing.litres')), findsOneWidget);
    await scrollTo(tester, byKey('log-odometer'));
    expect(find.text(t('cost_centers.log.missing.odometer')), findsOneWidget);
    expect(h.api.sent(create), isEmpty);
  });

  testWidgets('another account, day, category and a note', (tester) async {
    final h = await open(tester);
    await fill(tester, 'log-litres', '40');
    await fill(tester, 'log-amount', '12');
    await tapKey(tester, 'log-account');
    await tapText(tester, 'توفير بالدولار');
    await tapKey(tester, 'log-full');
    await tapText(tester, t('transactions.more'));
    await tapKey(tester, 'log-day');
    await chooseDay(tester, '15');
    await tapKey(tester, 'log-category');
    await tapText(tester, 'الطعام');
    await fill(tester, 'log-note', 'طريق الساحل');
    await tapKey(tester, 'log-save');
    expect(h.api.lastBody(create), {
      'logged_on': '2026-12-15',
      'fuel_liters': '40',
      'is_full_tank': false,
      'note': 'طريق الساحل',
      // The same digits mean dollars now.
      'amount': money(1200, 'USD'),
      'account_id': 'dollars',
      'category_id': 'food',
    });
  });

  testWidgets('an odometer that does not fit another day says which', (tester) async {
    final h = await open(tester);
    await fill(tester, 'log-odometer', '90000');
    expect(
      find.text(
        t(
          'cost_centers.log.was_more',
          params: {
            'distance': t('cost_centers.km', params: {'count': '90,750'}),
          },
        ),
      ),
      findsOneWidget,
    );
    h.api.fails(
      create,
      422,
      'validation_failed',
      details: {
        'fields': {
          'odometer': ['Too low.'],
        },
        'neighbour': {'logged_on': '2026-12-10', 'odometer': 90750},
      },
    );
    await tapKey(tester, 'log-save');
    await scrollTo(tester, byKey('log-odometer'));
    expect(find.textContaining('10 ديسمبر 2026'), findsOneWidget);
    await fill(tester, 'log-odometer', '91000');
    expect(find.textContaining('10 ديسمبر 2026'), findsNothing);
  });

  testWidgets('a lost answer is sent again with its key, and the balances are asked for', (tester) async {
    final h = await open(tester);
    await fill(tester, 'log-litres', '40');
    await fill(tester, 'log-amount', '600');
    final answer = h.log;
    h.api.on(create, (request) {
      answer('car', request);
      return FakeApi.error(504, 'server_error', 'Too late.');
    });
    var loads = 0;
    h.container.listen(accountsLoaderProvider, (_, _) => loads++);
    await tapKey(tester, 'log-save');
    expect(find.text(t('cost_centers.log.unsure.lost')), findsOneWidget);
    expect(loads, greaterThan(0));
    h.knowsAsset('car');
    await tapKey(tester, 'log-save');
    expect(h.loggedOnce, 1);
    expect(h.api.sent(create), hasLength(2));
    expect(find.text(t('cost_centers.log.done')), findsOneWidget);
  });

  testWidgets('a broken answer: somebody looks, and then it is something new', (tester) async {
    final h = await open(tester);
    await fill(tester, 'log-litres', '40');
    h.api.fails(create, 500, 'server_error');
    await tapKey(tester, 'log-save');
    expect(find.text(t('cost_centers.log.unsure.stuck')), findsOneWidget);
    await tapText(tester, t('cost_centers.log.unsure.look'));
    expect(byKey('log-l3'), findsOneWidget);
    await goBack(tester);
    h.knowsAsset('car');
    await tapText(tester, t('cost_centers.log.unsure.again'));
    final keys = h.api.sent(create).map((request) => request.headers['Idempotency-Key']).toSet();
    expect(keys, hasLength(2));
    expect(h.loggedOnce, 1);
  });

  testWidgets('what waits for approval says so, here and in the list', (tester) async {
    await open(tester, prepare: (h) => h.needsApproval = true);
    await fill(tester, 'log-litres', '40');
    await fill(tester, 'log-amount', '600');
    await tapKey(tester, 'log-save');
    expect(find.text(t('transactions.needs_approval')), findsOneWidget);
    await scrollTo(tester, byKey('log-made1'));
    expect(inside('log-made1', t('cost_centers.log.waiting')), findsOneWidget);
  });

  testWidgets('whoever records no expenses is not asked for money', (tester) async {
    final h = await open(
      tester,
      permissions: [
        for (final right in assetRights)
          if (right != 'transactions.create') right,
      ],
    );
    expect(byKey('log-amount'), findsNothing);
    expect(byKey('log-account'), findsNothing);
    await fill(tester, 'log-litres', '40');
    await tapKey(tester, 'log-save');
    expect(h.api.lastBody(create), {'fuel_liters': '40', 'is_full_tank': true});
  });

  testWidgets('what is typed is not lost without a question', (tester) async {
    await open(tester);
    await fill(tester, 'log-litres', 'x');
    await fill(tester, 'log-litres', '4');
    await goBack(tester);
    expect(find.text(t('leave.title')), findsOneWidget);
  });

  testWidgets('an answer that comes in another workspace says nothing there', (tester) async {
    final h = await open(tester);
    await fill(tester, 'log-litres', '40');
    final late = Completer<http.Response>();
    h.api.on(create, (_) => late.future);
    await scrollTo(tester, byKey('log-save'));
    await tester.tap(byKey('log-save'));
    await tester.pump();
    h.switchWorkspace('01WSSHOP');
    await tester.pumpAndSettle();
    late.complete(FakeApi.jsonResponse({'data': logJson('late', litres: '40')}, 201));
    await tester.pumpAndSettle();
    expect(find.text(t('cost_centers.log.done')), findsNothing);
    expect(byKey('log-save'), findsNothing);
  });

  group('one that is there', () {
    testWidgets('is corrected: only what is different is sent', (tester) async {
      final h = await open(tester, key: 'log-l2');
      expect(byKey('log-amount'), findsNothing);
      expect(fieldValue(tester, 'log-litres').text, '40.5');
      await tapKey(tester, 'log-save');
      expect(h.api.sent('PATCH /cost-centers/car/logs/l2'), isEmpty);
      await tapKey(tester, 'log-l2');
      await fill(tester, 'log-litres', '41');
      await tapKey(tester, 'log-save');
      expect(h.api.lastBody('PATCH /cost-centers/car/logs/l2'), {'fuel_liters': '41'});
      expect(find.text(t('common.saved')), findsOneWidget);
    });

    testWidgets('says what was paid, and leads there', (tester) async {
      await open(tester, key: 'log-l2');
      await scrollTo(tester, byKey('log-expense'));
      expect(inside('log-expense', '750'), findsOneWidget);
      await tapText(tester, t('cost_centers.log.expense_link'));
      expect(byKey('log-save'), findsNothing);
    });

    testWidgets('is deleted with its expense, when that is asked for', (tester) async {
      final h = await open(tester, key: 'log-l1');
      await tapKey(tester, 'log-delete');
      expect(find.text(t('cost_centers.log.remove.text')), findsOneWidget);
      await tapKey(tester, 'log-cancel-expense');
      await tapKey(tester, 'log-delete-confirm');
      final sent = h.api.sent('DELETE /cost-centers/car/logs/l1').single;
      expect(sent.url.queryParameters, {'cancel_transaction': 'true'});
      expect(find.text(t('cost_centers.log.remove.done_expense')), findsOneWidget);
      await scrollTo(tester, byKey('log-l2'));
      expect(byKey('log-l1'), findsNothing);
    });

    testWidgets('is deleted alone where its expense may not be cancelled', (tester) async {
      final h = await open(
        tester,
        key: 'log-l1',
        prepare: (h) => h.logs['car'] = [logJson('l1', litres: '42', paid: 63000, cancels: false)],
      );
      await tapKey(tester, 'log-delete');
      expect(find.text(t('cost_centers.log.remove.text_expense')), findsOneWidget);
      expect(byKey('log-cancel-expense'), findsNothing);
      await tapKey(tester, 'log-delete-confirm');
      expect(h.api.sent('DELETE /cost-centers/car/logs/l1').single.url.query, isEmpty);
      expect(find.text(t('cost_centers.log.remove.done')), findsOneWidget);
    });

    testWidgets('is only deleted by whoever may not change it', (tester) async {
      await open(
        tester,
        key: 'log-l1',
        prepare: (h) => h.logs['car'] = [
          logJson('l1', litres: '42')..['can'] = {'update': false, 'delete': true, 'cancel_transaction': false},
        ],
      );
      expect(byKey('log-save'), findsNothing);
      expect(byKey('log-litres'), findsNothing);
      expect(byKey('log-delete'), findsOneWidget);
    });

    testWidgets('stands with all others on a page of its own', (tester) async {
      final h = await open(tester, key: null);
      await scrollTo(tester, byKey('log-l1'));
      await tapVisible(tester, find.text(h.s('cost_centers.see_all')).first);
      expect(find.text(t('cost_centers.log.all')), findsOneWidget);
      await scrollTo(tester, byKey('log-l3'));
      expect(inside('log-l3', 'قبل السفر'), findsOneWidget);
      await tapKey(tester, 'log-l3');
      await tapKey(tester, 'log-delete');
      await tapKey(tester, 'log-delete-confirm');
      expect(byKey('log-l3'), findsNothing);
      expect(byKey('logs-add'), findsOneWidget);
      h.api.offline = true;
      await pullDown(tester);
      expect(byKey('logs-add'), findsNothing);
      expect(find.text(t('home.offline')), findsOneWidget);
    });
  });

  group('the quick action', () {
    testWidgets('is for the only car, and its page comes after', (tester) async {
      final h = await quick(tester);
      expect(inside('log-for', 'سيارة العائلة'), findsNothing);
      await fill(tester, 'log-litres', '40');
      await tapKey(tester, 'log-save');
      expect(h.api.lastBody(create), {'fuel_liters': '40', 'is_full_tank': true});
      expect(byKey('asset-cost-hero'), findsOneWidget);
    });

    testWidgets('asks which of several cars', (tester) async {
      final h = await quick(
        tester,
        prepare: (h) {
          h.assets = [...h.assets, assetJson('van', 'فان')];
          h.knowsAsset('van');
        },
      );
      await fill(tester, 'log-litres', '40');
      await tapKey(tester, 'log-save');
      await scrollTo(tester, byKey('log-for'));
      expect(find.text(t('cost_centers.log.missing.cost_center')), findsOneWidget);
      await tapKey(tester, 'log-for');
      expect(byKey('pick-asset-flat'), findsNothing);
      await tapKey(tester, 'pick-asset-van');
      await tapKey(tester, 'log-save');
      expect(h.api.sent('POST /cost-centers/van/logs'), hasLength(1));
    });

    testWidgets('without a car it is for whatever there is, and without anything the first is added', (tester) async {
      final h = await quick(tester, prepare: (h) => h.assets = []);
      await tapText(tester, t('cost_centers.add'));
      await tapKey(tester, 'asset-type-equipment');
      await fill(tester, 'asset-name', 'مولد');
      await tapKey(tester, 'asset-save');
      await fill(tester, 'log-litres', '5');
      await tapKey(tester, 'log-save');
      expect(h.api.sent('POST /cost-centers/made0/logs'), hasLength(1));
    });

    testWidgets('without a connection it does not say that there is none', (tester) async {
      final h = await quick(tester, prepare: (h) => h.api.fails('GET /cost-centers', 500, 'server_error'));
      expect(find.text(t('cost_centers.empty')), findsNothing);
      h.api.on('GET /cost-centers', (request) => FakeApi.jsonResponse(h.assetPage(request)));
      await tapText(tester, t('common.try_again'));
      expect(byKey('log-litres'), findsOneWidget);
    });
  });

  testWidgets('a viewer has no quick action', (tester) async {
    final h = AssetHarness(permissions: assetViewerRights);
    await h.pump(tester, small: true);
    expect(find.text(t('cost_centers.log.action')), findsNothing);
    expect(find.byType(MaterialApp), findsOneWidget);
  });
}
