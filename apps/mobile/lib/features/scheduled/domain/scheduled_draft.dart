import 'dart:convert';

import '../../../core/api/json.dart';
import '../../../core/money/money.dart';
import '../../contacts/contacts_feature.dart' show ContactSummary;
import 'scheduled_item.dart';

/// When it ends. [on] a day, or [after] a number of times.
enum ScheduleEnd { never, on, after }

/// What is wrong with a draft, before the API is asked.
enum DraftProblem { missing, tooLow, tooHigh, notWhole, past, beforeStart }

/// What the form holds about something that repeats: a new one, or one that is changed.
class ScheduledDraft {
  ScheduledDraft({
    this.kind = ScheduledKind.expense,
    this.title = '',
    this.amount,
    this.accountId,
    this.category,
    this.contact,
    this.mode = PostingMode.ask,
    this.frequency = Frequency.monthly,
    this.interval = 1,
    this.day,
    this.end = ScheduleEnd.never,
    this.endsOn,
    this.times,
  });

  factory ScheduledDraft.of(ScheduledItem item) {
    final Schedule(:rhythm, :endsOn, :times, :continuesOn) = item.schedule;
    return ScheduledDraft(
      kind: item.kind,
      title: item.title,
      amount: item.amount,
      accountId: item.account.id,
      category: item.category,
      contact: item.contact,
      mode: item.mode,
      frequency: rhythm.frequency,
      interval: rhythm.interval,
      day: continuesOn,
      end: endsOn != null
          ? ScheduleEnd.on
          : times != null
          ? ScheduleEnd.after
          : ScheduleEnd.never,
      endsOn: endsOn,
      times: times,
    );
  }

  ScheduledKind kind;
  String title;
  Money? amount;
  String? accountId;
  ScheduledCategory? category;
  ContactSummary? contact;
  PostingMode mode;
  Frequency frequency;

  /// Null while no whole number is typed.
  int? interval;

  /// The first day, or the next one of something that exists.
  String? day;
  ScheduleEnd end;
  String? endsOn;
  int? times;

  ScheduledDraft copy() => ScheduledDraft(
    kind: kind,
    title: title,
    amount: amount,
    accountId: accountId,
    category: category,
    contact: contact,
    mode: mode,
    frequency: frequency,
    interval: interval,
    day: day,
    end: end,
    endsOn: endsOn,
    times: times,
  );

  /// Takes over what is different in the newest version of the record: from [before], what the form was filled with, to
  /// [now]. What the person changed stays.
  void follow(ScheduledDraft before, ScheduledDraft now) {
    if (kind == before.kind) kind = now.kind;
    if (title == before.title) title = now.title;
    if (amount == before.amount) amount = now.amount;
    if (accountId == before.accountId) accountId = now.accountId;
    if (category?.id == before.category?.id) category = now.category;
    if (contact?.id == before.contact?.id) contact = now.contact;
    if (mode == before.mode) mode = now.mode;
    if (frequency == before.frequency && interval == before.interval) {
      frequency = now.frequency;
      interval = now.interval;
    }
    if (day == before.day) day = now.day;
    if (end == before.end && endsOn == before.endsOn && times == before.times) {
      end = now.end;
      endsOn = now.endsOn;
      times = now.times;
    }
  }

  bool isLike(ScheduledDraft other) =>
      (kind, title.trim(), amount, accountId, category?.id, contact?.id, mode) ==
          (
            other.kind,
            other.title.trim(),
            other.amount,
            other.accountId,
            other.category?.id,
            other.contact?.id,
            other.mode,
          ) &&
      (frequency, interval, day, end, endsOn, times) ==
          (other.frequency, other.interval, other.day, other.end, other.endsOn, other.times);

  /// Whether the days of [item] stay as they are, so that only the end can be another: the 31st stays the 31st, also when
  /// the next day is the 30th. With another rhythm or another next day they are planned anew.
  bool keepsDays(ScheduledItem? item) =>
      item != null &&
      (frequency: frequency, interval: interval ?? 0) == item.schedule.rhythm &&
      (day == null || day == item.schedule.continuesOn);

  /// The day everything is counted from.
  String? startsOn(ScheduledItem? item) => keepsDays(item) ? item!.schedule.startsOn : day;

  /// What is wrong, by the name of the API's field. [today] is today in the workspace.
  Map<String, DraftProblem> problems(ScheduledItem? item, {required String today, required int most}) {
    DraftProblem? whole(int? number, int max) =>
        number == null || number < 1 || number > max ? DraftProblem.notWhole : null;
    final start = startsOn(item);
    return {
      if (title.trim().isEmpty) 'title': DraftProblem.missing,
      'amount': ?switch (amount?.amount) {
        null => DraftProblem.missing,
        <= 0 => DraftProblem.tooLow,
        final value when value > most => DraftProblem.tooHigh,
        _ => null,
      },
      if (accountId == null) 'account_id': DraftProblem.missing,
      'schedule.interval': ?whole(interval, maxInterval),
      if (!keepsDays(item))
        if (day == null)
          'schedule.starts_on': DraftProblem.missing
        else if (day!.compareTo(today) < 0)
          'schedule.starts_on': DraftProblem.past,
      if (end == ScheduleEnd.on)
        if (endsOn == null)
          'schedule.ends_on': DraftProblem.missing
        else if (start != null && endsOn!.compareTo(start) < 0)
          'schedule.ends_on': DraftProblem.beforeStart,
      if (end == ScheduleEnd.after) 'schedule.total_occurrences': ?whole(times, maxTimes),
    };
  }

  /// As the API takes it, once nothing is wrong. The whole schedule goes with every change of a part of it.
  Json scheduleJson(ScheduledItem? item) => {
    'frequency': frequency.name,
    'interval': interval,
    'starts_on': startsOn(item),
    'ends_on': end == ScheduleEnd.on ? endsOn : null,
    'total_occurrences': end == ScheduleEnd.after ? times : null,
  };

  Json toJson(ScheduledItem? item) => {
    'kind': kind.api,
    'title': title.trim(),
    'amount': amount?.toJson(),
    'account_id': accountId,
    'category_id': category?.id,
    'contact_id': contact?.id,
    // The amount is asked for each time, so it is never recorded by itself.
    'posting_mode': (kind.isEstimate ? PostingMode.ask : mode).api,
    'schedule': scheduleJson(item),
  };

  /// What is different from [item], for a change that sends only that.
  Json changesOf(ScheduledItem item) {
    final before = <String, Object?>{
      'kind': item.kind.api,
      'title': item.title,
      'amount': item.amount.toJson(),
      'account_id': item.account.id,
      'category_id': item.category?.id,
      'contact_id': item.contact?.id,
      'posting_mode': item.mode.api,
      'schedule': item.schedule.toJson(),
    };
    return {
      for (final MapEntry(:key, :value) in toJson(item).entries)
        if (jsonEncode(value) != jsonEncode(before[key])) key: value,
    };
  }
}
