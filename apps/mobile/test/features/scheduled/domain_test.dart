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
