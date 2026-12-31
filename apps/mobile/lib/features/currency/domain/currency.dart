import '../../../app/workspace/choice_screen.dart' show searchable;
import '../../../app/app_strings.dart';
import '../../../core/api/json.dart';
import '../../../core/reference/regions.dart';
import '../../../core/text/digits.dart';

/// A currency an amount can be in (`Currency` in packages/contracts/openapi/currency.yaml).
class Currency {
  const Currency({required this.code, required this.name, required this.symbol, required this.minorUnit});

  factory Currency.fromJson(Json json) => Currency(
    code: asString(json['code']),
    name: asString(json['name']),
    symbol: asString(json['symbol']),
    minorUnit: asInt(json['minor_unit'], 2),
  );

  /// ISO 4217.
  final String code;

  /// In the language the app is shown in.
  final String name;

  /// The code where there is none that people would recognise.
  final String symbol;

  /// Decimals of an amount: EGP 2, KWD 3, JPY 0.
  final int minorUnit;
}

/// Every currency the API knows.
class CurrencyList {
  const CurrencyList(this.all, {this.fromCache = false});

  final List<Currency> all;

  /// The last answer the phone saw, shown because the API could not be reached. Display only.
  final bool fromCache;

  Currency? find(String code) {
    for (final currency in all) {
      if (currency.code == code) return currency;
    }
    return null;
  }

  /// The name to show for [code]: the API's, else the app's own, else the code.
  String nameOf(AppStrings strings, String code) => find(code)?.name ?? strings.maybe('currency.$code') ?? code;
}

/// The big currencies and the ones of the region, in the order they are offered first.
final List<String> mainCurrencies = [
  ...{
    ...const ['USD', 'EUR', 'SAR', 'AED', 'KWD', 'GBP'],
    for (final country in nearbyCountries) regions[country]!.currency,
  },
];

/// [items] in the order to offer them: the base currency, then [mainCurrencies], then the rest as they came.
List<T> mainFirst<T>(Iterable<T> items, String Function(T item) codeOf, {String? base}) {
  int rank(T item) {
    final code = codeOf(item);
    if (code == base) return -1;
    final at = mainCurrencies.indexOf(code);
    return at < 0 ? mainCurrencies.length : at;
  }

  final indexed = [...items.indexed]
    ..sort((a, b) {
      final byRank = rank(a.$2).compareTo(rank(b.$2));
      return byRank != 0 ? byRank : a.$1.compareTo(b.$1);
    });
  return [for (final (_, item) in indexed) item];
}

/// Whether the currency [code] is what somebody means who typed [query]: its code, its symbol, or its name in Arabic
/// or English, whichever language the app is in.
bool currencyMatches(String query, String code, [Currency? currency]) {
  final wanted = searchable(westernDigits(query.trim()));
  if (wanted.isEmpty) return true;
  final texts = [
    code,
    ?currency?.name,
    ?currency?.symbol,
    for (final strings in AppStrings.values.values) ?strings['currency.$code'],
  ];
  return texts.any((text) => searchable(text).contains(wanted));
}
