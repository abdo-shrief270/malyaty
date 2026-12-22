import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../app/locale_controller.dart';
import '../privacy/balance_visibility.dart';
import 'money.dart';

/// How the sign of an amount is shown (design system §5).
enum MoneySign {
  /// A minus for a negative amount, nothing for a positive one. Balances and totals.
  auto,

  /// No sign at all: an outgoing amount in a list.
  none,

  /// A leading `+`: an incoming amount.
  incoming,

  /// `+` or `-`: a column where incoming and outgoing sit together (timelines, statements).
  signed,
}

/// Whether the fraction is shown when it is zero: `1,250` or `1,250.00`.
enum MoneyFraction { whenNeeded, always }

/// The pieces of a formatted amount, so a widget can style the currency apart from the number.
class MoneyParts {
  const MoneyParts({required this.number, required this.currency, required this.currencyFirst, required this.hidden});

  /// `+1,250.50`, laid out left to right in both languages. [MoneyFormatter.mask] when balances are hidden.
  final String number;

  /// `EGP` in English, `ج.م` in Arabic.
  final String currency;

  /// English writes the code before the number, Arabic the currency after it.
  final bool currencyFirst;
  final bool hidden;

  /// One string, for a sentence or a screen reader. The marks keep the number left to right inside Arabic text.
  String get text => currencyFirst ? '$currency $number' : '\u2066$number\u2069 $currency';
}

/// The one formatter for money in the app. Every feature shows amounts through it (or through `MoneyText`, which is
/// built on it), so the currency's exponent and the "hide balances" setting are honoured everywhere.
///
/// Integer arithmetic only: no float ever touches an amount.
class MoneyFormatter {
  const MoneyFormatter({required this.languageCode, required this.hidden, this.exponents = const {}});

  final String languageCode;

  /// True while the user hides balances: every amount becomes [mask].
  final bool hidden;

  /// Exponents learned from the API (`GET /currencies`), which win over the built-in table.
  final Map<String, int> exponents;

  static const mask = '••••';

  /// Digits after the decimal point for [currency]: EGP 2, KWD 3, JPY 0.
  int exponentOf(String currency) => exponents[currency] ?? _exponents[currency] ?? 2;

  MoneyParts parts(
    Money money, {
    MoneySign sign = MoneySign.auto,
    MoneyFraction fraction = MoneyFraction.whenNeeded,
  }) {
    return MoneyParts(
      number: hidden ? mask : _number(money, sign, fraction),
      currency: currencyLabel(money.currency),
      currencyFirst: languageCode != 'ar',
      hidden: hidden,
    );
  }

  /// `EGP 1,250.50` or `1,250.50 ج.م`, or the mask with the currency while balances are hidden.
  String format(Money money, {MoneySign sign = MoneySign.auto, MoneyFraction fraction = MoneyFraction.whenNeeded}) =>
      parts(money, sign: sign, fraction: fraction).text;

  /// The currency as the language writes it: the ISO code in English, the usual short form in Arabic when the
  /// currency has one.
  String currencyLabel(String currency) => languageCode == 'ar' ? (_arabicLabels[currency] ?? currency) : currency;

  String _number(Money money, MoneySign sign, MoneyFraction fraction) {
    final exponent = exponentOf(money.currency);
    final negative = money.amount < 0;
    final absolute = negative ? -money.amount : money.amount;
    var scale = 1;
    for (var i = 0; i < exponent; i++) {
      scale *= 10;
    }
    final whole = absolute ~/ scale;
    final rest = absolute % scale;

    final buffer = StringBuffer();
    switch (sign) {
      case MoneySign.auto:
        if (negative) buffer.write('-');
      case MoneySign.none:
        break;
      case MoneySign.incoming:
        buffer.write('+');
      case MoneySign.signed:
        if (absolute != 0) buffer.write(negative ? '-' : '+');
    }
    buffer.write(_grouped(whole));
    if (exponent > 0 && (rest != 0 || fraction == MoneyFraction.always)) {
      buffer
        ..write('.')
        ..write(rest.toString().padLeft(exponent, '0'));
    }
    return buffer.toString();
  }

  /// Western digits with a comma every three, in both languages (design system §5).
  static String _grouped(int whole) {
    final digits = whole.toString();
    final buffer = StringBuffer();
    for (var i = 0; i < digits.length; i++) {
      if (i > 0 && (digits.length - i) % 3 == 0) buffer.write(',');
      buffer.write(digits[i]);
    }
    return buffer.toString();
  }

  // ISO 4217 minor units that are not 2.
  static const _exponents = <String, int>{
    'BIF': 0, 'CLP': 0, 'DJF': 0, 'GNF': 0, 'ISK': 0, 'JPY': 0, 'KMF': 0, 'KRW': 0, 'PYG': 0, 'RWF': 0, 'UGX': 0,
    'UYI': 0, 'VND': 0, 'VUV': 0, 'XAF': 0, 'XOF': 0, 'XPF': 0, //
    'BHD': 3, 'IQD': 3, 'JOD': 3, 'KWD': 3, 'LYD': 3, 'OMR': 3, 'TND': 3,
  };

  static const _arabicLabels = <String, String>{
    'EGP': 'ج.م',
    'SAR': 'ر.س',
    'AED': 'د.إ',
    'KWD': 'د.ك',
    'QAR': 'ر.ق',
    'BHD': 'د.ب',
    'OMR': 'ر.ع',
    'JOD': 'د.أ',
    'IQD': 'د.ع',
    'LYD': 'د.ل',
    'TND': 'د.ت',
    'MAD': 'د.م',
    'DZD': 'د.ج',
    'SDG': 'ج.س',
    'LBP': 'ل.ل',
    'SYP': 'ل.س',
  };
}

/// Exponents by currency code from the API. Empty until the currency feature (WP-101) fills it from
/// `GET /currencies`; the built-in ISO table covers the rest.
class CurrencyExponents extends Notifier<Map<String, int>> {
  @override
  Map<String, int> build() => const {};

  void learn(Map<String, int> exponents) => state = {...state, ...exponents};
}

final currencyExponentsProvider = NotifierProvider<CurrencyExponents, Map<String, int>>(CurrencyExponents.new);

/// The formatter for the current language and the current "hide balances" setting.
final moneyFormatterProvider = Provider<MoneyFormatter>(
  (ref) => MoneyFormatter(
    languageCode: ref.watch(languageCodeProvider),
    hidden: ref.watch(balanceHiddenProvider),
    exponents: ref.watch(currencyExponentsProvider),
  ),
);
