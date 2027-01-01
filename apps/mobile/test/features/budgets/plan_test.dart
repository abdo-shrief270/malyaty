import 'package:flutter_test/flutter_test.dart';
import 'package:malyaty/core/money/money.dart';
import 'package:malyaty/features/budgets/domain/budget.dart';
import 'package:malyaty/features/budgets/domain/plan_draft.dart';
import 'package:malyaty/features/budgets/domain/plan_month.dart';
import 'package:malyaty/features/categories/categories_feature.dart';

import '../categories/support.dart' show categoriesJson, categoryJson;
import 'support.dart';

PlanCategory _category(String id) => PlanCategory(id: id, name: id);

PlanRow _row(String id, {int? amount, int? saved, bool rollover = false, List<int> thresholds = const [80, 100]}) =>
    PlanRow(category: _category(id), amount: amount, saved: saved, rollover: rollover, thresholds: thresholds);

final _categories = CategoryList([
  for (final json in categoriesJson()['data'] as List) Category.fromJson(json as Map<String, dynamic>),
]);

/// What somebody types into the plan of [h].
PlanDraft _draft(BudgetHarness h, {Map<String, Money>? lastMonth, CategoryList? categories}) =>
    PlanDraft(_plan(h), categories: categories ?? _categories, lastMonth: lastMonth);

MonthPlan _plan(BudgetHarness h) =>
    MonthPlan.fromJson(h.status(thisMonth), envelopes: h.mode == 'envelope' ? h.envelopeMonth(thisMonth) : null);

/// The numbers of a month, and the plan while somebody changes it.
void main() {
  group('the months', () {
    test('are counted over the end of a year', () {
      expect(addMonths('2026-12', 1), '2027-01');
      expect(addMonths('2027-01', -1), '2026-12');
      expect(addMonths('2026-12', 12), '2027-12');
      expect(daysOf('2026-12'), (from: '2026-12-01', to: '2026-12-31'));
      expect(daysOf('2028-02'), (from: '2028-02-01', to: '2028-02-29'));
      expect(MonthIs.of('2026-11', now: '2026-12'), MonthIs.past);
      expect(MonthIs.of('2026-12', now: '2026-12'), MonthIs.now);
      expect(MonthIs.of('2027-01', now: '2026-12'), MonthIs.ahead);
    });
  });

  group('how far a plan is', () {
    Usage usage(int amount, int spent, {int carried = 0, List<int> thresholds = const [80, 100]}) =>
        Usage.fromJson(usageJson(amount, spent, carried: carried, thresholds: thresholds));

    test('is said by what is left and the thresholds that were passed', () {
      expect(usage(100, 10).standing, Standing.fine);
      expect(usage(100, 80).standing, Standing.near);
      expect(usage(100, 80, thresholds: const []).standing, Standing.fine);
      expect(usage(100, 100).standing, Standing.used);
      expect(usage(100, 101).standing, Standing.over);
      expect(usage(0, 0).standing, Standing.fine, reason: 'nothing was planned');
      expect(usage(0, 5).standing, Standing.over);
    });

    test('fills a bar to its end and no further', () {
      expect(usage(100, 250).usedPart, 100);
      expect(usage(0, 5).usedPart, 100);
      expect(usage(0, 0).usedPart, 0);
      expect(usage(100, 50, carried: 100).toSpend.amount, 200);
    });
  });

  group('a typed percent', () {
    test('is a whole number from 0 to 100, in any digits', () {
      for (final (text, percent) in [
        ('50', 50),
        (' 50 % ', 50),
        ('٣٠٪', 30),
        ('۲۰', 20),
        ('0', 0),
        ('100', 100),
        ('007', 7),
        ('50.0', 50),
      ]) {
        expect(readWholePercent(text), percent, reason: text);
      }
      for (final text in ['', '12.5', '101', '-5', 'x', '1,000']) {
        expect(readWholePercent(text), isNull, reason: text);
      }
    });

    test('of an amount is rounded down, without a fraction on the way', () {
      expect(percentPart(const Money(333, 'EGP'), 50), const Money(166, 'EGP'));
      expect(percentPart(const Money(9007199254740991, 'EGP'), 50), const Money(4503599627370495, 'EGP'));
    });
  });

  group('the switches', () {
    test('say nothing where the limits are not all the same', () {
      bool carries(PlanRow row) => row.rollover;
      final one = _row('a', amount: 1, saved: 1, rollover: true);
      expect(commonSwitch([one], carries, fallback: false), isTrue);
      expect(commonSwitch([one, _row('b', amount: 1, saved: 1)], carries, fallback: false), isNull);
      expect(commonSwitch([_row('b', rollover: true)], carries, fallback: false), isFalse, reason: 'none is saved');
    });

    test('leave what another client set', () {
      expect(thresholdsWith([50, 80], near: false, used: true), [50, 100]);
      expect(thresholdsWith([50, 80], near: null, used: null), [50, 80]);
      expect(thresholdsWith([], near: true, used: true), [80, 100]);
    });
  });

  group('a newer answer under what is typed', () {
    test('changes the rows nobody touched, and brings in what is new there', () {
      final same = _row('same', amount: 5, saved: 5);
      final typed = _row('typed', amount: 9, saved: 5);
      final gone = _row('gone', amount: 5, saved: 5);
      final empty = _row('empty');
      final out = _row('out', amount: 5, saved: 5);
      final rows = [same, typed, gone, empty];
      final back = followPlan(
        rows,
        [out],
        [
          _row('same', amount: 7, saved: 7, rollover: true),
          _row('typed', amount: 7, saved: 7),
          _row('empty', amount: 3, saved: 3),
          _row('new', amount: 2, saved: 2),
        ],
      );
      expect((same.amount, same.saved, same.rollover, same.round), (7, 7, true, 1));
      expect((typed.amount, typed.saved, typed.round), (9, 7, 0), reason: 'what is typed stays');
      expect((gone.amount, gone.saved), (null, null));
      expect(out.saved, isNull, reason: 'it ended already');
      expect(back.map((row) => row.category.id), ['empty', 'new']);
      expect(rows.last.category.id, 'new');
    });

    test('leaves what is no amount in its field', () {
      final wrong = _row('wrong', saved: 5)..isUnreadable = true;
      followPlan([wrong], [], [_row('wrong', amount: 7, saved: 7)]);
      expect((wrong.amount, wrong.round, wrong.isChanged), (null, 0, true));
    });
  });

  group('the plan somebody types', () {
    test('starts with the main categories money went to last month', () {
      final h = BudgetHarness(mode: 'none');
      const spent = {'home': Money(100, 'EGP'), 'groceries': Money(50, 'EGP')};
      expect(_draft(h, lastMonth: spent).limits.map((row) => row.category.id), ['home']);
      expect(_draft(h).limits.map((row) => row.category.id), ['food', 'home', 'fees']);
    });

    test('suggests no category that is archived or only changes hands', () {
      final categories = CategoryList([
        for (final json in [
          categoryJson('lent', 'سلف', counted: false),
          categoryJson('old', 'قديم', archived: true),
          for (var at = 0; at < 9; at++) categoryJson('c$at', 'تصنيف $at'),
        ])
          Category.fromJson(json),
      ]);
      final draft = _draft(BudgetHarness(mode: 'none'), categories: categories);
      expect(draft.limits.map((row) => row.category.id), ['c0', 'c1', 'c2', 'c3', 'c4', 'c5']);
    });

    test('sends every limit, with the switches', () {
      final h = BudgetHarness();
      h.budgets = [
        h.limit('food', 100, thresholds: [50, 80]),
        h.limit('home', 200),
      ];
      final draft = _draft(h);
      expect((draft.near, draft.used, draft.carry), (true, null, false));
      expect(draft.isDirty, isFalse);
      draft.carry = true;
      expect(draft.isDirty, isTrue);
      expect(draft.limitInputs, [
        {
          'category_id': 'food',
          'amount': money(100),
          'rollover': true,
          'alert_thresholds': [50, 80],
        },
        {
          'category_id': 'home',
          'amount': money(200),
          'rollover': true,
          'alert_thresholds': [80, 100],
        },
      ]);
    });

    test('sends only the envelopes that change, and gives back what is taken out', () {
      final h = BudgetHarness(mode: 'envelope')..fromBefore = 10000;
      final draft = _draft(h);
      expect(draft.stays, isNull, reason: 'one does not stay');
      expect(draft.toShare.amount, 2200000 + 10000 - 800000);
      expect(draft.envelopeInputs, isEmpty);
      draft.envelopes.first.amount = 700000;
      draft.takeOut(draft.envelopes.last);
      draft.takeOut(draft.add(_category('cafes')));
      expect(draft.toShare.amount, 2210000 - 850000);
      expect(draft.envelopeInputs, [
        {'category_id': 'food', 'amount': money(700000), 'rollover': true},
        {'category_id': 'fees', 'amount': null},
      ]);
      // It was there: it comes back as it was.
      expect(draft.add(_category('fees')).amount, 50000);
      expect(draft.out, isEmpty);
    });

    test('knows what is wrong with a row', () {
      final draft = _draft(BudgetHarness());
      RowProblem? problem(PlanRow row) => draft.problemOf(row, largest: 1000);
      expect(problem(_row('a')), isNull, reason: 'nobody typed in it');
      expect(problem(_row('a', saved: 5)), RowProblem.missingOrOut);
      expect(problem(_row('a', amount: 0)), RowProblem.zero);
      expect(problem(_row('a', amount: 1001)), RowProblem.tooLarge);
      expect(problem(_row('a')..isUnreadable = true), RowProblem.unreadable);
      draft.way = BudgetMode.envelopes;
      expect(problem(_row('a', saved: 5)), RowProblem.missingOrZero);
      expect(problem(_row('a', amount: 0)), isNull);
    });

    test('has parts of the income that add up to 100', () {
      final draft = _draft(BudgetHarness(mode: 'percentage'));
      expect(draft.wantedTargets, (needs: 50, wants: 30, savings: 20));
      expect((draft.hasWay, draft.isDirty), (true, false));
      draft.targets[BudgetGroup.needs] = '60';
      expect(draft.wantedTargets, isNull);
      draft.targets[BudgetGroup.wants] = '٢٠';
      expect(draft.wantedTargets, (needs: 60, wants: 20, savings: 20));
      expect((draft.hasWay, draft.isDirty), (false, true));
    });
  });
}
