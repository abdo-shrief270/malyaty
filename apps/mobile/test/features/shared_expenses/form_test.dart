import 'dart:async';

import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:malyaty/core/widgets/widgets.dart' show AppButton;
import 'package:malyaty/features/projects/projects_feature.dart' show isolate;
import 'package:malyaty/features/shared_expenses/shared_expenses_feature.dart';
import 'package:malyaty/features/transactions/transactions_feature.dart';

import '../people_ledger/support.dart';

const split = 'POST /shared-expenses';
const change = 'PATCH /shared-expenses/s1';

void main() {
  Future<PeopleHarness> open(WidgetTester tester, {PeopleHarness? app}) async {
    final it = app ?? PeopleHarness();
    await it.pump(tester, small: true);
    await tapKey(tester, 'nav-shared_expenses');
    await tapKey(tester, 'splits-add');
    return it;
  }

  Future<void> add(WidgetTester tester, String id) async {
    await tapKey(tester, 'add-person');
    await tester.tap(find.text(names[id]!).last);
    await tester.pumpAndSettle();
  }

  Future<void> fillIn(WidgetTester tester, {String amount = '1350', List<String> who = const ['mona', 'nour']}) async {
    await fill(tester, 'split-title', 'عشاء');
    await fill(tester, 'split-amount', amount);
    for (final id in who) {
      await add(tester, id);
    }
  }

  Future<void> sees(WidgetTester tester, String key, String amount) async {
    await scrollTo(tester, byKey(key));
    expect(inside(key, amount), findsOneWidget, reason: key);
  }

  group('a new one', () {
    testWidgets('equally from the usual account, and then how everybody stands', (tester) async {
      final app = await open(tester);
      await fillIn(tester);
      for (final id in ['me', 'mona', 'nour']) {
        await sees(tester, 'part-$id', '450');
      }
      await sees(tester, 'figure-back', '900');
      expect(words('split-save'), contains('1,350'));
      await tapKey(tester, 'split-save');
      expect(app.api.lastBody(split), {
        'title': 'عشاء',
        'split_method': 'equal',
        'shares': [
          {'contact_id': null},
          {'contact_id': 'mona'},
          {'contact_id': 'nour'},
        ],
        'amount': money(135000),
        'account_id': 'cash',
      });
      expect(app.keysOf(split).single, isNotEmpty);
      expect(byKey('split-save'), findsNothing);
      expect(inside('split-open', '900'), findsOneWidget);
      expect(find.text(t('splits.done.added')), findsOneWidget);
      await goBack(tester);
      expect(byKey('split-cut1'), findsOneWidget);
    });

    testWidgets('what does not divide is shown as the API divides it', (tester) async {
      await open(tester);
      await fillIn(tester, amount: '10');
      await sees(tester, 'part-me', '3.34');
      await sees(tester, 'part-mona', '3.33');
      await sees(tester, 'part-nour', '3.33');
      await sees(tester, 'figure-back', '6.66');
    });

    testWidgets('by percent', (tester) async {
      final app = await open(tester);
      await fillIn(tester);
      await tapKey(tester, 'method-percent');
      await sees(tester, 'part-me', '450.09');
      await fill(tester, 'percent-mona', '٥٠');
      await sees(tester, 'part-mona', '675');
      // Both lost half a piastre: it goes to the first.
      await sees(tester, 'part-me', '225.05');
      await tapKey(tester, 'split-save');
      expect(app.api.lastBody(split)['shares'], [
        {'contact_id': null, 'percent': '16.67'},
        {'contact_id': 'mona', 'percent': '50'},
        {'contact_id': 'nour', 'percent': '33.33'},
      ]);
    });

    testWidgets('by amount: the own part is what the others leave, and never more than there is', (tester) async {
      final app = await open(tester);
      await fillIn(tester);
      await tapKey(tester, 'method-exact');
      await fill(tester, 'amount-mona', '1000');
      await scrollTo(tester, byKey('shares-error'));
      expect(inside('shares-error', t('splits.form.over.exact')), findsOneWidget);
      await tapKey(tester, 'split-save');
      expect(app.api.sent(split), isEmpty);
      await fill(tester, 'amount-mona', '600.5');
      expect(byKey('shares-error'), findsNothing);
      await sees(tester, 'part-me', '299.50');
      await tapKey(tester, 'split-save');
      expect(app.api.lastBody(split)['shares'], [
        {'contact_id': null, 'amount': money(29950)},
        {'contact_id': 'mona', 'amount': money(60050)},
        {'contact_id': 'nour', 'amount': money(45000)},
      ]);
    });

    testWidgets('a category counts for the own part', (tester) async {
      final app = await open(tester);
      await fillIn(tester, who: ['mona']);
      await tapKey(tester, 'split-category');
      await tapKey(tester, 'pick-food');
      await tapKey(tester, 'split-save');
      expect(app.api.lastBody(split)['category_id'], 'food');
    });

    testWidgets('what is missing is said, and nothing is sent', (tester) async {
      final app = await open(tester);
      await tapKey(tester, 'split-save');
      expect(find.text(t('splits.form.missing.title')), findsOneWidget);
      await scrollTo(tester, byKey('shares-error'));
      expect(inside('shares-error', t('splits.form.missing.people')), findsOneWidget);
      await add(tester, 'mona');
      expect(byKey('shares-error'), findsNothing);
      await tapKey(tester, 'method-percent');
      await fill(tester, 'percent-mona', '33.333');
      await tapKey(tester, 'split-save');
      await scrollTo(tester, byKey('percent-mona'));
      expect(inside('percent-mona', t('splits.form.missing.percent')), findsOneWidget);
      expect(app.api.sent(split), isEmpty);
    });

    testWidgets('a part that comes to nothing is no part', (tester) async {
      final app = await open(tester);
      await fillIn(tester, amount: '0.02');
      await tapKey(tester, 'split-save');
      await scrollTo(tester, byKey('wrong-nour'));
      expect(inside('wrong-nour', t('splits.form.missing.zero')), findsOneWidget);
      expect(app.api.sent(split), isEmpty);
      await tapKey(tester, 'take-out-nour');
      expect(byKey('person-nour'), findsNothing);
      await tapKey(tester, 'split-save');
      expect(app.api.sent(split), hasLength(1));
    });

    testWidgets('what was wrong with a field is said until it is corrected', (tester) async {
      final app = await open(tester);
      await fillIn(tester);
      app.api.on(
        split,
        (_) => FakeApi.error(422, 'validation_failed', 'No.', {
          'fields': {
            'title': ['عنوان غير مقبول.'],
            'amount': ['مبلغ غير مقبول.'],
          },
        }),
      );
      await tapKey(tester, 'split-save');
      expect(find.text('عنوان غير مقبول.'), findsOneWidget);
      await fill(tester, 'split-title', 'غداء');
      expect(find.text('عنوان غير مقبول.'), findsNothing);
      expect(find.text('مبلغ غير مقبول.'), findsOneWidget);
      await fill(tester, 'split-amount', '1000');
      expect(find.text('مبلغ غير مقبول.'), findsNothing);
    });

    testWidgets('an account in another currency: the amounts of each are read again in it', (tester) async {
      final app = PeopleHarness();
      app.places = [...app.places, accountJson('yen', 'ين', currency: 'JPY')];
      await open(tester, app: app);
      await fillIn(tester, who: ['mona', 'nour']);
      await tapKey(tester, 'method-exact');
      await fill(tester, 'amount-mona', '600');
      await tapKey(tester, 'from-account');
      await tapText(tester, 'ين');
      await scrollTo(tester, byKey('split-save'));
      await tapKey(tester, 'split-save');
      expect(app.api.lastBody(split)['shares'], [
        {'contact_id': null, 'amount': money(300, 'JPY')},
        {'contact_id': 'mona', 'amount': money(600, 'JPY')},
        {'contact_id': 'nour', 'amount': money(450, 'JPY')},
      ]);
    });

    testWidgets('nobody is in it twice', (tester) async {
      await open(tester);
      await add(tester, 'mona');
      await add(tester, 'mona');
      expect(byKey('person-mona'), findsOneWidget);
      expect(find.text(t('splits.form.twice', params: {'name': isolate(names['mona']!)})), findsOneWidget);
    });

    testWidgets('a refusal of one of them is said at that one', (tester) async {
      final app = await open(tester);
      app.api.on(
        split,
        (_) => FakeApi.error(422, 'validation_failed', 'No.', {
          'fields': {
            'shares.2.contact_id': ['هذا الشخص في الأرشيف.'],
          },
        }),
      );
      await fillIn(tester);
      await tapKey(tester, 'split-save');
      await scrollTo(tester, byKey('wrong-nour'));
      expect(inside('wrong-nour', 'هذا الشخص في الأرشيف.'), findsOneWidget);
      // Once somebody changes the people it is not about them any more.
      await tapKey(tester, 'take-out-nour');
      expect(byKey('form-error'), findsNothing);
    });

    for (final (code, key) in [
      ('split_needs_approval', 'splits.error.needs_approval'),
      ('balance_out_of_range', 'transactions.error.balance'),
    ]) {
      testWidgets('$code is said in words', (tester) async {
        final app = await open(tester);
        app.api.fails(split, 409, code);
        await fillIn(tester);
        await tapKey(tester, 'split-save');
        expect(inside('form-error', t(key)), findsOneWidget);
      });
    }

    testWidgets('a lost answer is said, and sent again as it is it is not recorded twice', (tester) async {
      final app = await open(tester);
      app.losesAnswer(split, app.split);
      await fillIn(tester);
      await tapKey(tester, 'split-save');
      expect(inside('form-error', t('splits.unsure.lost')), findsOneWidget);
      await tapKey(tester, 'split-save');
      expect(app.keysOf(split).toSet(), hasLength(1));
      expect(app.recorded, 1);
      expect(byKey('split-save'), findsNothing);
    });

    testWidgets('one the API gave up on: look first, and only then record it anew', (tester) async {
      final app = await open(tester);
      app.api.fails(split, 500, 'server_error');
      await fillIn(tester);
      await tapKey(tester, 'split-save');
      await tapKey(tester, 'unsure-look');
      expect(byKey('splits-all'), findsOneWidget);
      await goBack(tester);
      app.api.on(split, app.split);
      await tapKey(tester, 'unsure-again');
      expect(app.keysOf(split).toSet(), hasLength(2));
      expect(app.recorded, 1);
    });

    testWidgets('leaving asks first once somebody is added', (tester) async {
      await open(tester);
      await add(tester, 'mona');
      await goBack(tester);
      expect(find.text(t('leave.title')), findsOneWidget);
      await tester.tap(find.text(t('leave.stay')));
      await tester.pumpAndSettle();
      expect(byKey('person-mona'), findsOneWidget);
    });

    testWidgets('an answer that comes after the workspace changed says nothing there', (tester) async {
      final app = await open(tester);
      await fillIn(tester);
      final answer = Completer<http.Response>();
      late http.Request asked;
      app.api.on(split, (request) {
        asked = request;
        return answer.future;
      });
      await tester.tap(byKey('split-save'));
      await tester.pump();
      app.switchWorkspace('01WSSHOP');
      await tester.pumpAndSettle();
      answer.complete(app.split(asked));
      await tester.pumpAndSettle();
      expect(byKey('split-save'), findsNothing);
      expect(byKey('split-open'), findsNothing);
      expect(find.text(t('splits.done.added')), findsNothing);
    });

    testWidgets('a private account: what the others see is said', (tester) async {
      final app = PeopleHarness()
        ..members = 2
        ..places = [accountJson('wallet', 'محفظتي', type: 'wallet', private: true)];
      await open(tester, app: app);
      await scrollTo(tester, byKey('others-see'));
    });
  });

  group('an expense that is recorded', () {
    Future<PeopleHarness> entry(WidgetTester tester, {PeopleHarness? app}) async {
      final it = app ?? PeopleHarness();
      await it.start(tester, (context) => openTransaction(context, 'e1'));
      return it;
    }

    testWidgets('only who shares it is asked, and the category goes along unless it changes', (tester) async {
      final app = await entry(tester);
      await tapKey(tester, 'entry-share');
      expect(byKey('split-amount'), findsNothing);
      expect(byKey('from-account'), findsNothing);
      expect(byKey('recorded'), findsOneWidget);
      await add(tester, 'mona');
      await tapKey(tester, 'split-save');
      final sent = app.api.lastBody(split);
      expect(sent.keys.toSet(), {'title', 'split_method', 'shares', 'transaction_id'});
      expect(sent['transaction_id'], 'e1');
      expect(byKey('split-open'), findsOneWidget);
    });

    testWidgets('an API that refuses it says why', (tester) async {
      final app = await entry(tester);
      await tapKey(tester, 'entry-share');
      await add(tester, 'mona');
      for (final (code, key) in [
        ('expense_already_split', 'splits.error.already_split'),
        ('expense_has_several_lines', 'splits.error.several_lines'),
        ('expense_is_not_spending', 'splits.error.not_spending'),
        ('expense_pays_due', 'splits.error.pays_due'),
      ]) {
        app.api.fails(split, 409, code);
        await tapKey(tester, 'split-save');
        expect(inside('form-error', t(key)), findsOneWidget, reason: code);
      }
    });

    testWidgets('only for a recorded expense of one part, and for whoever may', (tester) async {
      for (final (id, changes, rights) in [
        ('e2', <String, dynamic>{}, peopleRights),
        ('e3', <String, dynamic>{}, peopleRights),
        (
          'e1',
          {
            'can': {'update': false},
          },
          peopleRights,
        ),
        ('e1', <String, dynamic>{}, [...peopleRights.where((it) => it != 'shared_expenses.create')]),
        ('e1', <String, dynamic>{}, lookingRights),
      ]) {
        final app = PeopleHarness(permissions: rights)..change(id, changes);
        await app.start(tester, (context) => openTransaction(context, id));
        expect(byKey('entry-held'), findsNothing);
        expect(byKey('entry-share'), findsNothing, reason: '$id $changes');
        await leave(tester);
      }
    });

    testWidgets('hidden balances stay hidden until somebody wants to change a part', (tester) async {
      await entry(tester, app: PeopleHarness()..hideBalances());
      await tapKey(tester, 'entry-share');
      await add(tester, 'mona');
      await tapKey(tester, 'method-exact');
      expect(byKey('amount-mona'), findsNothing);
      await tapText(tester, t('transactions.amount_show'));
      await scrollTo(tester, byKey('amount-mona'));
    });
  });

  group('a change', () {
    Future<PeopleHarness> edit(WidgetTester tester, {PeopleHarness? app}) async {
      final it = app ?? PeopleHarness();
      await it.start(tester, (context) => openSplit(context, 's1'));
      await tapKey(tester, 'split-edit');
      return it;
    }

    testWidgets('only what is different is sent', (tester) async {
      final app = await edit(tester);
      await fill(tester, 'split-title', 'عشاء العيد');
      await tapKey(tester, 'split-save');
      expect(app.api.lastBody(change), {'title': 'عشاء العيد'});
      expect(find.text('عشاء العيد'), findsOneWidget);
    });

    testWidgets('the people and the way go together', (tester) async {
      final app = await edit(tester);
      await tapKey(tester, 'take-out-nour');
      await sees(tester, 'part-mona', '675');
      await tapKey(tester, 'split-save');
      expect(app.api.lastBody(change), {
        'split_method': 'equal',
        'shares': [
          {'contact_id': null},
          {'contact_id': 'mona'},
        ],
      });
      expect(inside('split-open', '675'), findsOneWidget);
    });

    testWidgets('nothing different: nothing is sent', (tester) async {
      final app = await edit(tester);
      await tapKey(tester, 'split-save');
      expect(app.api.sent(change), isEmpty);
      expect(byKey('split-save'), findsNothing);
    });

    testWidgets('whoever paid something cannot be taken out', (tester) async {
      await edit(
        tester,
        app: PeopleHarness()
          ..putSplit(
            splitJson('s1', parts: [part(null, 45000), part('mona', 45000, settled: 10000), part('nour', 45000)]),
          ),
      );
      await scrollTo(tester, byKey('person-mona'));
      expect(words('person-mona'), contains('100'));
      expect(byKey('take-out-mona'), findsNothing);
      expect(byKey('take-out-nour'), findsOneWidget);
    });

    testWidgets('somebody paid meanwhile: it is said at them', (tester) async {
      final app = await edit(tester);
      app.api.fails(change, 409, 'due_has_payments', details: {'contact_id': 'mona'});
      await tapKey(tester, 'take-out-nour');
      await tapKey(tester, 'split-save');
      await scrollTo(tester, byKey('wrong-mona'));
      expect(inside('wrong-mona', t('dues.error.has_payments')), findsOneWidget);
    });

    testWidgets('a lost answer is found out', (tester) async {
      final app = await edit(tester);
      app.losesAnswer(change, (_) {
        app.putSplit(splitJson('s1', parts: [part(null, 67500), part('mona', 67500)]));
        return http.Response('', 204);
      });
      await tapKey(tester, 'take-out-nour');
      await tapKey(tester, 'split-save');
      expect(find.text(t('common.saved')), findsOneWidget);
      expect(byKey('split-save'), findsNothing);
    });

    testWidgets('one that never got there says so, and what is typed stays', (tester) async {
      final app = await edit(tester);
      app.losesAnswer(change, (_) => http.Response('', 204));
      await tapKey(tester, 'take-out-nour');
      await tapKey(tester, 'split-save');
      expect(byKey('change-unsure'), findsOneWidget);
      expect(byKey('person-nour'), findsNothing);
    });

    testWidgets('a split without the own part can be given one', (tester) async {
      final app = await edit(
        tester,
        app: PeopleHarness()..putSplit(splitJson('s1', parts: [part('mona', 50000), part('nour', 50000)])),
      );
      await sees(tester, 'part-mona', '500');
      await tapKey(tester, 'count-me');
      await sees(tester, 'part-me', '333.34');
      expect(byKey('count-me'), findsNothing);
      await tapKey(tester, 'split-save');
      expect(app.api.lastBody(change)['shares'], hasLength(3));
    });

    testWidgets('it starts with the split as it is now: somebody added meanwhile is not taken out', (tester) async {
      final app = PeopleHarness();
      await app.start(tester, (context) => openSplit(context, 's1'));
      app.putSplit(
        splitJson('s1', parts: [part(null, 33750), part('mona', 33750), part('nour', 33750), part('omar', 33750)]),
      );
      await tapKey(tester, 'split-edit');
      await scrollTo(tester, byKey('person-omar'));
      await tapKey(tester, 'take-out-nour');
      await tapKey(tester, 'split-save');
      expect(app.api.lastBody(change)['shares'], [
        {'contact_id': null},
        {'contact_id': 'mona'},
        {'contact_id': 'omar'},
      ]);
    });

    testWidgets('it cannot be read: there is no form, and it is asked again', (tester) async {
      final app = PeopleHarness();
      await app.start(tester, (context) => openSplit(context, 's1'));
      app.api.offline = true;
      await tapKey(tester, 'split-edit');
      expect(byKey('split-save'), findsNothing);
      app.api.offline = false;
      await tester.tap(find.byType(AppButton).first);
      await tester.pumpAndSettle();
      expect(byKey('split-save'), findsOneWidget);
      await goBack(tester);

      app.splits = [];
      await tapKey(tester, 'split-edit');
      expect(byKey('split-save'), findsNothing);
      expect(find.text(t('splits.gone')), findsOneWidget);
    });
  });
}
