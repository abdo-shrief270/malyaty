import '../../../core/api/json.dart';
import 'decimal.dart';
import 'typed_number.dart';

enum RateSource {
  /// The workspace's own rate for the day.
  override,

  /// The daily feed.
  feed,

  /// A currency to itself.
  same,
}

/// One unit of [base] costs [number] of [quote]. For showing: an amount is converted by the API, which calculates with
/// all the digits.
class CurrencyRate {
  const CurrencyRate({
    required this.base,
    required this.quote,
    required this.number,
    required this.opposite,
    required this.rateOn,
    required this.source,
    this.provider,
    this.isRough = false,
  });

  /// Null when the number in [json] cannot be read or is zero: nothing is ever shown at a rate nobody knows.
  static CurrencyRate? fromJson(Json json) {
    final number = Decimal.tryParse(asString(json['rate']));
    final units = number?.inUnits(decimals);
    if (number == null || units == null || number.isZero) return null;
    final source = asString(json['source']) == 'override' ? RateSource.override : RateSource.feed;
    final calculated = source == RateSource.feed || asBool(json['derived']);
    return CurrencyRate(
      base: asString(json['base']),
      quote: asString(json['quote']),
      number: number,
      opposite: oppositeOf(number)!,
      rateOn: asString(json['rate_on']),
      source: source,
      provider: asStringOrNull(json['provider']),
      isRough: calculated && units < _roughBelow,
    );
  }

  /// A currency to itself is one, on any day.
  factory CurrencyRate.same(String code, String on) => CurrencyRate(
    base: code,
    quote: code,
    number: Decimal.one,
    opposite: Decimal.one,
    rateOn: on,
    source: RateSource.same,
  );

  /// What the API keeps of a rate.
  static const decimals = 8;
  static final largest = Decimal(BigInt.from(100000000), 0);

  /// A rate with fewer than five digits left after the rounding, such as 0.00000071.
  static final _roughBelow = BigInt.from(10000);
  static final _half = BigInt.two;

  final String base;
  final String quote;
  final Decimal number;

  /// One unit of [quote] in [base].
  final Decimal opposite;

  /// The day the rate is of, `YYYY-MM-DD`.
  final String rateOn;
  final RateSource source;

  /// Who published it, for a rate of the feed.
  final String? provider;

  /// So small that the eight decimals leave only a few digits of it: shown as "about".
  final bool isRough;

  bool isOlderThan(String day) => source != RateSource.same && rateOn.compareTo(day) < 0;

  /// The same rate, priced the other way round.
  CurrencyRate get flipped => CurrencyRate(
    base: quote,
    quote: base,
    number: opposite,
    opposite: number,
    rateOn: rateOn,
    source: source,
    provider: provider,
    isRough: isRough,
  );

  /// The way round people say it: the currency worth more comes first, so the number is one or more.
  CurrencyRate get asSaid => number.compareTo(Decimal.one) < 0 ? flipped : this;

  /// One unit of [from] in [to], both priced in the same third currency. Null when one of them is the workspace's own
  /// rate: that counts for its own pair only.
  static CurrencyRate? across(CurrencyRate from, CurrencyRate to) {
    if (from.source != RateSource.feed || to.source != RateSource.feed) return null;
    final (a, b) = (from.number.inUnits(decimals)!, to.number.inUnits(decimals)!);
    return CurrencyRate(
      base: from.base,
      quote: to.base,
      number: _roundest(a, b, roundedAbove: true),
      opposite: _roundest(b, a, roundedAbove: true),
      rateOn: from.isOlderThan(to.rateOn) ? from.rateOn : to.rateOn,
      source: RateSource.feed,
      provider: from.provider,
      isRough: from.isRough || to.isRough,
    );
  }

  /// One divided by [rate], or null for zero.
  static Decimal? oppositeOf(Decimal rate) {
    final units = rate.inUnits(decimals);
    if (units == null || units == BigInt.zero) return null;
    return _roundest(BigInt.from(10).pow(decimals), units, roundedAbove: false);
  }

  /// The number with the fewest digits that `above / below` can stand for. Both are whole units of a rounded number, so
  /// each may be half a unit off ([roundedAbove] false: the first is exact). 0.26666667 is one of the many numbers
  /// between 1/3.75000006 and 1/3.74999992, and 3.75 is the one a person means.
  static Decimal _roundest(BigInt above, BigInt below, {required bool roundedAbove}) {
    final slack = roundedAbove ? BigInt.one : BigInt.zero;
    final (lowTop, lowBottom) = (above * _half - slack, below * _half + BigInt.one);
    final (highTop, highBottom) = (above * _half + slack, below * _half - BigInt.one);
    final ten = BigInt.from(10);
    for (var place = 20; place >= -40; place--) {
      // Multiples of 10^place: is one of the two around the quotient inside?
      final (up, down) = place < 0 ? (ten.pow(-place), BigInt.one) : (BigInt.one, ten.pow(place));
      final under = above * up ~/ (below * down);
      final isUpper = (above * up * BigInt.two) >= below * down * (under * BigInt.two + BigInt.one);
      for (final multiple in isUpper ? [under + BigInt.one, under] : [under, under + BigInt.one]) {
        final fits =
            multiple > BigInt.zero &&
            multiple * down * lowBottom >= lowTop * up &&
            multiple * down * highBottom <= highTop * up;
        if (fits) return Decimal(multiple * down, place < 0 ? -place : 0);
      }
    }
    throw StateError('unreachable: the quotient itself lies between the two');
  }
}

/// A rate with the digits a person needs: 54.23, 1,408.45, 0.01844. A tiny one keeps four digits and is never zero.
String formatRate(Decimal rate) {
  final whole = rate.compareTo(Decimal.one) >= 0;
  final zeros = rate.scale - rate.unscaled.toString().length;
  final shown = rate.rounded(
    !whole
        ? zeros + 4
        : rate.compareTo(Decimal(BigInt.from(1000), 0)) >= 0
        ? 2
        : 4,
  );
  // 3.5 reads as an amount does: 3.50.
  return groupThousands('$shown${shown.scale == 1 ? '0' : ''}');
}

/// The rates of a day against the workspace's base currency (`GET /exchange-rates`).
class DayRates {
  const DayRates({required this.on, required this.baseCurrency, required this.rates, this.fromCache = false});

  factory DayRates.fromJson(Json json, {bool fromCache = false}) => DayRates(
    on: asString(asJson(json['meta'])['on']),
    baseCurrency: asString(asJson(json['meta'])['base_currency']),
    rates: [for (final row in asJsonList(json['data'])) ?CurrencyRate.fromJson(row)],
    fromCache: fromCache,
  );

  /// The day, `YYYY-MM-DD`.
  final String on;
  final String baseCurrency;

  /// One per foreign currency, each priced in [baseCurrency].
  final List<CurrencyRate> rates;

  /// The last answer the phone saw, shown because the API could not be reached. Display only.
  final bool fromCache;

  CurrencyRate? find(String foreign) {
    for (final rate in rates) {
      if (rate.base == foreign) return rate;
    }
    return null;
  }

  /// One unit of [from] in [to]. Null when nobody knows a rate.
  CurrencyRate? between(String from, String to) {
    if (from == to) return CurrencyRate.same(from, on);
    if (to == baseCurrency) return find(from);
    if (from == baseCurrency) return find(to)?.flipped;
    final (a, b) = (find(from), find(to));
    return a == null || b == null ? null : CurrencyRate.across(a, b);
  }

  /// With [rate] in the place of the one [foreign] had, or without any when it is null.
  DayRates withRate(String foreign, CurrencyRate? rate) => DayRates(
    on: on,
    baseCurrency: baseCurrency,
    rates: [...rates.where((other) => other.base != foreign), ?rate],
    fromCache: fromCache,
  );

  /// The same, shown because the API could not be reached.
  DayRates asLast() => DayRates(on: on, baseCurrency: baseCurrency, rates: rates, fromCache: true);
}
