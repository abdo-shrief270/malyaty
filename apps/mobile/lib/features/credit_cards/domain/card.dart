import 'dart:math';

import '../../../core/api/json.dart';
import '../../../core/money/money.dart';
import '../../projects/projects_feature.dart' show percentOf;

// What packages/contracts/openapi/credit_cards.yaml knows of a credit card. A percentage stays the text the API sent.

Money? _moneyOrNull(Object? json) => json is Json ? Money.fromJson(json) : null;

/// What a card gives back. Its [name] is the API's value.
enum RewardType {
  none,
  cashback,
  points;

  static RewardType parse(Object? value) => values.asNameMap()[value] ?? none;
}

/// What the bank agreed on.
class CardSettings {
  const CardSettings({
    required this.limit,
    required this.statementDay,
    required this.dueDay,
    required this.least,
    required this.interest,
    required this.annualFee,
    required this.annualMonth,
    required this.lateFee,
    required this.cashFee,
    required this.reward,
    required this.rewardRate,
  });

  static CardSettings? fromJson(Object? value) {
    final json = asJson(value);
    if (json.isEmpty) return null;
    return CardSettings(
      limit: Money.fromJson(asJson(json['limit'])),
      statementDay: asInt(json['statement_day']),
      dueDay: asInt(json['due_day']),
      least: asString(json['min_payment_percent']),
      interest: asString(json['monthly_interest_rate']),
      annualFee: Money.fromJson(asJson(json['annual_fee'])),
      annualMonth: json['annual_fee_month'] == null ? null : asInt(json['annual_fee_month']),
      lateFee: Money.fromJson(asJson(json['late_fee'])),
      cashFee: asString(json['cash_advance_fee_percent']),
      reward: RewardType.parse(json['reward_type']),
      rewardRate: asString(json['reward_rate']),
    );
  }

  final Money limit;

  /// Of the month; a shorter month has its last day.
  final int statementDay;
  final int dueDay;

  /// The least to pay, in percent of a statement.
  final String least;

  /// In percent a month.
  final String interest;
  final Money annualFee;
  final int? annualMonth;
  final Money lateFee;
  final String cashFee;
  final RewardType reward;
  final String rewardRate;
}

/// What is to pay now.
class CardToPay {
  const CardToPay({required this.amount, required this.least, required this.dueOn, required this.daysLeft});

  static CardToPay? fromJson(Object? value) {
    final json = asJson(value);
    if (json.isEmpty) return null;
    return CardToPay(
      amount: Money.fromJson(asJson(json['amount'])),
      least: Money.fromJson(asJson(json['minimum'])),
      dueOn: asString(json['due_on']),
      daysLeft: json['days_left'] is int ? json['days_left'] as int : null,
    );
  }

  final Money amount;

  /// Zero when that much was paid already.
  final Money least;
  final String dueOn;

  /// Below zero when the day has passed. Null for an answer the phone kept: that was another day.
  final int? daysLeft;
}

/// Since the last statement: [from] its day, until [closesOn], the day of the next one.
typedef OpenPeriod = ({String from, String closesOn, Money spent, Money? cashback});

/// One credit card: an account with what the bank agreed on, and what follows from it.
class CreditCard {
  const CreditCard({
    required this.id,
    required this.name,
    required this.currency,
    required this.used,
    required this.kept,
    this.institution,
    this.lastFour,
    this.isPrivate = false,
    this.isArchived = false,
    this.settings,
    this.available,
    this.toPay,
    this.overdue,
    this.period,
    this.canUpdate = false,
    this.canPay = false,
    this.canBuy = false,
    this.canRecordFee = false,
  });

  factory CreditCard.fromJson(Json json) {
    final account = asJson(json['account']);
    final period = asJson(json['open_period']);
    final can = asJson(json['can']);
    return CreditCard(
      id: asString(account['id']),
      name: asString(account['name']),
      institution: asStringOrNull(account['institution']),
      lastFour: asStringOrNull(account['last_four']),
      currency: asString(account['currency']),
      isPrivate: account['visibility'] == 'private',
      isArchived: asBool(account['is_archived']),
      settings: CardSettings.fromJson(json['settings']),
      used: Money.fromJson(asJson(json['used'])),
      kept: Money.fromJson(asJson(json['kept'])),
      available: _moneyOrNull(json['available']),
      toPay: CardToPay.fromJson(json['to_pay']),
      overdue: _moneyOrNull(json['overdue']),
      period: period.isEmpty
          ? null
          : (
              from: asString(period['from']),
              closesOn: asString(period['closes_on']),
              spent: Money.fromJson(asJson(period['spent'])),
              cashback: _moneyOrNull(period['estimated_cashback']),
            ),
      canUpdate: asBool(can['update']),
      canPay: asBool(can['pay']),
      canBuy: asBool(can['buy']),
      canRecordFee: asBool(can['record_fee']),
    );
  }

  /// What the phone may keep of it: nothing to do, and no days that are counted from the day it was asked for.
  static Json forPhone(Json json) => {
    ...json,
    'to_pay': json['to_pay'] is Json ? ({...json['to_pay'] as Json}..remove('days_left')) : null,
  }..remove('can');

  /// That of its account.
  final String id;
  final String name;
  final String? institution;
  final String? lastFour;
  final String currency;
  final bool isPrivate;
  final bool isArchived;

  /// Null until somebody adds them. Nothing else is known then but what is [used].
  final CardSettings? settings;

  /// What the card owes now.
  final Money used;

  /// Instalments that are still to come: the bank keeps them from the limit.
  final Money kept;

  /// Below zero when the limit is passed.
  final Money? available;
  final CardToPay? toPay;

  /// The part of [toPay] that is late.
  final Money? overdue;
  final OpenPeriod? period;

  /// The settings and the rewards.
  final bool canUpdate;
  final bool canPay;
  final bool canBuy;
  final bool canRecordFee;

  /// An archived card has to be restored first.
  bool get takesSettings => canUpdate && !isArchived;
}

/// How much of the limit of [card] is used and how much the bank keeps, in whole percent of a bar.
({int used, int kept}) limitParts(CreditCard card) {
  final limit = card.settings?.limit.amount ?? 0;
  final used = percentOf(card.used.amount, limit);
  return (used: used, kept: min(100 - used, percentOf(card.kept.amount, limit)));
}

/// What became of a statement. Its [name] is the API's value.
enum StatementStatus {
  open,
  partial,
  paid,
  overdue;

  static StatementStatus parse(Object? value) => values.asNameMap()[value] ?? open;
}

class CardStatement {
  const CardStatement({
    required this.id,
    required this.endsOn,
    required this.dueOn,
    required this.balance,
    required this.left,
    required this.status,
    this.paidOn,
  });

  factory CardStatement.fromJson(Json json) => CardStatement(
    id: asString(json['id']),
    endsOn: asString(json['period_end_on']),
    dueOn: asString(json['due_on']),
    balance: Money.fromJson(asJson(json['balance'])),
    left: Money.fromJson(asJson(json['left'])),
    status: StatementStatus.parse(json['status']),
    paidOn: asStringOrNull(json['paid_on']),
  );

  final String id;

  /// The statement day.
  final String endsOn;
  final String dueOn;

  /// Below zero when more was paid than it owed.
  final Money balance;
  final Money left;
  final StatementStatus status;
  final String? paidOn;
}

/// What the bank may have taken. Its [api] is the API's value.
enum SuggestionKind {
  lateFee('late_fee'),
  interest('interest'),
  annualFee('annual_fee');

  const SuggestionKind(this.api);

  final String api;
}

/// What the bank has probably added to a card. Nothing is recorded until somebody says so.
class CardSuggestion {
  const CardSuggestion({required this.kind, required this.statementId, required this.amount});

  /// Null for a kind of a later version of the API: the app has no words for it.
  static CardSuggestion? fromJson(Json json) {
    final kind = SuggestionKind.values.where((kind) => kind.api == json['kind']).firstOrNull;
    return kind == null
        ? null
        : CardSuggestion(
            kind: kind,
            statementId: asStringOrNull(json['statement_id']),
            amount: Money.fromJson(asJson(json['amount'])),
          );
  }

  final SuggestionKind kind;

  /// Null for the yearly fee.
  final String? statementId;
  final Money amount;

  /// What it is about, for remembering a no: a yearly fee has no statement, but a year.
  String about(String today) => '${kind.api}:${statementId ?? today.substring(0, 4)}';
}

/// What a card gave back, as somebody wrote it down.
class CardReward {
  const CardReward({required this.id, required this.isPoints, required this.value, required this.day, this.note});

  factory CardReward.fromJson(Json json) => CardReward(
    id: asString(json['id']),
    isPoints: json['kind'] == RewardType.points.name,
    value: asInt(json['value']),
    day: asString(json['earned_on']),
    note: asStringOrNull(json['note']),
  );

  final String id;
  final bool isPoints;

  /// A number of points, or minor units of the currency of the card.
  final int value;
  final String day;
  final String? note;
}
