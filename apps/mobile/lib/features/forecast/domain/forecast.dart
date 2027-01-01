import '../../../core/api/json.dart';
import '../../../core/money/money.dart';
import 'days.dart';

// The shapes of packages/contracts/openapi/forecast.yaml. What the API may still add (a group, a kind, a record) is kept as
// its word: the screens have a general name for it.

Money? _moneyOrNull(Object? value) => value is Json ? Money.fromJson(value) : null;

/// Something that comes in or goes out on a day: planned, or an entry of the calendar that [isDone] already.
class Movement {
  const Movement({
    required this.on,
    required this.plannedOn,
    required this.isIn,
    required this.amount,
    required this.kind,
    required this.recordType,
    required this.recordId,
    this.worth,
    this.title,
    this.contact,
    this.itemId,
    this.isEstimate = false,
    this.counts = true,
    this.isDone = false,
  });

  factory Movement.fromJson(Json json) {
    final record = asJson(json['record']);
    final on = asString(json['on']);
    return Movement(
      on: on,
      plannedOn: asString(json['planned_on'], on),
      isIn: json['direction'] == 'in',
      amount: Money.fromJson(asJson(json['amount'])),
      worth: _moneyOrNull(json['worth']),
      kind: asString(json['kind']),
      title: asStringOrNull(json['title']),
      contact: asStringOrNull(asJson(json['contact'])['name']),
      recordType: asString(record['type']),
      recordId: asString(record['id']),
      itemId: asStringOrNull(json['scheduled_item_id']),
      isEstimate: asBool(json['is_estimate']),
      counts: asBool(json['counts']),
      isDone: asBool(json['is_done']),
    );
  }

  /// The day it counts on: today, for something that is late.
  final String on;
  final String plannedOn;
  final bool isIn;
  final Money amount;

  /// In the base currency. Null when there is no rate.
  final Money? worth;
  final String kind;
  final String? title;
  final String? contact;
  final String recordType;
  final String recordId;

  /// What repeats, when it comes from that.
  final String? itemId;
  final bool isEstimate;
  final bool counts;
  final bool isDone;

  bool get isLate => !isDone && plannedOn.compareTo(on) < 0;

  /// One in a list: a card has several statements.
  String get id => '$recordType $recordId $plannedOn';
}

List<Movement> _movements(Object? json) => [for (final one in asJsonList(json)) Movement.fromJson(one)];

/// Until when the money has to last. [title] is the income's, and null at the end of the month.
typedef Until = ({String on, bool isIncome, String? title});

/// `GET /safe-to-spend`.
class SafeToSpend {
  const SafeToSpend({
    required this.amount,
    required this.inAccounts,
    required this.goesOut,
    required this.groups,
    required this.until,
    required this.today,
    required this.waitingIncome,
    required this.missingCurrencies,
  });

  /// Throws a [FormatException] for something else.
  factory SafeToSpend.fromJson(Json json) {
    final until = asJson(json['until']);
    final on = asString(until['on']);
    if (DateTime.tryParse(on) == null) throw const FormatException();
    final isIncome = until['reason'] == 'income';
    final days = asInt(json['days']);
    return SafeToSpend(
      amount: Money.fromJson(asJson(json['amount'])),
      inAccounts: Money.fromJson(asJson(json['in_accounts'])),
      goesOut: Money.fromJson(asJson(json['goes_out'])),
      groups: [
        for (final group in asJsonList(json['groups']))
          (group: asString(group['group']), amount: Money.fromJson(asJson(group['amount']))),
      ],
      until: (on: on, isIncome: isIncome, title: asStringOrNull(until['title'])),
      // The day of the income is not one of the days; the last one of the month is.
      today: addDays(on, isIncome ? -days : 1 - days),
      waitingIncome: _movements(json['waiting_income']),
      missingCurrencies: asStringList(json['missing_currencies']),
    );
  }

  /// Below zero when it does not last.
  final Money amount;
  final Money inAccounts;
  final Money goesOut;
  final List<({String group, Money amount})> groups;
  final Until until;

  /// The day in the workspace that the answer is from. The API says how many days are left, and not this one.
  final String today;
  final List<Movement> waitingIncome;
  final List<String> missingCurrencies;

  bool get isShort => amount.amount < 0;
}

/// The day with the least money, and the income that comes after it.
class Lowest {
  const Lowest({required this.on, required this.balance, this.nextIncome});

  factory Lowest.fromJson(Json json) {
    final next = asJson(json['next_income']);
    return Lowest(
      on: asString(json['on']),
      balance: Money.fromJson(asJson(json['balance'])),
      nextIncome: next.isEmpty ? null : (on: asString(next['on']), title: asStringOrNull(next['title'])),
    );
  }

  final String on;
  final Money balance;
  final ({String on, String? title})? nextIncome;
}

typedef DayBalance = ({String on, Money balance});
typedef MonthRow = ({String month, Money moneyIn, Money moneyOut, Money balance});

/// `GET /forecast`.
class Forecast {
  const Forecast({
    required this.today,
    required this.inAccounts,
    required this.points,
    required this.lowest,
    required this.months,
    required this.missingCurrencies,
  });

  /// Throws a [FormatException] for something else.
  factory Forecast.fromJson(Json json) {
    final points = [
      for (final point in asJsonList(json['points']))
        (on: asString(point['on']), balance: Money.fromJson(asJson(point['balance']))),
    ];
    if (points.isEmpty) throw const FormatException();
    return Forecast(
      today: asString(json['from']),
      inAccounts: Money.fromJson(asJson(json['in_accounts'])),
      points: points,
      lowest: Lowest.fromJson(asJson(json['lowest'])),
      months: [
        for (final row in asJsonList(json['months']))
          (
            month: asString(row['month']),
            moneyIn: Money.fromJson(asJson(row['money_in'])),
            moneyOut: Money.fromJson(asJson(row['money_out'])),
            balance: Money.fromJson(asJson(row['balance'])),
          ),
      ],
      missingCurrencies: asStringList(json['missing_currencies']),
    );
  }

  final String today;
  final Money inAccounts;

  /// The balance at the end of each day, from today on.
  final List<DayBalance> points;
  final Lowest lowest;
  final List<MonthRow> months;
  final List<String> missingCurrencies;
}

/// `GET /forecast/settings`: what counts, for everybody in the workspace.
class ForecastSettings {
  const ForecastSettings({required this.isCardInFull, required this.withGoals, this.canUpdate = false});

  factory ForecastSettings.fromJson(Json json) {
    if (json.isEmpty) throw const FormatException();
    return ForecastSettings(
      isCardInFull: json['card_payment'] != 'minimum',
      withGoals: asBool(json['with_goals']),
      canUpdate: asBool(asJson(json['can'])['update']),
    );
  }

  final bool isCardInFull;
  final bool withGoals;
  final bool canUpdate;
}
