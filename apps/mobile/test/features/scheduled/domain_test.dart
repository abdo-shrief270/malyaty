import 'package:flutter_test/flutter_test.dart';
import 'package:malyaty/core/money/money.dart';
import 'package:malyaty/features/scheduled/domain/scheduled_draft.dart';
import 'package:malyaty/features/scheduled/domain/scheduled_item.dart';

import 'support.dart';

void main() {
  ScheduledItem item([Map<String, dynamic> schedule = const {}]) =>
      ScheduledItem.fromJson(itemJson('rent', 'الإيجار', schedule: schedule));
  Map<String, DraftProblem> wrong(ScheduledDraft draft, [ScheduledItem? item]) =>
      draft.problems(item, today: today, most: 1000000);

  test('counts as Arabic does', () {
    String form(int count) => countedForm('ar', count);
    expect([1, 2, 3, 10, 11, 99, 100, 102, 103, 366].map(form), [
      'one', 'two', 'few', 'few', 'many', 'many', 'other', 'other', 'few', 'many', //
    ]);
    expect([1, 2, 11].map((count) => countedForm('en', count)), ['one', 'other', 'other']);
  });

  test('reads what it does not know without failing', () {
    final unknown = ScheduledItem.fromJson({...itemJson('x', 'شيء', kind: 'from_the_future', direction: 'inflow')});
    expect(unknown.kind, ScheduledKind.income);
    final day = Occurrence.fromJson({...dayJson('d', itemJson('x', 'شيء'), today), 'problem': 'new_problem'});
    expect(day.problem, OccurrenceProblem.other);
    expect(Occurrence.fromJson(const {}).isWaiting, isFalse);
    expect(ScheduledItem.fromJson(const {}).canUpdate, isFalse);
  });

  test('what the phone keeps allows nothing and names nobody', () {
    final kept = ScheduledItem.forPhone(itemJson('rent', 'الإيجار', contact: {'id': 'mona', 'name': 'منى'}));
    expect(kept, isNot(contains('contact')));
    expect(ScheduledItem.fromJson(kept).canDelete, isFalse);
    final day = Occurrence.fromJson(Occurrence.forPhone(dayJson('d', itemJson('x', 'شيء'), today)));
    expect((day.canConfirm, day.canSkip, day.isWaiting), (false, false, true));
  });

  test('says what is missing or wrong', () {
    expect(wrong(ScheduledDraft(day: today)), {
      'title': DraftProblem.missing,
      'amount': DraftProblem.missing,
      'account_id': DraftProblem.missing,
    });
    ScheduledDraft fine() =>
        ScheduledDraft(title: 'الإيجار', amount: const Money(100, 'EGP'), accountId: 'cash', day: today);
    expect(wrong(fine()), isEmpty);
    expect(wrong(fine()..amount = const Money(0, 'EGP')), {'amount': DraftProblem.tooLow});
    expect(wrong(fine()..amount = const Money(1000001, 'EGP')), {'amount': DraftProblem.tooHigh});
    for (final interval in [null, 0, 367]) {
      expect(wrong(fine()..interval = interval), {'schedule.interval': DraftProblem.notWhole});
    }
    expect(wrong(fine()..day = '2026-12-21'), {'schedule.starts_on': DraftProblem.past});
    expect(wrong(fine()..end = ScheduleEnd.on), {'schedule.ends_on': DraftProblem.missing});
    expect(
      wrong(
        fine()
          ..end = ScheduleEnd.on
          ..endsOn = '2026-12-21',
      ),
      {'schedule.ends_on': DraftProblem.beforeStart},
    );
    expect(wrong(fine()..end = ScheduleEnd.after), {'schedule.total_occurrences': DraftProblem.notWhole});
    // What does not count any more is not checked.
    expect(wrong(fine()..times = 5000), isEmpty);
  });

  test('the 31st stays the 31st as long as the rhythm and the next day do', () {
    final record = item({'starts_on': '2026-08-31', 'continues_on': '2027-02-28'});
    final draft = ScheduledDraft.of(record);
    expect(draft.changesOf(record), isEmpty);
    draft
      ..end = ScheduleEnd.on
      ..endsOn = '2027-12-31';
    expect((draft.changesOf(record)['schedule'] as Map)['starts_on'], '2026-08-31');
    draft.day = '2027-03-05';
    expect((draft.changesOf(record)['schedule'] as Map)['starts_on'], '2027-03-05');
    // Somebody comes back to what it was.
    draft
      ..day = '2027-02-28'
      ..end = ScheduleEnd.never;
    expect(draft.changesOf(record), isEmpty);
  });

  group('what is still to come', () {
    Schedule plan(String starts, {Frequency by = Frequency.monthly, int every = 1, String? next, String? last}) =>
        Schedule(rhythm: (frequency: by, interval: every), startsOn: starts, continuesOn: next, lastOn: last);

    test('is without the days that were recorded ahead, and without those that passed', () {
      const answer = SchedulePreview(days: ['2027-01-01', '2027-02-01', '2027-03-01'], count: 12, lastOn: '2027-09-01');
      final rest = answer.restOf(plan('2026-10-01', next: '2027-02-01', last: '2027-09-01'))!;
      expect(rest.days, ['2027-02-01', '2027-03-01']);
      expect(rest.count, 8);
      expect(rest.lastOn, '2027-09-01');
    });

    test('of one that goes on has no number', () {
      const answer = SchedulePreview(days: ['2027-01-01', '2027-02-01']);
      final rest = answer.restOf(plan('2026-10-01', next: '2027-01-01'))!;
      expect((rest.days.length, rest.count), (2, null));
    });

    test('is nothing when the new end is before the next day', () {
      const answer = SchedulePreview(days: ['2027-01-01'], count: 4, lastOn: '2027-01-01');
      final rest = answer.restOf(plan('2026-10-01', next: '2027-02-01'))!;
      expect(rest.days, isEmpty);
      expect(rest.count, isNull);
    });

    test('of one that was over begins after its last day', () {
      const answer = SchedulePreview(days: ['2026-12-31', '2027-01-31', '2027-02-28'], count: 5, lastOn: '2027-02-28');
      final rest = answer.restOf(plan('2026-10-31', last: '2026-12-31'))!;
      expect(rest.days, ['2027-01-31', '2027-02-28']);
      expect(rest.count, 2);
    });

    test('names the next day also when more were recorded than the answer names', () {
      const answer = SchedulePreview(days: ['2027-01-01', '2027-01-08'], count: 20, lastOn: '2027-05-14');
      final rest = answer.restOf(plan('2027-01-01', by: Frequency.weekly, next: '2027-01-15', last: '2027-05-14'))!;
      expect(rest.days, ['2027-01-15']);
      expect(rest.count, 18);
      expect(answer.restOf(plan('2027-01-01', by: Frequency.weekly, last: '2027-01-08')), isNull);
    });

    test('is counted in the steps of each rhythm', () {
      expect(plan('2026-12-22', by: Frequency.custom, every: 30).numberOf('2027-02-20'), 2);
      expect(plan('2026-12-22', by: Frequency.weekly, every: 2).numberOf('2027-01-19'), 2);
      expect(plan('2026-08-31', every: 3).numberOf('2027-02-28'), 2);
      expect(plan('2026-08-31', by: Frequency.quarterly).numberOf('2027-02-28'), 2);
      expect(plan('2024-02-29', by: Frequency.yearly).numberOf('2027-02-28'), 3);
    });
  });

  test('one without a next day needs one only for another rhythm', () {
    final ended = item({'continues_on': null});
    final draft = ScheduledDraft.of(ended);
    expect(wrong(draft, ended), isEmpty);
    draft.interval = 2;
    expect(wrong(draft, ended), {'schedule.starts_on': DraftProblem.missing});
  });

  test('takes over what somebody else changed, and keeps what was entered', () {
    final before = item();
    final draft = ScheduledDraft.of(before)
      ..title = 'إيجار الشقة'
      ..end = ScheduleEnd.after
      ..times = 5;
    final now = ScheduledItem.fromJson({
      ...itemJson('rent', 'سكن', amount: 900000, mode: 'auto'),
      'schedule': {...before.schedule.toJson(), 'interval': 2, 'continues_on': '2027-02-01', 'ends_on': '2028-01-01'},
    });
    draft.follow(ScheduledDraft.of(before), ScheduledDraft.of(now));
    expect((draft.title, draft.end, draft.times), ('إيجار الشقة', ScheduleEnd.after, 5));
    expect((draft.amount?.amount, draft.mode, draft.interval, draft.day), (900000, PostingMode.auto, 2, '2027-02-01'));
    expect(draft.changesOf(now).keys, ['title', 'schedule']);
  });

  test('a bill that changes is asked for, whatever was chosen before', () {
    final draft = ScheduledDraft(mode: PostingMode.auto, kind: ScheduledKind.bill);
    expect(draft.toJson(null)['posting_mode'], 'confirm');
  });
}
