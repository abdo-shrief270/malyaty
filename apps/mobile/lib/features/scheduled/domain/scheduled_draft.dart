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
    this.isOnCard = false,
    PlanDraft? plan,
  }) : plan = plan ?? PlanDraft();

  factory ScheduledDraft.of(ScheduledItem item) {
    final Schedule(:rhythm, :startsOn, :endsOn, :times, :continuesOn) = item.schedule;
    final plan = item.plan;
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
      // The terms of a plan are changed as a whole, from its first payment on.
      day: plan == null ? continuesOn : startsOn,
      end: endsOn != null
          ? ScheduleEnd.on
          : times != null
          ? ScheduleEnd.after
          : ScheduleEnd.never,
      endsOn: endsOn,
      times: times,
      plan: plan == null ? null : PlanDraft.of(plan, isIncoming: item.direction.isIncoming),
    );
  }

  /// What was chosen. [kindFor] is what it is for the API.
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

  /// The account is a credit card.
  bool isOnCard;

  /// What is asked about something paid in parts.
  final PlanDraft plan;

  /// On a credit card, new instalments are a kind of their own. What exists stays what it is.
  ScheduledKind kindFor(ScheduledItem? item) =>
      item == null && kind == ScheduledKind.installment && isOnCard ? ScheduledKind.cardInstallment : kind;

  /// Which way the money goes.
  FlowDirection get direction => kind == ScheduledKind.loan && plan.isLent ? FlowDirection.inflow : kind.direction;

  /// A purchase of the card is turned into payments, and nothing is asked about its amount.
  bool takesPurchase(ScheduledItem? item) => kindFor(item) == ScheduledKind.cardInstallment && plan.usesPurchase;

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
    isOnCard: isOnCard,
    plan: plan.copy(),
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
    plan.follow(before.plan, now.plan);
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
          (other.frequency, other.interval, other.day, other.end, other.endsOn, other.times) &&
      plan.isLike(other.plan);

  /// Whether the days of [item] stay as they are, so that only the end can be another: the 31st stays the 31st, also when
  /// the next day is the 30th. With another rhythm or another next day they are planned anew.
  bool keepsDays(ScheduledItem? item) =>
      item != null &&
      (frequency: frequency, interval: interval ?? 0) == item.schedule.rhythm &&
      (day == null || day == (item.plan == null ? item.schedule.continuesOn : item.schedule.startsOn));

  /// The day everything is counted from.
  String? startsOn(ScheduledItem? item) => keepsDays(item) ? item!.schedule.startsOn : day;

  /// The terms of [item] cannot be others any more: only its name and the like are asked for.
  static bool isFixed(ScheduledItem? item) => item?.plan?.isFixed ?? false;

  /// What is wrong, by the name of the API's field. [today] is today in the workspace.
  Map<String, DraftProblem> problems(ScheduledItem? item, {required String today, required int most}) {
    DraftProblem? whole(int? number, int max) =>
        number == null || number < 1 || number > max ? DraftProblem.notWhole : null;
    DraftProblem? money(Money? amount) => switch (amount?.amount) {
      null => DraftProblem.missing,
      <= 0 => DraftProblem.tooLow,
      final value when value > most => DraftProblem.tooHigh,
      _ => null,
    };
    final start = startsOn(item);
    final kind = kindFor(item);
    final isFixed = ScheduledDraft.isFixed(item);
    final ends = kind.isInParts ? ScheduleEnd.never : end;
    final PlanDraft(:count, :before, :paidBefore, :fee) = plan;
    return {
      if (title.trim().isEmpty) 'title': DraftProblem.missing,
      if (!isFixed && kind != ScheduledKind.loan && !takesPurchase(item)) 'amount': ?money(amount),
      if (accountId == null) 'account_id': DraftProblem.missing,
      if (!isFixed) ...{
        if (kind == ScheduledKind.loan) ...{
          'loan.principal': ?money(plan.principal),
          if (plan.annualRate == null) 'loan.annual_rate': DraftProblem.missing,
        },
        if (kind.isInParts) ...{
          'schedule.total_occurrences': ?whole(count, maxPayments),
          if (paidBefore < 0 || (whole(count, maxPayments) == null && paidBefore >= count!))
            'paid_before': DraftProblem.notWhole,
        },
        if (kind == ScheduledKind.gameya)
          'turn': ?whole(plan.turn, whole(count, maxPayments) == null ? count! : maxPayments),
        // It comes with the first payment, so there is none once that one is paid. A 0 is none.
        if (kind == ScheduledKind.cardInstallment && paidBefore == 0 && (fee?.amount ?? 0) != 0) 'fee': ?money(fee),
        if (takesPurchase(item) && plan.purchase == null) 'purchase_id': DraftProblem.missing,
        'schedule.interval': ?whole(interval, maxInterval),
        if (!keepsDays(item))
          if (day == null)
            'schedule.starts_on': DraftProblem.missing
          else if (day!.compareTo(today) < 0)
            'schedule.starts_on': DraftProblem.past,
      },
      if (ends == ScheduleEnd.on)
        if (endsOn == null)
          'schedule.ends_on': DraftProblem.missing
        else if (start != null && endsOn!.compareTo(start) < 0)
          'schedule.ends_on': DraftProblem.beforeStart,
      if (ends == ScheduleEnd.after) 'schedule.total_occurrences': ?whole(times, maxTimes),
    };
  }

  /// As the API takes it, once nothing is wrong. The whole schedule goes with every change of a part of it. A plan has as
  /// many days as payments are still to come; terms nobody touched keep their days, also where those end on a day.
  Json scheduleJson(ScheduledItem? item) {
    final old = item?.plan;
    final isSame = old != null && keepsDays(item) && old.count == plan.count && old.paidBefore == plan.paidBefore;
    final (endsOn, times) = !kindFor(item).isInParts
        ? (end == ScheduleEnd.on ? this.endsOn : null, end == ScheduleEnd.after ? this.times : null)
        : isSame
        ? (item!.schedule.endsOn, item.schedule.times)
        : (null, (plan.count ?? 0) - plan.paidBefore);
    return {
      'frequency': frequency.name,
      'interval': interval,
      'starts_on': startsOn(item),
      'ends_on': endsOn,
      'total_occurrences': times,
    };
  }

  /// What belongs to the kind: an amount for each time, or the terms of a plan.
  Json termsJson(ScheduledItem? item) {
    final kind = kindFor(item);
    final PlanDraft(:paidBefore, :count, :purchase, :fee) = plan;
    if (!kind.isInParts) return {'amount': amount?.toJson()};
    if (kind == ScheduledKind.loan) {
      return {
        'direction': direction.name,
        'loan': {'principal': plan.principal?.toJson(), 'annual_rate': plan.annualRate, 'method': plan.method.name},
        'paid_before': paidBefore,
      };
    }
    return {
      if (takesPurchase(item)) 'purchase_id': purchase?.id else 'amount': amount?.toJson(),
      'paid_before': paidBefore,
      if (kind == ScheduledKind.gameya) 'turn': plan.turn,
      if (kind == ScheduledKind.cardInstallment)
        'fee': (fee?.amount ?? 0) == 0 || paidBefore > 0 || count == null ? null : fee!.toJson(),
    };
  }

  /// What the API is asked for the days, and for the payments of a plan.
  Json previewJson(ScheduledItem? item) {
    final kind = kindFor(item);
    if (!kind.isInParts) return scheduleJson(item);
    return {
      ...scheduleJson(item),
      'kind': kind.api,
      // No fee is left out: a preview has no word for it.
      for (final MapEntry(:key, :value) in termsJson(item).entries) key: ?value,
    };
  }

  Json toJson(ScheduledItem? item) {
    final takes = takesPurchase(item);
    return {
      'kind': kindFor(item).api,
      'title': title.trim(),
      ...termsJson(item),
      'account_id': accountId,
      // Those of a purchase are taken over where none are sent.
      if (!kind.hasOwnCategories && (!takes || category != null)) 'category_id': category?.id,
      if (!takes || contact != null) 'contact_id': contact?.id,
      // The amount is asked for each time, so it is never recorded by itself.
      'posting_mode': (kind.isEstimate ? PostingMode.ask : mode).api,
      'schedule': scheduleJson(item),
    };
  }

  static const _terms = {'amount', 'direction', 'loan', 'paid_before', 'turn', 'fee', 'schedule'};

  /// What is different from [item], for a change that sends only that. Nothing of terms that are fixed.
  Json changesOf(ScheduledItem item) {
    final before = <String, Object?>{
      'kind': item.kind.api,
      'title': item.title,
      // As the form would write them, so that `18.50` is no change of `18.5`.
      ...ScheduledDraft.of(item).termsJson(item),
      'account_id': item.account.id,
      'category_id': item.category?.id,
      'contact_id': item.contact?.id,
      'posting_mode': item.mode.api,
      'schedule': item.schedule.toJson(),
    };
    final isFixed = ScheduledDraft.isFixed(item);
    final old = item.plan;
    return {
      for (final MapEntry(:key, :value) in toJson(item).entries)
        if (!(isFixed && _terms.contains(key)))
          if (jsonEncode(value) != jsonEncode(before[key]) ||
              // Without an amount the API would divide the old whole anew when there are more or fewer payments.
              (key == 'amount' && old != null && plan.count != old.count))
            key: value,
    };
  }
}
