import '../../../core/api/json.dart';
import '../../../core/money/money.dart';
import '../../currency/currency_feature.dart' show typedDecimal;

/// What kind of thing it is. Its [name] is the API's value.
enum CostCenterType {
  vehicle,
  property,
  equipment,
  general;

  static CostCenterType parse(Object? value) => values.asNameMap()[value] ?? general;
}

/// The last reading of an odometer.
typedef Odometer = ({int value, String day});

/// A car, a home or another thing that costs money to run.
class CostCenter {
  const CostCenter({
    required this.id,
    required this.type,
    required this.name,
    this.plate,
    this.model,
    this.odometer,
    this.isArchived = false,
    this.canUpdate = false,
    this.canDelete = false,
  });

  factory CostCenter.fromJson(Json json) {
    final can = asJson(json['can']);
    final odometer = asJson(json['odometer']);
    return CostCenter(
      id: asString(json['id']),
      type: CostCenterType.parse(json['type']),
      name: asString(json['name']),
      plate: asStringOrNull(json['plate']),
      model: asStringOrNull(json['model']),
      odometer: odometer['value'] is int
          ? (value: asInt(odometer['value']), day: asString(odometer['logged_on']))
          : null,
      isArchived: asBool(json['is_archived']),
      canUpdate: asBool(can['update']),
      canDelete: asBool(can['delete']),
    );
  }

  final String id;
  final CostCenterType type;
  final String name;
  final String? plate;
  final String? model;
  final Odometer? odometer;
  final bool isArchived;
  final bool canUpdate;
  final bool canDelete;

  /// `Hyundai Elantra 2020 · ABC 123`
  String get about => [model, plate].nonNulls.where((part) => part.isNotEmpty).join(' · ');
}

/// What was paid with a log: the part of an expense that is for this one.
class LogExpense {
  const LogExpense({required this.transactionId, required this.amount, required this.total, this.isPending = false});

  static LogExpense? fromJson(Object? value) {
    final json = asJson(value);
    if (json.isEmpty) return null;
    return LogExpense(
      transactionId: asString(json['transaction_id']),
      amount: Money.fromJson(asJson(json['amount'])),
      total: Money.fromJson(asJson(json['total'])),
      isPending: json['status'] == 'pending',
    );
  }

  final String transactionId;
  final Money amount;
  final Money total;

  /// It waits for an approval, and does not count yet.
  final bool isPending;

  /// The rest of it was for something else.
  bool get isPart => amount != total;
}

/// Fuel, the odometer or both, on one day.
class AssetLog {
  const AssetLog({
    required this.id,
    required this.day,
    this.odometer,
    this.litres,
    this.isFull = false,
    this.note,
    this.expense,
    this.canUpdate = false,
    this.canDelete = false,
    this.canCancelExpense = false,
  });

  factory AssetLog.fromJson(Json json) {
    final can = asJson(json['can']);
    return AssetLog(
      id: asString(json['id']),
      day: asString(json['logged_on']),
      odometer: asIntOrNull(json['odometer']),
      litres: switch (asStringOrNull(json['fuel_liters'])) {
        final litres? => plainDecimal(litres),
        null => null,
      },
      isFull: asBool(json['is_full_tank']),
      note: asStringOrNull(json['note']),
      expense: LogExpense.fromJson(json['expense']),
      canUpdate: asBool(can['update']),
      canDelete: asBool(can['delete']),
      canCancelExpense: asBool(can['cancel_transaction']),
    );
  }

  final String id;
  final String day;
  final int? odometer;

  /// Without zeros at the end: `41.5`.
  final String? litres;
  final bool isFull;
  final String? note;

  /// Null also when it was cancelled or the member may not see it. The API does not say which.
  final LogExpense? expense;
  final bool canUpdate;
  final bool canDelete;

  /// The expense can be cancelled with it.
  final bool canCancelExpense;
}

enum ReminderState {
  coming,
  due,
  late,
  snoozed,
  done;

  static ReminderState parse(Object? value) => values.asNameMap()[value] ?? coming;
}

/// Something to remember: on a day, at an odometer, or whichever of both comes first.
class AssetReminder {
  const AssetReminder({
    required this.id,
    required this.assetId,
    required this.assetName,
    required this.title,
    required this.state,
    this.dueOn,
    this.daysLeft,
    this.dueOdometer,
    this.distanceLeft,
    this.repeatMonths,
    this.repeatDistance,
    this.amount,
    this.paidBy,
    this.lastDoneOn,
    this.lastDoneOdometer,
    this.snoozedUntil,
    this.canUpdate = false,
    this.canDelete = false,
    this.canComplete = false,
  });

  factory AssetReminder.fromJson(Json json) {
    final asset = asJson(json['cost_center']);
    final planned = asJson(json['scheduled_item']);
    final can = asJson(json['can']);
    return AssetReminder(
      id: asString(json['id']),
      assetId: asString(asset['id']),
      assetName: asString(asset['name']),
      title: asString(json['title']),
      state: ReminderState.parse(json['state']),
      dueOn: asStringOrNull(json['due_on']),
      daysLeft: asIntOrNull(json['days_left']),
      dueOdometer: asIntOrNull(json['due_odometer']),
      distanceLeft: asIntOrNull(json['distance_left']),
      repeatMonths: asIntOrNull(json['repeat_months']),
      repeatDistance: asIntOrNull(json['repeat_distance']),
      amount: _moneyOrNull(json['amount']),
      paidBy: planned.isEmpty ? null : (id: asString(planned['id']), title: asString(planned['title'])),
      lastDoneOn: asStringOrNull(json['last_done_on']),
      lastDoneOdometer: asIntOrNull(json['last_done_odometer']),
      snoozedUntil: asStringOrNull(json['snoozed_until']),
      canUpdate: asBool(can['update']),
      canDelete: asBool(can['delete']),
      canComplete: asBool(can['complete']),
    );
  }

  final String id;
  final String assetId;
  final String assetName;
  final String title;
  final ReminderState state;
  final String? dueOn;

  /// Below zero when it is late.
  final int? daysLeft;
  final int? dueOdometer;
  final int? distanceLeft;
  final int? repeatMonths;
  final int? repeatDistance;

  /// What it may cost. Nothing is recorded with it.
  final Money? amount;

  /// The payment that comes by itself for it.
  final ({String id, String title})? paidBy;
  final String? lastDoneOn;
  final int? lastDoneOdometer;
  final String? snoozedUntil;
  final bool canUpdate;
  final bool canDelete;
  final bool canComplete;

  bool get isDone => state == ReminderState.done;

  /// How long before its day something is marked.
  static const _soonDays = 32;

  /// The API compares a distance with a day as if so much were driven a day.
  static const _kmPerDay = 40;

  /// What comes first, its day or its distance. Null when neither says how far off it is.
  ({bool isDistance, int left, bool isSoon})? get nearer {
    final (days, distance) = (daysLeft, distanceLeft);
    if (distance != null && (days == null || distance < days * _kmPerDay)) {
      return (isDistance: true, left: distance, isSoon: distance <= _soonDays * _kmPerDay);
    }
    return days == null ? null : (isDistance: false, left: days, isSoon: days <= _soonDays);
  }

  /// It should be looked at now.
  bool get isMarked => switch (state) {
    ReminderState.due || ReminderState.late => true,
    ReminderState.coming => nearer?.isSoon ?? false,
    _ => false,
  };
}

/// Why there is no figure for the fuel. [api] is the API's value.
enum FuelGap {
  tooFewFullTanks('too_few_full_tanks'),
  noDistance('no_distance'),
  noFuelMoney('no_fuel_money');

  const FuelGap(this.api);

  final String api;

  static FuelGap? parse(Object? value) => values.where((one) => one.api == value).firstOrNull;
}

/// The costs of a year so far.
class AssetCosts {
  const AssetCosts({
    required this.from,
    required this.to,
    required this.cost,
    required this.categories,
    this.perMonth,
    this.litresPer100,
    this.litresGap,
    this.perKm,
    this.perKmGap,
  });

  factory AssetCosts.fromJson(Json json) {
    final period = asJson(json['period']);
    final fuel = asJson(json['fuel']);
    return AssetCosts(
      from: asString(period['from']),
      to: asString(period['to']),
      cost: Money.fromJson(asJson(json['cost'])),
      perMonth: _moneyOrNull(json['average_per_month']),
      categories: [
        for (final line in asJsonList(json['categories']))
          (
            id: asStringOrNull(asJson(line['category'])['id']),
            name: asStringOrNull(asJson(line['category'])['name']),
            amount: Money.fromJson(asJson(line['amount'])),
          ),
      ],
      litresPer100: asStringOrNull(fuel['per_100_km']),
      litresGap: FuelGap.parse(fuel['per_100_km_missing']),
      perKm: _moneyOrNull(fuel['cost_per_km']),
      perKmGap: FuelGap.parse(fuel['cost_per_km_missing']),
    );
  }

  /// The first and the last day it is about.
  final String from;
  final String to;
  final Money cost;

  /// Over whole months. Null while there is none.
  final Money? perMonth;

  /// Where it went, the largest first. Without an id it is what has no category.
  final List<({String? id, String? name, Money amount})> categories;
  final String? litresPer100;
  final FuelGap? litresGap;
  final Money? perKm;
  final FuelGap? perKmGap;
}

/// Everything the page of one of them shows.
class AssetPage {
  const AssetPage({required this.one, required this.reminders, required this.fuel, this.costs});

  /// The shape of a `CostCenterSummary`. Without its `cost` the member may not see what was spent.
  factory AssetPage.fromJson(Json json) => AssetPage(
    one: CostCenter.fromJson(asJson(json['cost_center'])),
    reminders: [
      for (final reminder in asJsonList(json['reminders']).map(AssetReminder.fromJson))
        if (!reminder.isDone) reminder,
    ],
    fuel: [...asJsonList(json['fuel_logs']).map(AssetLog.fromJson).where((log) => log.litres != null).take(_fuelShown)],
    costs: json['cost'] is Json ? AssetCosts.fromJson(json) : null,
  );

  static const _fuelShown = 5;

  final CostCenter one;

  /// What is not done, the nearest first.
  final List<AssetReminder> reminders;

  /// The last ones with fuel.
  final List<AssetLog> fuel;
  final AssetCosts? costs;

  /// Fuel and distance are for cars. Anything else shows them only when somebody wrote some down for it.
  bool get hasFuel => one.type == CostCenterType.vehicle || one.odometer != null || fuel.isNotEmpty;

  AssetPage withOne(CostCenter one) => AssetPage(one: one, reminders: reminders, fuel: fuel, costs: costs);
}

/// What the home widget shows: the nearest few, and how many there are.
typedef AssetReminders = ({List<AssetReminder> nearest, int count});

AssetReminders readReminders(Json json) =>
    (nearest: asJsonList(json['reminders']).map(AssetReminder.fromJson).toList(), count: asInt(json['count']));

Money? _moneyOrNull(Object? value) => value is Json ? Money.fromJson(value) : null;

// ---------------------------------------------------------------------------------------------------------------
// What is typed

/// The limits of the contract.
const maxOdometer = 9999999;
const maxRepeatDistance = 1000000;

/// `41.50` as `41.5`.
String plainDecimal(String decimal) => decimal.contains('.') ? decimal.replaceFirst(RegExp(r'\.?0+$'), '') : decimal;

/// Litres as the API takes them, above zero and with at most two decimals. Null when what is typed is none.
String? readLitres(String text) {
  final number = typedDecimal(text);
  if (number == null || number.isZero) return null;
  final [whole, ...fraction] = plainDecimal('$number').split('.');
  return whole.length > 6 || fraction.join().length > 2 ? null : [whole, ...fraction].join('.');
}

/// Whole kilometres between [least] and [most], or null.
int? readKilometres(String text, {int least = 0, int most = maxOdometer}) {
  final value = int.tryParse(switch (typedDecimal(text)) {
    final number? => plainDecimal('$number'),
    null => '',
  });
  return value == null || value < least || value > most ? null : value;
}
