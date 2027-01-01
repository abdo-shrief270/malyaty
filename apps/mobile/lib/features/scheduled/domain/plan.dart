import '../../../core/api/json.dart';
import '../../../core/money/money.dart';
import '../../currency/currency_feature.dart' show typedDecimal;

// What is paid in parts: a loan, instalments and a gam'eya (`SchedulePlan` in packages/contracts/openapi/scheduled.yaml).

/// The most payments there can be, those of before included.
const maxPayments = 600;

/// What the interest of a loan is on: what is left of it, or all of it until the end. Its [name] is the API's value.
enum LoanMethod {
  reducing,
  flat;

  static LoanMethod parse(Object? value) => values.asNameMap()[value] ?? reducing;
}

Money? _moneyOrNull(Object? json) => json is Json ? Money.fromJson(json) : null;

/// [annualRate] is a percentage as the API writes it: `18.5`.
typedef LoanTerms = ({Money principal, String annualRate, LoanMethod method});

/// [turnOn] is null when the turn had come before the app was used.
typedef GameyaTerms = ({int turn, String? turnOn, Money payout});

/// What is paid in parts, and how far it is.
class ItemPlan {
  const ItemPlan({
    required this.count,
    required this.paid,
    required this.paidBefore,
    required this.total,
    required this.left,
    required this.isFixed,
    this.toSettle,
    this.loan,
    this.fee,
    this.gameya,
  });

  /// Null for what simply repeats.
  static ItemPlan? fromJson(Object? value) {
    final json = asJson(value);
    if (json.isEmpty) return null;
    final (loan, gameya) = (asJson(json['loan']), asJson(json['gameya']));
    return ItemPlan(
      count: asInt(json['count']),
      paid: asInt(json['paid']),
      paidBefore: asInt(json['paid_before']),
      total: Money.fromJson(asJson(json['total'])),
      left: Money.fromJson(asJson(json['left'])),
      toSettle: _moneyOrNull(json['to_settle']),
      isFixed: asBool(json['is_fixed']),
      loan: loan.isEmpty
          ? null
          : (
              principal: Money.fromJson(asJson(loan['principal'])),
              annualRate: asString(loan['annual_rate']),
              method: LoanMethod.parse(loan['method']),
            ),
      fee: _moneyOrNull(json['fee']),
      gameya: gameya.isEmpty
          ? null
          : (
              turn: asInt(gameya['turn']),
              turnOn: asStringOrNull(gameya['turn_on']),
              payout: Money.fromJson(asJson(gameya['payout'])),
            ),
    );
  }

  /// How many payments there are, and how many of them are paid. Both count [paidBefore].
  final int count;
  final int paid;
  final int paidBefore;

  /// All of it without interest and fee.
  final Money total;
  final Money left;

  /// What the rest costs today, with interest that is due and a fee that is still open. Null where it cannot be paid at
  /// once.
  final Money? toSettle;

  /// A payment is recorded, waits or was skipped: the terms cannot be others any more.
  final bool isFixed;
  final LoanTerms? loan;
  final Money? fee;
  final GameyaTerms? gameya;
}

/// One payment of a plan before it is saved.
typedef PlannedPayment = ({int number, String dueOn, bool isIncoming, Money amount, Money? principal, Money? interest});

/// Every payment of a plan before it is saved, as the API works them out.
class PlanPreview {
  const PlanPreview({
    required this.total,
    required this.extra,
    required this.payments,
    required this.count,
    this.payout,
    this.lastOn,
  });

  /// Null when [answer] is about something that simply repeats.
  static PlanPreview? fromJson(Json answer) {
    final json = asJson(answer['plan']);
    if (json.isEmpty) return null;
    return PlanPreview(
      total: Money.fromJson(asJson(json['total'])),
      extra: Money.fromJson(asJson(json['total_interest'])),
      payout: _moneyOrNull(json['payout']),
      count: asInt(answer['count']),
      lastOn: asStringOrNull(answer['last_on']),
      payments: [
        for (final one in asJsonList(json['payments']))
          (
            number: asInt(one['number']),
            dueOn: asString(one['due_on']),
            isIncoming: one['direction'] == 'inflow',
            amount: Money.fromJson(asJson(one['amount'])),
            principal: _moneyOrNull(one['principal']),
            interest: _moneyOrNull(one['interest']),
          ),
      ],
    );
  }

  /// Everything that is still to be paid, and the interest or the fee in it.
  final Money total;
  final Money extra;

  /// What somebody gets on their turn, while it is still to come.
  final Money? payout;

  /// The first ones by day, of [count].
  final List<PlannedPayment> payments;
  final int count;
  final String? lastOn;

  /// The same with a last payment that takes what the others leave over of [whole], for [payments] in all. The API knows
  /// only the regular payment while nothing is saved.
  PlanPreview ofWhole(int whole, int payments) {
    final each = evenPart(whole, payments);
    final rest = whole - each * payments;
    if (rest == 0) return this;
    Money more(Money money) => Money(money.amount + rest, money.currency);
    return PlanPreview(
      total: more(total),
      extra: extra,
      payout: payout,
      count: count,
      lastOn: lastOn,
      payments: [
        for (final one in this.payments)
          one.number == payments
              ? (
                  number: one.number,
                  dueOn: one.dueOn,
                  isIncoming: one.isIncoming,
                  amount: more(one.amount),
                  principal: one.principal == null ? null : more(one.principal!),
                  interest: one.interest,
                )
              : one,
      ],
    );
  }
}

/// One of the same [count] payments [whole] is divided into, in whole minor units as the API divides. The last one takes
/// the rest.
int evenPart(int whole, int count) => whole ~/ count;

/// A percentage as the API takes it (`18.5`), of what somebody typed. Null when it is none, or has more [decimals] or more
/// than three digits before them.
String? typedPercent(String text, {required int decimals}) {
  final typed = typedDecimal(text.replaceAll(RegExp('[%٪]'), ''));
  if (typed == null || typed.scale > decimals || '$typed'.split('.').first.length > 3) return null;
  return '$typed';
}

/// What is on a card already and can be paid in parts instead.
typedef CardPurchase = ({String id, String title, String day, Money amount});

/// What the form holds about something paid in parts, beside its name, its account, its days and the regular payment.
class PlanDraft {
  PlanDraft({
    this.isLent = false,
    this.principal,
    this.rate = '',
    this.method = LoanMethod.reducing,
    this.price,
    this.count,
    this.before,
    this.turn,
    this.fee,
    this.usesPurchase = false,
    this.purchase,
  });

  PlanDraft.of(ItemPlan plan, {required bool isIncoming})
    : this(
        isLent: plan.loan != null && isIncoming,
        principal: plan.loan?.principal,
        rate: plan.loan?.annualRate ?? '',
        method: plan.loan?.method ?? LoanMethod.reducing,
        count: plan.count,
        before: plan.paidBefore == 0 ? null : plan.paidBefore,
        turn: plan.gameya?.turn,
        fee: plan.fee,
      );

  /// Of a loan: borrowed money is paid back, lent money comes back.
  bool isLent;
  Money? principal;

  /// As it is typed.
  String rate;
  LoanMethod method;

  /// The whole price. It only helps to work out a payment: the API has no place for it.
  Money? price;

  /// These three are null while no whole number is typed.
  int? count;
  int? before;
  int? turn;
  Money? fee;

  /// What is on the card already is paid in parts from now on.
  bool usesPurchase;
  CardPurchase? purchase;

  String? get annualRate => typedPercent(rate, decimals: 4);

  /// How many payments are paid already: nobody has to write a 0.
  int get paidBefore => before ?? 0;

  PlanDraft copy() => PlanDraft(
    isLent: isLent,
    principal: principal,
    rate: rate,
    method: method,
    price: price,
    count: count,
    before: before,
    turn: turn,
    fee: fee,
    usesPurchase: usesPurchase,
    purchase: purchase,
  );

  /// As `ScheduledDraft.follow`.
  void follow(PlanDraft before, PlanDraft now) {
    if (isLent == before.isLent) isLent = now.isLent;
    if (principal == before.principal) principal = now.principal;
    if (rate == before.rate) rate = now.rate;
    if (method == before.method) method = now.method;
    if (count == before.count) count = now.count;
    if (paidBefore == before.paidBefore) this.before = now.before;
    if (turn == before.turn) turn = now.turn;
    if (fee == before.fee) fee = now.fee;
  }

  bool isLike(PlanDraft other) =>
      (isLent, principal, rate.trim(), method, price) ==
          (other.isLent, other.principal, other.rate.trim(), other.method, other.price) &&
      (count, paidBefore, turn, fee, usesPurchase, purchase?.id) ==
          (other.count, other.paidBefore, other.turn, other.fee, other.usesPurchase, other.purchase?.id);
}
