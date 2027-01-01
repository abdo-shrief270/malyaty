import '../../../core/api/json.dart';
import '../../../core/money/money.dart';
import '../../transactions/transactions_feature.dart' show Named;

/// What kind of thing is owned. Its [name] is the API's value.
enum HoldingType {
  certificate,
  deposit,
  gold,
  vehicle,
  property,
  equipment,
  other;

  static HoldingType parse(Object? value) => values.asNameMap()[value] ?? other;

  /// Money that was put somewhere until a day.
  bool get isSavings => this == certificate || this == deposit;
}

/// The choices of the form for something new. Two of them stand for two types each, the first of which they start with.
enum HoldingGroup {
  gold([HoldingType.gold]),
  savings([HoldingType.certificate, HoldingType.deposit]),
  vehicle([HoldingType.vehicle]),
  property([HoldingType.property]),
  rest([HoldingType.other, HoldingType.equipment]);

  const HoldingGroup(this.types);

  final List<HoldingType> types;

  static HoldingGroup of(HoldingType type) => values.firstWhere((group) => group.types.contains(type));
}

/// Where the worth of something comes from.
enum WorthBasis { estimate, purchase, price }

/// How often a certificate or a deposit pays. [api] is the API's value.
enum PayoutFrequency {
  monthly('monthly'),
  quarterly('quarterly'),
  yearly('yearly'),
  atEnd('at_end');

  const PayoutFrequency(this.api);

  final String api;

  static PayoutFrequency? parse(Object? value) => values.where((one) => one.api == value).firstOrNull;
}

/// Whether the payouts stand among what is to come, and why not. [api] is the API's value.
enum PayoutStatus {
  planned('planned'),
  notPlanned('not_planned'),
  incomplete('incomplete'),
  moduleOff('module_off'),
  ended('ended');

  const PayoutStatus(this.api);

  final String api;

  static PayoutStatus parse(Object? value) =>
      values.firstWhere((one) => one.api == value, orElse: () => PayoutStatus.notPlanned);
}

Money? _moneyOrNull(Object? json) => json is Json ? Money.fromJson(json) : null;

Named? _named(Object? value) {
  final json = asJson(value);
  return json.isEmpty ? null : (id: asString(json['id']), name: asString(json['name']));
}

List<Named> _names(Object? value) => [for (final json in asJsonList(value)) ?_named(json)];

/// What something is worth, and why.
class HoldingWorth {
  const HoldingWorth({this.amount, this.base, required this.basis, this.day, this.perGram});

  factory HoldingWorth.fromJson(Json json) => HoldingWorth(
    amount: _moneyOrNull(json['amount']),
    base: _moneyOrNull(json['base']),
    basis: WorthBasis.values.asNameMap()[json['basis']] ?? WorthBasis.estimate,
    day: asStringOrNull(json['on']),
    perGram: _moneyOrNull(json['price_per_gram']),
  );

  /// Null for gold while no price is known.
  final Money? amount;

  /// In the currency of the workspace. Null while there is no rate.
  final Money? base;
  final WorthBasis basis;

  /// The day of the estimate or of the price.
  final String? day;
  final Money? perGram;
}

/// What a certificate or a deposit pays.
class HoldingPayout {
  const HoldingPayout({
    required this.frequency,
    this.amount,
    this.isTyped = false,
    this.nextDay,
    this.account,
    required this.status,
    this.scheduledId,
  });

  static HoldingPayout? fromJson(Object? value) {
    final json = asJson(value);
    final frequency = PayoutFrequency.parse(json['frequency']);
    return frequency == null
        ? null
        : HoldingPayout(
            frequency: frequency,
            amount: _moneyOrNull(json['amount']),
            isTyped: asBool(json['is_typed']),
            nextDay: asStringOrNull(json['next_on']),
            account: _named(json['account']),
            status: PayoutStatus.parse(json['status']),
            scheduledId: asStringOrNull(json['scheduled_item_id']),
          );
  }

  final PayoutFrequency frequency;

  /// Each time. Null while it cannot be worked out.
  final Money? amount;

  /// Whether somebody typed [amount]. Otherwise it follows from the yearly rate.
  final bool isTyped;
  final String? nextDay;
  final Named? account;
  final PayoutStatus status;
  final String? scheduledId;
}

/// Something that is owned (`Holding` in packages/contracts/openapi/holdings.yaml).
class Holding {
  const Holding({
    required this.id,
    required this.type,
    required this.name,
    required this.currency,
    required this.worth,
    this.isPrivate = false,
    this.grams,
    this.karat,
    this.paid,
    this.since,
    this.rate,
    this.until,
    this.payout,
    this.isZakatable = false,
    this.isArchived = false,
    this.endedOn,
    this.canUpdate = false,
    this.canDelete = false,
    this.canHide = false,
  });

  factory Holding.fromJson(Json json) {
    final can = asJson(json['can']);
    return Holding(
      id: asString(json['id']),
      type: HoldingType.parse(json['type']),
      name: asString(json['name']),
      currency: asString(json['currency']),
      worth: HoldingWorth.fromJson(asJson(json['worth'])),
      isPrivate: json['visibility'] == 'private',
      grams: asStringOrNull(json['grams']),
      karat: asIntOrNull(json['karat']),
      paid: _moneyOrNull(json['purchase_amount']),
      since: asStringOrNull(json['purchased_on']),
      rate: asStringOrNull(json['return_rate']),
      until: asStringOrNull(json['matures_on']),
      payout: HoldingPayout.fromJson(json['payout']),
      isZakatable: asBool(json['is_zakatable']),
      isArchived: asBool(json['is_archived']),
      endedOn: asStringOrNull(json['ended_on']),
      canUpdate: asBool(can['update']),
      canDelete: asBool(can['delete']),
      canHide: asBool(can['change_visibility']),
    );
  }

  final String id;
  final HoldingType type;
  final String name;
  final String currency;
  final HoldingWorth worth;
  final bool isPrivate;

  /// Of gold, as the API writes it: `12.5`.
  final String? grams;
  final int? karat;

  /// What was paid for it, or put in.
  final Money? paid;

  /// The day it was bought or began.
  final String? since;

  /// A year, in percent: `18`.
  final String? rate;

  /// The last day of a certificate or a deposit.
  final String? until;
  final HoldingPayout? payout;
  final bool isZakatable;

  /// Sold, or it came to its end.
  final bool isArchived;
  final String? endedOn;
  final bool canUpdate;
  final bool canDelete;

  /// Whether the member may say who sees it.
  final bool canHide;

  /// Whether its last day is before [today] and nobody said yet what became of it.
  bool isOver(String today) => !isArchived && until != null && until!.compareTo(today) < 0;
}

/// What something was worth on a day, as it was typed.
class HoldingValuation {
  const HoldingValuation({required this.id, required this.amount, required this.day});

  factory HoldingValuation.fromJson(Json json) => HoldingValuation(
    id: asString(json['id']),
    amount: Money.fromJson(asJson(json['amount'])),
    day: asString(json['valued_on']),
  );

  final String id;
  final Money amount;
  final String day;
}

/// The metals with a price. Its [name] is the API's value.
enum Metal { gold, silver }

/// The karats of gold that have a price.
const goldKarats = [18, 21, 22, 24];

/// Silver has a price for the pure metal only.
const silverKarat = 24;

/// What a gram costs (`MetalPrice`).
class MetalPrice {
  const MetalPrice({required this.metal, required this.karat, this.perGram, this.day, this.isOwn = false});

  factory MetalPrice.fromJson(Json json) => MetalPrice(
    metal: json['metal'] == 'silver' ? Metal.silver : Metal.gold,
    karat: asInt(json['karat']),
    perGram: _moneyOrNull(json['price_per_gram']),
    day: asStringOrNull(json['price_on']),
    isOwn: json['source'] == 'own',
  );

  final Metal metal;
  final int karat;

  /// In the currency of the workspace. Null while none is known.
  final Money? perGram;
  final String? day;

  /// Typed in this workspace. Otherwise it is the world price.
  final bool isOwn;
}

/// A line of what is owned: one thing, all the accounts, or several things of one type.
class OwnedLine {
  const OwnedLine({required this.kind, required this.count, required this.amount, this.holding});

  factory OwnedLine.fromJson(Json json) => OwnedLine(
    kind: asString(json['kind']),
    count: asInt(json['count']),
    amount: Money.fromJson(asJson(json['amount'])),
    holding: json['holding'] is Json ? Holding.fromJson(asJson(json['holding'])) : null,
  );

  /// `accounts`, or the name of a [HoldingType].
  final String kind;
  final int count;
  final Money amount;
  final Holding? holding;

  bool get isAccounts => kind == 'accounts';
}

/// A line of what is owed.
class OwedLine {
  const OwedLine({
    required this.kind,
    this.id,
    this.name,
    this.person,
    this.isCard = false,
    this.day,
    this.paymentsLeft,
    this.count = 1,
    required this.amount,
  });

  factory OwedLine.fromJson(Json json) => OwedLine(
    kind: asString(json['kind']),
    id: asStringOrNull(json['id']),
    name: asStringOrNull(json['name']),
    person: asStringOrNull(json['person']),
    isCard: json['account_type'] == 'credit_card',
    day: asStringOrNull(json['due_on']),
    paymentsLeft: asIntOrNull(json['payments_left']),
    count: asInt(json['count'], 1),
    amount: Money.fromJson(asJson(json['amount'])),
  );

  /// `account`, `due`, `scheduled`, or `more`: the smaller dues together.
  final String kind;
  final String? id;
  final String? name;
  final String? person;
  final bool isCard;
  final String? day;
  final int? paymentsLeft;
  final int count;
  final Money amount;
}

/// All that is owned less what is owed (`NetWorth`). [NetWorth.fromJson] reads the data of the home widget too, which has
/// no lines.
class NetWorth {
  const NetWorth({
    this.day,
    required this.net,
    required this.assets,
    required this.liabilities,
    this.change,
    this.owns = const [],
    this.owes = const [],
    this.missingCurrencies = const [],
    this.withoutPrice = const [],
    this.leavesOut = const [],
    this.points = const [],
  });

  factory NetWorth.fromJson(Json json) => NetWorth(
    day: asStringOrNull(json['on']),
    net: Money.fromJson(asJson(json['net'])),
    assets: Money.fromJson(asJson(json['assets'])),
    liabilities: Money.fromJson(asJson(json['liabilities'])),
    change: _moneyOrNull(asJson(json['change'])['amount']),
    owns: asJsonList(json['owns']).map(OwnedLine.fromJson).toList(),
    owes: asJsonList(json['owes']).map(OwedLine.fromJson).toList(),
    missingCurrencies: asStringList(json['missing_currencies']),
    withoutPrice: _names(json['without_price']),
    leavesOut: asStringList(json['leaves_out']),
    points: asJsonList(json['points']).map(NetWorthPoint.fromJson).toList(),
  );

  /// Today in the workspace.
  final String? day;
  final Money net;
  final Money assets;

  /// Above zero.
  final Money liabilities;

  /// Against the same day a year ago. Null when there is nothing to compare with.
  final Money? change;
  final List<OwnedLine> owns;
  final List<OwedLine> owes;

  /// Nothing in them is counted: there is no rate.
  final List<String> missingCurrencies;

  /// Gold that is not counted: there is no price.
  final List<Named> withoutPrice;

  /// What the role of the member does not show: `accounts`, `dues`, `scheduled`.
  final List<String> leavesOut;
  final List<NetWorthPoint> points;

  /// Nothing was added, and nothing is missing.
  bool get isNothing => owns.isEmpty && owes.isEmpty && withoutPrice.isEmpty && missingCurrencies.isEmpty;
}

/// The net worth on a day.
class NetWorthPoint {
  const NetWorthPoint({required this.day, required this.net, required this.assets, required this.liabilities});

  factory NetWorthPoint.fromJson(Json json) => NetWorthPoint(
    day: asString(json['on']),
    net: Money.fromJson(asJson(json['net'])),
    assets: Money.fromJson(asJson(json['assets'])),
    liabilities: Money.fromJson(asJson(json['liabilities'])),
  );

  final String day;
  final Money net;
  final Money assets;
  final Money liabilities;
}

/// The net worth month by month, the earliest first. The last point is today.
class NetWorthHistory {
  const NetWorthHistory({required this.points, this.missingCurrencies = const [], this.withoutPrice = const []});

  factory NetWorthHistory.fromJson(Json json) {
    final meta = asJson(json['meta']);
    return NetWorthHistory(
      points: asJsonList(json['data']).map(NetWorthPoint.fromJson).toList(),
      missingCurrencies: asStringList(meta['missing_currencies']),
      withoutPrice: _names(meta['without_price']),
    );
  }

  final List<NetWorthPoint> points;
  final List<String> missingCurrencies;
  final List<Named> withoutPrice;
}
