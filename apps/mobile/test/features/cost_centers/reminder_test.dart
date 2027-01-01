import 'package:flutter_test/flutter_test.dart';
import 'package:malyaty/features/cost_centers/cost_centers_feature.dart';
import 'package:malyaty/features/cost_centers/domain/cost_center.dart';

import '../scheduled/support.dart' show itemJson;
import 'support.dart';

/// What is to be remembered about a car, and what can be done with it.
void main() {
  const path = '/cost-centers/car/reminders';

  Future<AssetHarness> open(
    WidgetTester tester, {
    String language = 'ar',
    String? key,
    void Function(AssetHarness h)? prepare,
  }) async {
    final h = AssetHarness(language: language);
    prepare?.call(h);
    await h.start(tester, (context) => openAsset(context, 'car'));
    if (key != null) await tapKey(tester, key);
    return h;
  }

  Future<AssetHarness> add(WidgetTester tester, {String language = 'ar'}) async {
    final h = await open(tester, language: language);
    await tapText(tester, h.s('cost_centers.reminder.add'));
    return h;
  }

  for (final language in ['ar', 'en']) {
    testWidgets('it was done: with an odometer that fits, and it says when it comes back ($language)', (tester) async {
      final h = await open(tester, language: language, key: 'reminder-oil');
      await scrollTo(tester, byKey('reminder-facts'));
      expect(inside('reminder-facts', '92,000'), findsOneWidget);
      expect(inside('reminder-facts', '10,000'), findsOneWidget);
      await tapKey(tester, 'reminder-done');
      expect(find.textContaining('90,750'), findsOneWidget);
      await fill(tester, 'reminder-odometer', '12');
      h.api.fails(
        'POST $path/oil/done',
        422,
        'validation_failed',
        details: {
          'fields': {
            'odometer': ['Too low.'],
          },
          'neighbour': {'logged_on': '2026-12-10', 'odometer': 90750},
        },
      );
      await tapKey(tester, 'reminder-save');
      await scrollTo(tester, byKey('reminder-odometer'));
      expect(find.textContaining('90,750'), findsWidgets);
      h.knowsReminder('car', 'oil');
      await fill(tester, 'reminder-odometer', '');
      await tapKey(tester, 'reminder-save');
      expect(h.api.lastBody('POST $path/oil/done'), isEmpty);
      expect(find.textContaining('100,750'), findsWidgets);
      // Back where the others are.
      expect(byKey('reminder-facts'), findsNothing);
      expect(tester.takeException(), isNull);
    });
  }

  testWidgets('what repeats by distance needs one', (tester) async {
    final h = await open(
      tester,
      key: 'reminder-oil',
      prepare: (h) => h
        ..changeAsset('car', {'odometer': null})
        ..changeReminder('car', 'oil', {'last_done_odometer': null, 'distance_left': null}),
    );
    expect(find.text(t('cost_centers.reminder.facts.left')), findsNothing);
    await tapKey(tester, 'reminder-done');
    await tapKey(tester, 'reminder-save');
    expect(find.text(t('cost_centers.reminder.done.needs_odometer')), findsOneWidget);
    expect(h.api.sent('POST $path/oil/done'), isEmpty);
  });

  testWidgets('done for good it is behind its own button', (tester) async {
    final h = await open(tester, key: 'reminder-insurance');
    await tapKey(tester, 'reminder-done');
    expect(byKey('reminder-odometer'), findsNothing);
    await tapKey(tester, 'reminder-day');
    await chooseDay(tester, '20');
    await tapKey(tester, 'reminder-save');
    expect(h.api.lastBody('POST $path/insurance/done'), {'done_on': '2026-12-20'});
    expect(find.text(t('cost_centers.reminder.done.done')), findsOneWidget);
    expect(byKey('reminder-insurance'), findsNothing);
    await tapKey(tester, 'reminders-done');
    await scrollTo(tester, byKey('reminder-insurance'));
    expect(inside('reminder-insurance', t('cost_centers.reminder.is_done')), findsOneWidget);
    await tapKey(tester, 'reminder-insurance');
    expect(byKey('reminder-done'), findsNothing);
    expect(byKey('reminder-delete'), findsOneWidget);
  });

  testWidgets('later: a week from now, or another day', (tester) async {
    final h = await open(tester, key: 'reminder-licence');
    await tapKey(tester, 'reminder-later');
    h.api.fails('POST $path/licence/snooze', 502, 'server_error');
    await tapKey(tester, 'reminder-save');
    expect(find.text(t('cost_centers.reminder.unsure')), findsOneWidget);
    h.knowsReminder('car', 'licence');
    await tapKey(tester, 'reminder-save');
    expect(h.api.lastBody('POST $path/licence/snooze'), {'until': '2026-12-29'});
    await scrollTo(tester, byKey('reminder-licence'));
    expect(inside('reminder-licence', '29 ديسمبر 2026'), findsOneWidget);
  });

  testWidgets('what pays for it is a way there', (tester) async {
    final h = await open(tester, key: 'reminder-insurance');
    h.api.json('GET /scheduled-items/plan1', {'data': itemJson('plan1', 'قسط التأمين')});
    await tapKey(tester, 'reminder-paid-by');
    expect(byKey('reminder-facts'), findsNothing);
  });

  for (final language in ['ar', 'en']) {
    testWidgets('a new one on a day, every year ($language)', (tester) async {
      final h = await add(tester, language: language);
      await tapKey(tester, 'reminder-save');
      expect(find.text(h.s('cost_centers.reminder.form.missing_title')), findsOneWidget);
      await scrollTo(tester, byKey('reminder-day'));
      expect(find.text(h.s('cost_centers.reminder.form.missing_when')), findsOneWidget);
      expect(byKey('reminder-months'), findsNothing);
      await fill(tester, 'reminder-title', 'فحص');
      await tapKey(tester, 'reminder-day');
      await chooseDay(tester, '30');
      await tapKey(tester, 'reminder-months');
      await tapKey(tester, 'months-12');
      await fill(tester, 'reminder-amount', '450');
      await tapKey(tester, 'reminder-save');
      expect(h.api.lastBody('POST $path'), {
        'title': 'فحص',
        'due_on': '2026-12-30',
        'repeat_months': 12,
        'amount': money(45000),
      });
      expect(find.text(h.s('cost_centers.reminder.added')), findsOneWidget);
      await scrollTo(tester, byKey('reminder-new4'));
      expect(tester.takeException(), isNull);
    });
  }

  testWidgets('a hidden amount stays hidden until somebody wants to change it', (tester) async {
    await open(
      tester,
      key: 'reminder-oil',
      prepare: (h) => h
        ..hideBalances()
        ..changeReminder('car', 'oil', {'amount': money(123400)}),
    );
    await tapKey(tester, 'reminder-edit');
    await scrollTo(tester, byKey('reminder-amount-hidden'));
    expect(find.textContaining('1,234', findRichText: true), findsNothing);
    await tapKey(tester, 'reminder-amount-hidden');
    expect(fieldValue(tester, 'reminder-amount').text, contains('1,234'));
  });

  testWidgets('a new one at an odometer, again and again', (tester) async {
    final h = await add(tester);
    await fill(tester, 'reminder-title', 'سير الكاتينة');
    expect(byKey('reminder-distance'), findsNothing);
    await fill(tester, 'reminder-odometer', '150,000');
    await fill(tester, 'reminder-distance', '60000.5');
    await tapKey(tester, 'reminder-save');
    await scrollTo(tester, byKey('reminder-distance'));
    expect(find.text(t('cost_centers.log.missing.odometer')), findsOneWidget);
    await fill(tester, 'reminder-distance', '60000');
    await tapKey(tester, 'reminder-save');
    expect(h.api.lastBody('POST $path'), {'title': 'سير الكاتينة', 'due_odometer': 150000, 'repeat_distance': 60000});
  });

  testWidgets('a new one that got no answer says to look first, and too many says so', (tester) async {
    final h = await add(tester);
    await fill(tester, 'reminder-title', 'فحص');
    await fill(tester, 'reminder-odometer', '150000');
    h.api.fails('POST $path', 504, 'server_error');
    await tapKey(tester, 'reminder-save');
    expect(find.text(t('cost_centers.reminder.form.unsure_new')), findsOneWidget);
    h.api.fails('POST $path', 409, 'reminder_limit_reached');
    await tapKey(tester, 'reminder-save');
    expect(find.text(t('cost_centers.error.reminder_limit')), findsOneWidget);
    await scrollTo(tester, find.text(t('cost_centers.reminder.form.unsure_new')));
  });

  testWidgets('a change sends only what is different, and no day takes its repeating with it', (tester) async {
    final h = await open(tester, key: 'reminder-licence');
    await tapKey(tester, 'reminder-edit');
    await fill(tester, 'reminder-odometer', '95000');
    await tapVisible(tester, find.byTooltip(t('transactions.filter.clear_one')));
    await tapKey(tester, 'reminder-save');
    expect(h.api.lastBody('PATCH $path/licence'), {'due_on': null, 'repeat_months': null, 'due_odometer': 95000});
    expect(inside('reminder-facts', '95,000'), findsOneWidget);
  });

  testWidgets('deleted: it closes and the list forgets it', (tester) async {
    final h = await open(tester, key: 'reminder-oil');
    await tapKey(tester, 'reminder-delete');
    await tapText(tester, h.s('cost_centers.delete'));
    expect(h.api.sent('DELETE $path/oil'), hasLength(1));
    expect(find.text(t('cost_centers.reminder.remove.done')), findsOneWidget);
    await scrollTo(tester, byKey('reminder-licence'));
    expect(byKey('reminder-oil'), findsNothing);
  });

  testWidgets('one that somebody else deleted is gone', (tester) async {
    final h = await open(tester, key: 'reminder-oil');
    h.reminders['car'] = [];
    await pullDown(tester);
    expect(find.text(t('cost_centers.gone')), findsOneWidget);
    expect(byKey('reminder-done'), findsNothing);
  });

  testWidgets('without a connection it can be read, and nothing is done', (tester) async {
    final h = await open(tester);
    h.api.fails('GET $path', 502, 'server_error');
    await tapKey(tester, 'reminder-oil');
    await scrollTo(tester, byKey('reminder-facts'));
    for (final key in ['reminder-done', 'reminder-later', 'reminder-edit', 'reminder-delete']) {
      expect(byKey(key), findsNothing, reason: key);
    }
  });

  testWidgets('late and near ones are said in words', (tester) async {
    await open(
      tester,
      prepare: (h) => h
        ..changeReminder('car', 'oil', {'state': 'late', 'distance_left': -300})
        ..changeReminder('car', 'licence', {'state': 'late', 'days_left': -5})
        ..changeReminder('car', 'insurance', {'state': 'due', 'days_left': 0}),
    );
    await scrollTo(tester, byKey('reminder-oil'));
    expect(
      inside(
        'reminder-oil',
        t(
          'cost_centers.reminder.distance_late',
          params: {
            'distance': t('cost_centers.km', params: {'count': '300'}),
          },
        ),
      ),
      findsOneWidget,
    );
    expect(inside('reminder-licence', t('cost_centers.reminder.days_late.few', params: {'count': 5})), findsOneWidget);
    // Beside an amount too.
    await scrollTo(tester, byKey('reminder-insurance'));
    expect(inside('reminder-insurance', t('cost_centers.reminder.today')), findsOneWidget);
  });

  group('the home widget', () {
    testWidgets('names the car, leads to it, and says how many more', (tester) async {
      final h = AssetHarness();
      await h.pump(tester, small: true);
      await scrollTo(tester, byKey('home-reminder-oil'));
      expect(inside('home-reminder-oil', 'سيارة العائلة'), findsOneWidget);
      expect(find.text(t('cost_centers.widget.more.one', params: {'count': 1})), findsOneWidget);
      await tapKey(tester, 'home-reminder-oil');
      expect(byKey('asset-cost-hero'), findsOneWidget);
    });

    testWidgets('is empty, and fails on its own', (tester) async {
      final h = AssetHarness()..reminders = {};
      await h.pump(tester, small: true);
      await scrollTo(tester, find.text(t('cost_centers.widget.empty')));
      h.switchWorkspace('01WSSHOP');
      h.api.fails('GET /dashboard', 500, 'server_error');
      await tester.pumpAndSettle();
      expect(find.text(t('cost_centers.widget.empty')), findsNothing);
      await scrollTo(tester, find.text(t('common.try_again')));
    });

    testWidgets('follows what is done', (tester) async {
      final h = AssetHarness();
      await h.pump(tester, small: true);
      h.container.read(costCenterChangesProvider.notifier).reload();
      h.reminders = {};
      await tester.pumpAndSettle();
      await scrollTo(tester, find.text(t('cost_centers.widget.empty')));
    });
  });

  test('what comes first is its day or its distance, at forty kilometres a day', () {
    AssetReminder reminder({int? days, int? distance, String state = 'coming'}) => AssetReminder.fromJson(
      reminderJson('r', 'x', state: state, day: '2027-01-01', daysLeft: days, odometer: 1, distanceLeft: distance),
    );
    expect(reminder(days: 10, distance: 399).nearer, (isDistance: true, left: 399, isSoon: true));
    expect(reminder(days: 10, distance: 400).nearer, (isDistance: false, left: 10, isSoon: true));
    expect(reminder(days: 33).isMarked, isFalse);
    expect(reminder(distance: 1281).isMarked, isFalse);
    expect(reminder(distance: 1280).isMarked, isTrue);
    expect(reminder(days: 2, state: 'snoozed').isMarked, isFalse);
    expect(reminder().nearer, isNull);
  });

  test('litres and kilometres as people type them', () {
    expect(readLitres('41,50'), '41.5');
    expect(readLitres('٤٢'), '42');
    expect([readLitres('0'), readLitres('1.234'), readLitres('1234567'), readLitres('')], everyElement(isNull));
    expect(readKilometres('90,750'), 90750);
    expect(readKilometres('0'), 0);
    expect([readKilometres('0', least: 1), readKilometres('10000000'), readKilometres('1.5')], everyElement(isNull));
  });
}
