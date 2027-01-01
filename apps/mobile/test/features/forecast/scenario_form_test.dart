import 'dart:async';
import 'dart:convert';

import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:malyaty/features/forecast/forecast_feature.dart';

import 'support.dart';

const route = 'POST /scenarios';
const preview = 'POST /scenarios/preview';
const newAmount = 'scenario-amount (false, EGP) 0';

/// Trying something: what it would do while somebody types, and keeping it.
void main() {
  /// Waits until the question after the last change is asked and answered.
  Future<void> look(WidgetTester tester) async {
    await tester.pump(const Duration(milliseconds: 500));
    await tester.pumpAndSettle();
  }

  Future<PlannedHarness> open(
    WidgetTester tester, {
    String language = 'ar',
    String? id,
    List<String> permissions = aheadRights,
    void Function(PlannedHarness h)? prepare,
  }) async {
    final h = PlannedHarness(language: language, permissions: permissions);
    prepare?.call(h);
    await h.start(tester, openAhead);
    await tapKey(tester, id == null ? 'try-else' : 'scenario-change-$id');
    await look(tester);
    return h;
  }

  for (final language in ['ar', 'en']) {
    testWidgets('buying something: what it would do, then it is kept and in the chart ($language)', (tester) async {
      final h = await open(tester, language: language);
      expect(inside('scenario-preview', h.s('planning.form.hint')), findsOneWidget);
      await fill(tester, 'scenario-title', 'كاميرا');
      await fill(tester, newAmount, '30000');
      await look(tester);
      expect(h.api.lastBody(preview), {
        'adjustments': [
          {'type': 'purchase', 'title': 'كاميرا', 'on': today, 'amount': money(3000000)},
        ],
        'months': 3,
      });
      await scrollTo(tester, byKey('scenario-preview'));
      expect(inside('scenario-preview', '3,000'), findsOneWidget);
      // Nothing is kept by looking.
      expect(h.api.sent(route), isEmpty);
      final name = h.s('planning.names.purchase', {'title': 'كاميرا', 'amount': '30,000', 'month': h.s('month.12')});
      await scrollTo(tester, byKey('scenario-name'));
      expect(fieldValue(tester, 'scenario-name').text, name);
      await tapKey(tester, 'scenario-save');
      expect(h.api.lastBody(route)['name'], name);
      expect(h.keysOf(route).single, isNotNull);
      expect(byKey('scenario-save'), findsNothing);
      await waitForMessage(tester);
      await scrollTo(tester, byKey('scenario-try1'));
      expect(h.api.sent('GET /scenarios/try1/forecast'), isNotEmpty);
      expect(tester.takeException(), isNull);
    });
  }

  testWidgets('a new monthly cost from a day on', (tester) async {
    final h = await open(tester);
    await tapKey(tester, 'preset-monthly');
    await fill(tester, 'scenario-title', 'نادٍ');
    await fill(tester, newAmount, '500');
    await tapKey(tester, 'scenario-day');
    await chooseDay(tester, '31');
    await tapKey(tester, 'scenario-save');
    expect(h.api.lastBody(route)['adjustments'], [
      {'type': 'monthly', 'title': 'نادٍ', 'direction': 'out', 'on': '2026-12-31', 'amount': money(50000)},
    ]);
  });

  group('something that repeats', () {
    testWidgets('begins with the amount it has, in its own currency', (tester) async {
      final h = await open(tester);
      await fill(tester, newAmount, '777');
      await tapKey(tester, 'preset-repeating');
      await tapKey(tester, 'scenario-item');
      expect(h.api.sent('GET /scheduled-items').last.url.queryParameters['filter[status]'], 'active');
      await tapKey(tester, 'item-rent');
      expect(fieldValue(tester, 'scenario-amount (true, EGP) 1').text, '9,000');
      await fill(tester, 'scenario-amount (true, EGP) 1', '11000');
      // Another one: what was typed for pounds is never said in dollars.
      await tapKey(tester, 'scenario-item');
      await tapKey(tester, 'item-cloud');
      expect(fieldValue(tester, 'scenario-amount (true, USD) 2').text, '20');
      await look(tester);
      expect(((h.api.lastBody(preview)['adjustments'] as List).single as Map)['amount'], money(2000, 'USD'));
      await tapKey(tester, 'scenario-month');
      await tapKey(tester, 'month-2027-02');
      await tapKey(tester, 'scenario-save');
      expect(h.api.lastBody(route)['adjustments'], [
        {'type': 'change_item', 'item_id': 'cloud', 'from': '2027-02', 'amount': money(2000, 'USD')},
      ]);
    });

    testWidgets('that stops needs no amount', (tester) async {
      final h = await open(tester);
      await tapKey(tester, 'preset-repeating');
      await tapKey(tester, 'scenario-item');
      await tapKey(tester, 'item-rent');
      await tapKey(tester, 'item-stops');
      expect(byKey('scenario-amount (true, EGP) 1'), findsNothing);
      await tapKey(tester, 'scenario-save');
      expect(h.api.lastBody(route)['adjustments'], [
        {'type': 'leave_out', 'item_id': 'rent'},
      ]);
      expect(h.api.lastBody(route)['name'], t('planning.names.leave_out', params: {'title': 'الإيجار'}));
    });

    testWidgets('is not offered to who cannot see what repeats', (tester) async {
      final h = await open(tester, permissions: [...aheadRights.where((right) => !right.startsWith('scheduled'))]);
      expect(byKey('preset-repeating'), findsNothing);
      expect(h.api.sent('GET /scheduled-items'), isEmpty);
    });

    testWidgets('nothing that repeats is said, and no error', (tester) async {
      final h = await open(tester, prepare: (h) => h.items = []);
      await tapKey(tester, 'preset-repeating');
      await tapKey(tester, 'scenario-item');
      expect(byKey('no-items'), findsOneWidget);
      expect(h.api.offline, isFalse);
    });

    testWidgets('without a connection the choice says so, and not that there is none', (tester) async {
      final h = await open(tester);
      await tapKey(tester, 'preset-repeating');
      h.api.offline = true;
      await tapKey(tester, 'scenario-item');
      expect(byKey('no-items'), findsNothing);
      h.api.offline = false;
      await tapText(tester, t('common.try_again'));
      expect(byKey('item-rent'), findsOneWidget);
    });
  });

  testWidgets('what is missing is said at its field, and no more once it is there', (tester) async {
    final h = await open(tester);
    await tapKey(tester, 'scenario-save');
    await scrollTo(tester, byKey(newAmount));
    expect(inside(newAmount, t('validation.required')), findsOneWidget);
    await fill(tester, newAmount, '5');
    expect(inside(newAmount, t('validation.required')), findsNothing);
    await tapKey(tester, 'preset-repeating');
    await tapKey(tester, 'scenario-save');
    expect(find.text(t('planning.form.missing_item')), findsOneWidget);
    await tapKey(tester, 'scenario-item');
    await tapKey(tester, 'item-rent');
    expect(find.text(t('planning.form.missing_item')), findsNothing);
    expect(h.api.sent(route), isEmpty);
  });

  testWidgets('a refused field is red at that field until it is changed', (tester) async {
    final h = await open(tester);
    await fill(tester, newAmount, '5');
    h.api.fails(
      route,
      422,
      'validation_failed',
      message: 'راجع البيانات.',
      details: {
        'fields': {
          'name': ['الاسم مستخدم.'],
        },
      },
    );
    await tapKey(tester, 'scenario-save');
    await scrollTo(tester, byKey('scenario-name'));
    expect(inside('scenario-name', 'الاسم مستخدم.'), findsOneWidget);
    await fill(tester, 'scenario-name', 'غيره');
    expect(inside('scenario-name', 'الاسم مستخدم.'), findsNothing);
  });

  group('what it would do', () {
    testWidgets('is asked once after the last key, and an earlier answer says nothing', (tester) async {
      final h = await open(tester);
      final answers = <Completer<http.Response>>[];
      h.api.on(preview, (_) {
        answers.add(Completer());
        return answers.last.future;
      });
      for (final typed in ['1', '10', '100']) {
        await type(tester, newAmount, typed);
        await tester.pump(const Duration(milliseconds: 100));
      }
      await tester.pump(const Duration(milliseconds: 500));
      expect(answers, hasLength(1));
      await type(tester, newAmount, '30000');
      await tester.pump(const Duration(milliseconds: 500));
      http.Response of(int amount) => FakeApi.jsonResponse({
        'data': h.scenarioView([
          {'type': 'purchase', 'on': today, 'amount': money(amount)},
        ], 3),
      });
      answers.last.complete(of(3000000));
      await tester.pumpAndSettle();
      answers.first.complete(of(10000));
      await tester.pumpAndSettle();
      await scrollTo(tester, byKey('scenario-preview'));
      expect(inside('scenario-preview', '3,000'), findsOneWidget);
    });

    testWidgets('that does not come can be tried again, and it can be kept anyway', (tester) async {
      final h = await open(tester);
      h.api.fails(preview, 500, 'server_error');
      await fill(tester, newAmount, '30000');
      await look(tester);
      await scrollTo(tester, byKey('scenario-preview'));
      expect(inside('scenario-preview', t('planning.form.no_preview')), findsOneWidget);
      h.api.on(preview, (request) {
        final body = jsonDecode(request.body) as Map<String, dynamic>;
        return FakeApi.jsonResponse({'data': h.scenarioView(body['adjustments'] as List, 3)});
      });
      await tapVisible(
        tester,
        find.descendant(of: byKey('scenario-preview'), matching: find.text(t('common.try_again'))),
      );
      expect(inside('scenario-preview', '3,000'), findsOneWidget);
    });
  });

  group('a lost answer', () {
    Future<PlannedHarness> lose(WidgetTester tester) async {
      final h = await open(tester);
      final create = h.scenarios.length;
      await fill(tester, newAmount, '100');
      await look(tester);
      h.losesTheAnswer(route);
      await tapKey(tester, 'scenario-save');
      expect(h.scenarios, hasLength(create + 1));
      return h;
    }

    testWidgets('is said, and saving again as it is keeps one', (tester) async {
      final h = await lose(tester);
      expect(find.text(t('planning.unsure.lost')), findsOneWidget);
      h.answersAgain(route);
      await tapKey(tester, 'scenario-save');
      expect(h.triesMade, 1);
      expect(h.keysOf(route).toSet(), hasLength(1));
      expect(byKey('scenario-save'), findsNothing);
    });

    testWidgets('stays said after another try that fails, and something else gets a key of its own', (tester) async {
      final h = await lose(tester);
      h.api.fails(route, 429, 'rate_limited');
      await tapKey(tester, 'scenario-save');
      await scrollTo(tester, find.text(t('planning.unsure.lost')));
      h.answersAgain(route);
      await fill(tester, newAmount, '200');
      await tapKey(tester, 'scenario-save');
      expect(h.keysOf(route).toSet(), hasLength(2));
    });

    testWidgets('can be looked for without losing what is typed', (tester) async {
      await lose(tester);
      await tapText(tester, t('planning.unsure.look'));
      expect(byKey('lowest'), findsOneWidget);
      await goBack(tester);
      expect(fieldValue(tester, newAmount).text, '100');
    });
  });

  group('one that is kept', () {
    testWidgets('is changed: only what is different is sent', (tester) async {
      final h = await open(tester, id: 'phone');
      expect(fieldValue(tester, 'scenario-title').text, 'هاتف');
      expect(byKey('scenario-delete'), findsOneWidget);
      await fill(tester, 'scenario-name', 'هاتف جديد');
      await tapKey(tester, 'scenario-save');
      expect(h.api.lastBody('PATCH /scenarios/phone'), {'name': 'هاتف جديد'});
      await scrollTo(tester, byKey('scenario-phone'));
      expect(inside('scenario-phone', 'هاتف جديد'), findsOneWidget);
    });

    testWidgets('and not changed at all is only closed', (tester) async {
      final h = await open(tester, id: 'flat');
      await tapKey(tester, 'scenario-save');
      expect(h.api.sent('PATCH /scenarios/flat'), isEmpty);
      expect(byKey('scenario-save'), findsNothing);
    });

    testWidgets('its name stays what somebody called it', (tester) async {
      await open(tester, id: 'phone');
      await fill(tester, newAmount, '900');
      await scrollTo(tester, byKey('scenario-name'));
      expect(fieldValue(tester, 'scenario-name').text, phoneBuy);
    });

    testWidgets('with several changes shows them, and only its name is changed', (tester) async {
      final h = await open(
        tester,
        id: 'flat',
        prepare: (h) => h.scenarios = [
          for (final one in h.scenarios)
            {
              ...one,
              'adjustments': [
                ...one['adjustments'] as List,
                {'type': 'leave_out', 'item_id': 'gone'},
              ],
            },
        ],
      );
      await scrollTo(tester, byKey('scenario-changes'));
      expect(inside('scenario-changes', 'الإيجار'), findsOneWidget);
      // What is gone has a name too.
      expect(inside('scenario-changes', t('planning.missing_item')), findsOneWidget);
      expect(byKey('preset-purchase'), findsNothing);
      await fill(tester, 'scenario-name', 'شقة أكبر');
      await tapKey(tester, 'scenario-save');
      expect(h.api.lastBody('PATCH /scenarios/flat'), {'name': 'شقة أكبر'});
    });

    testWidgets('that may only be deleted is only read', (tester) async {
      await open(
        tester,
        id: 'phone',
        prepare: (h) => h.scenarios = [
          for (final one in h.scenarios)
            {
              ...one,
              'can': {'update': false, 'delete': true},
            },
        ],
      );
      expect(byKey('scenario-save'), findsNothing);
      expect(byKey('scenario-changes'), findsOneWidget);
      await scrollTo(tester, byKey('scenario-delete'));
    });

    testWidgets('has its amount hidden while amounts are', (tester) async {
      await open(tester, id: 'phone', prepare: (h) => h.hideBalances());
      await scrollTo(tester, byKey('scenario-amount-hidden'));
      expect(find.textContaining('15,000', findRichText: true), findsNWidgets(1)); // Only in the name somebody gave it.
      await tapKey(tester, 'scenario-amount-hidden');
      expect(fieldValue(tester, newAmount).text, '15,000');
    });
  });

  group('deleting', () {
    Future<void> delete(WidgetTester tester) async {
      await tapKey(tester, 'scenario-delete');
      expect(find.text(t('planning.delete.text')), findsOneWidget);
      await tapText(tester, t('planning.delete.do'));
    }

    testWidgets('asks first, and it is gone from the list', (tester) async {
      final h = await open(tester, id: 'phone');
      await delete(tester);
      expect(h.api.sent('DELETE /scenarios/phone'), hasLength(1));
      await scrollTo(tester, byKey('what-if'));
      expect(byKey('scenario-phone'), findsNothing);
    });

    testWidgets('one that somebody deleted before is done', (tester) async {
      final h = await open(tester, id: 'phone');
      h.scenarios = [...h.scenarios.where((one) => one['id'] != 'phone')];
      await delete(tester);
      expect(byKey('scenario-delete'), findsNothing);
      expect(byKey('scenario-phone'), findsNothing);
    });

    testWidgets('with a lost answer looks whether it is gone', (tester) async {
      final h = await open(tester, id: 'phone');
      h.api.on('DELETE /scenarios/phone', (_) {
        h.scenarios = [...h.scenarios.where((one) => one['id'] != 'phone')];
        return FakeApi.error(504, 'server_error', 'No.');
      });
      await delete(tester);
      expect(byKey('scenario-delete'), findsNothing);
    });

    testWidgets('that did not happen says so and stays', (tester) async {
      final h = await open(tester, id: 'phone');
      h.api.fails('DELETE /scenarios/phone', 500, 'server_error');
      await delete(tester);
      expect(byKey('scenario-delete'), findsOneWidget);
      expect(h.scenarios, hasLength(2));
    });
  });

  testWidgets('leaving with something typed asks', (tester) async {
    await open(tester);
    await fill(tester, newAmount, '100');
    await goBack(tester);
    expect(find.text(t('leave.unsaved')), findsOneWidget);
  });

  testWidgets('another workspace closes the form, and a late answer says nothing there', (tester) async {
    final h = await open(tester);
    await fill(tester, newAmount, '100');
    await look(tester);
    final answer = Completer<http.Response>();
    h.api.on(route, (_) => answer.future);
    await tester.tap(byKey('scenario-save'));
    await tester.pump();
    h.switchWorkspace('01WSSHOP');
    await tester.pump(const Duration(seconds: 1));
    answer.complete(FakeApi.error(500, 'server_error', ''));
    await tester.pumpAndSettle();
    expect(byKey('scenario-save'), findsNothing);
    expect(find.text(t('planning.unsure.left')), findsNothing);
  });
}
