import 'dart:math' as math;

import '../../../core/api/json.dart';
import '../../../core/money/money.dart';
import '../../holdings/holdings_feature.dart' show Metal;
import '../../transactions/transactions_feature.dart' show Named;

// The shapes of packages/contracts/openapi/zakat.yaml. All of it is an estimate.

enum ZakatCalendar {
  hijri,
  gregorian;

  static ZakatCalendar parse(Object? value) => values.asNameMap()[value] ?? hijri;

  /// What is due of what counts, in percent. A gregorian year is some days longer.
  String get rate => this == hijri ? '2.5' : '2.577';
}

/// What the least amount for zakat is the price of.
enum NisabBasis {
  gold(Metal.gold, 21),
  silver(Metal.silver, 24);

  const NisabBasis(this.metal, this.karat);

  final Metal metal;
  final int karat;

  static NisabBasis parse(Object? value) => values.asNameMap()[value] ?? gold;
}

/// A day of the calendar of Umm al-Qura, as the API says it. The phone works none out.
typedef HijriDay = ({int year, int month, int day});

HijriDay? _hijri(Object? value) =>
    value is Json ? (year: asInt(value['year']), month: asInt(value['month']), day: asInt(value['day'])) : null;

Money? _moneyOrNull(Object? json) => json is Json ? Money.fromJson(json) : null;
String? _dayOrNull(Object? json) => json is String && json.isNotEmpty ? json : null;

/// A line of how it is worked out: what counts, or what is taken off.
class ZakatGroup {
  const ZakatGroup({required this.kind, required this.count, required this.amount, this.grams});

  factory ZakatGroup.fromJson(Json json) {
    final items = asJsonList(json['items']);
    return ZakatGroup(
      kind: asString(json['kind']),
      count: asInt(json['count']),
      amount: Money.fromJson(asJson(json['amount'])),
      grams: items.length == 1 ? _dayOrNull(items.single['grams']) : null,
    );
  }

  /// `accounts`, a type of holding, `receivables`; or what is taken off: `owed_accounts`, `payables`.
  final String kind;
  final int count;
  final Money amount;

  /// The weight of the gold, when there is one piece of it.
  final String? grams;
}

List<ZakatGroup> _groups(Object? json) => asJsonList(json).map(ZakatGroup.fromJson).toList();

class ZakatPayment {
  const ZakatPayment({
    required this.id,
    required this.amount,
    required this.day,
    required this.counts,
    this.transactionId,
  });

  factory ZakatPayment.fromJson(Json json) => ZakatPayment(
    id: asString(json['id']),
    amount: Money.fromJson(asJson(json['amount'])),
    day: asString(json['paid_on']),
    counts: asBool(json['counts']),
    transactionId: _dayOrNull(json['transaction_id']),
  );

  final String id;

  /// In the currency of the account.
  final Money amount;
  final String day;

  /// False while it waits for an approval.
  final bool counts;
  final String? transactionId;
}

/// The zakat of one year, kept: what it came to, and what was paid of it.
class ZakatCalculation {
  const ZakatCalculation({
    required this.id,
    required this.madeOn,
    required this.dueOn,
    required this.calendar,
    required this.dueOnHijri,
    required this.zakatable,
    required this.due,
    required this.paid,
    required this.waiting,
    required this.left,
    required this.isPaid,
    required this.counted,
    required this.deducted,
    required this.payments,
  });

  factory ZakatCalculation.fromJson(Json json) => ZakatCalculation(
    id: asString(json['id']),
    madeOn: asString(json['calculated_on']),
    dueOn: asString(json['due_on']),
    calendar: ZakatCalendar.parse(json['calendar']),
    dueOnHijri: _hijri(json['due_on_hijri']),
    zakatable: Money.fromJson(asJson(json['zakatable'])),
    due: Money.fromJson(asJson(json['due'])),
    paid: Money.fromJson(asJson(json['paid'])),
    waiting: Money.fromJson(asJson(json['waiting'])),
    left: Money.fromJson(asJson(json['left'])),
    isPaid: asBool(json['is_paid']),
    counted: _groups(json['counted']),
    deducted: _groups(json['deducted']),
    payments: asJsonList(json['payments']).map(ZakatPayment.fromJson).toList(),
  );

  final String id;
  final String madeOn;
  final String dueOn;
  final ZakatCalendar calendar;
  final HijriDay? dueOnHijri;
  final Money zakatable;
  final Money due;
  final Money paid;

  /// Payments that wait for an approval.
  final Money waiting;
  final Money left;
  final bool isPaid;
  final List<ZakatGroup> counted;
  final List<ZakatGroup> deducted;
  final List<ZakatPayment> payments;

  /// What can still be paid: without what waits for an approval.
  Money get open => Money(math.max(0, left.amount - waiting.amount), left.currency);

  /// What a year before is called.
  String get year => switch ((calendar, dueOnHijri)) {
    (ZakatCalendar.hijri, final hijri?) => '${hijri.year}',
    _ => dueOn.length < 4 ? dueOn : dueOn.substring(0, 4),
  };
}

/// What somebody's zakat would be today, and the one they pay now.
class ZakatEstimate {
  const ZakatEstimate({
    required this.hasProfile,
    required this.day,
    required this.counted,
    required this.deducted,
    required this.zakatable,
    required this.basis,
    required this.nisab,
    required this.isDue,
    required this.rate,
    required this.due,
    required this.calendar,
    required this.dueOn,
    required this.dueOnHijri,
    required this.calculation,
    required this.missingCurrencies,
    required this.withoutPrice,
  });

  factory ZakatEstimate.fromJson(Json json) {
    final nisab = json['nisab'];
    final calculation = json['calculation'];
    return ZakatEstimate(
      hasProfile: asBool(json['has_profile']),
      day: asString(json['calculated_on']),
      counted: _groups(json['counted']),
      deducted: _groups(json['deducted']),
      zakatable: Money.fromJson(asJson(json['zakatable'])),
      basis: nisab is Json ? NisabBasis.parse(nisab['basis']) : null,
      nisab: nisab is Json ? _moneyOrNull(nisab['amount']) : null,
      isDue: asBool(json['is_due']),
      rate: asString(json['rate_percent']),
      due: _moneyOrNull(json['due']),
      calendar: ZakatCalendar.parse(json['calendar']),
      dueOn: _dayOrNull(json['due_on']),
      dueOnHijri: _hijri(json['due_on_hijri']),
      calculation: calculation is Json ? ZakatCalculation.fromJson(calculation) : null,
      missingCurrencies: asStringList(json['missing_currencies']),
      withoutPrice: [
        for (final one in asJsonList(json['without_price'])) (id: asString(one['id']), name: asString(one['name'])),
      ],
    );
  }

  final bool hasProfile;

  /// Today of the workspace.
  final String day;
  final List<ZakatGroup> counted;
  final List<ZakatGroup> deducted;
  final Money zakatable;

  /// Both null while the price of the metal is not known.
  final NisabBasis? basis;
  final Money? nisab;
  final bool isDue;
  final String rate;

  /// Null while the least amount is not known.
  final Money? due;
  final ZakatCalendar calendar;

  /// Null until somebody said when their year began.
  final String? dueOn;
  final HijriDay? dueOnHijri;
  final ZakatCalculation? calculation;
  final List<String> missingCurrencies;
  final List<Named> withoutPrice;

  /// The zakat that is fixed: something was paid of it, so it moves with the prices no more. Null while it follows today,
  /// also when its figures were kept and nothing was paid yet: they are worked out again with the first payment.
  ZakatCalculation? get fixed {
    final now = calculation;
    if (now == null || now.due.amount <= 0 || now.payments.isEmpty) return null;
    // Without a day it is the latest one: what was paid in full is of the time before.
    return dueOn != null || now.open.amount > 0 || now.waiting.amount > 0 ? now : null;
  }

  /// Something has to be known before the API can keep the figures, and so before anything is paid.
  bool get isBlocked => fixed == null && (nisab == null || missingCurrencies.isNotEmpty || withoutPrice.isNotEmpty);

  /// What there is to pay now, or null when there is nothing.
  Money? get toPay {
    final amount = switch (fixed) {
      final fixed? => fixed.open,
      null => isBlocked || !isDue ? null : due,
    };
    return amount == null || amount.amount <= 0 ? null : amount;
  }

  /// The one that stands above, or one that was kept and nothing was paid of: neither is a year before.
  String? get notBefore => fixed?.id ?? ((calculation?.payments.isEmpty ?? false) ? calculation!.id : null);
}

/// Something that could count: an account, something owned, money owed to or by them, a loan or something paid in parts.
class ZakatChoice {
  const ZakatChoice({
    required this.type,
    required this.id,
    required this.name,
    required this.amount,
    required this.isDeducted,
    required this.counts,
    required this.byDefault,
  });

  factory ZakatChoice.fromJson(Json json) => ZakatChoice(
    type: asString(json['type']),
    id: asString(json['id']),
    name: asString(json['name']),
    amount: _moneyOrNull(json['amount']),
    isDeducted: asBool(json['is_deducted']),
    counts: asBool(json['counts']),
    byDefault: asBool(json['by_default']),
  );

  /// `account`, `holding`, `due` or `scheduled_item`, which is a loan or something paid in parts.
  final String type;
  final String id;
  final String name;

  /// Null while its worth is not known.
  final Money? amount;

  /// Taken off.
  final bool isDeducted;
  final bool counts;
  final bool byDefault;

  String get key => '$type-$id';
}

/// How somebody's zakat is worked out.
class ZakatProfile {
  const ZakatProfile({
    required this.isSaved,
    required this.basis,
    required this.calendar,
    required this.start,
    required this.startHijri,
    required this.choices,
  });

  factory ZakatProfile.fromJson(Json json) => ZakatProfile(
    isSaved: asBool(json['is_saved']),
    basis: NisabBasis.parse(json['nisab_basis']),
    calendar: ZakatCalendar.parse(json['calendar']),
    start: _dayOrNull(json['hawl_starts_on']),
    startHijri: _hijri(json['hawl_starts_on_hijri']),
    choices: asJsonList(json['choices']).map(ZakatChoice.fromJson).toList(),
  );

  /// False while it is only the usual.
  final bool isSaved;
  final NisabBasis basis;
  final ZakatCalendar calendar;

  /// The day their year began, and the same day in the other calendar.
  final String? start;
  final HijriDay? startHijri;
  final List<ZakatChoice> choices;

  /// What to send so that it is as [basis], [calendar], [start] and [counts] say. Empty when it is already. All choices
  /// are sent together, those that are not the usual, so an untouched list stays as it is.
  Json changesTo({
    required NisabBasis basis,
    required ZakatCalendar calendar,
    required String? start,
    required Map<String, bool> counts,
  }) => {
    // The first time all of it is said: these are the choices from now on.
    if (basis != this.basis || !isSaved) 'nisab_basis': basis.name,
    if (calendar != this.calendar || !isSaved) 'calendar': calendar.name,
    if (start != this.start) 'hawl_starts_on': start,
    if (choices.any((choice) => counts[choice.key] != choice.counts))
      'choices': [
        for (final choice in choices)
          if (counts[choice.key] != choice.byDefault)
            {'type': choice.type, 'id': choice.id, 'counts': counts[choice.key]},
      ],
  };
}
