import 'package:flutter/services.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:malyaty/features/currency/domain/currency.dart';
import 'package:malyaty/features/currency/domain/decimal.dart';
import 'package:malyaty/features/currency/domain/rate.dart';
import 'package:malyaty/features/currency/domain/typed_number.dart';
import 'package:malyaty/features/currency/presentation/number_input.dart';

import 'support.dart';

Decimal d(String text) => Decimal.tryParse(text)!;

void main() {
  test('decimals are exact and refuse what is no plain number', () {
    expect('${d('0.10')}', '0.1');
    expect('${d('.5')}', '0.5');
    expect('${d('54.')}', '54');
    expect('${d('100')}', '100');
    expect('${d('0.00000001')}', '0.00000001');
    expect(d('1.10'), d('1.1'));
    expect(d('0.9').compareTo(d('0.10')), greaterThan(0));
    expect('${d('0.125').rounded(2)}', '0.13');
    expect(d('0.125').inUnits(2), isNull);
    expect(d('0.12').inUnits(3), BigInt.from(120));
    for (final wrong in ['', '.', '-1', '1e5', '1,000', 'x', '1.2.3']) {
      expect(Decimal.tryParse(wrong), isNull, reason: wrong);
    }
  });

  test('a rate shows the digits a person needs, and a tiny one is never zero', () {
    for (final (rate, words) in [
      ('54.23000000', '54.23'),
      ('54.20000000', '54.20'),
      ('3.67250000', '3.6725'),
      ('1.00000000', '1'),
      ('89512.34567800', '89,512.35'),
      ('999.99999', '1,000'),
      ('0.01843998', '0.01844'),
      ('0.50000000', '0.50'),
      ('0.99999999', '1'),
      ('0.00000071', '0.00000071'),
      ('0.00000001', '0.00000001'),
      ('100000000.00000000', '100,000,000'),
    ]) {
      expect(formatRate(d(rate)), words, reason: rate);
    }
  });

  test('the other way round is the roundest number the rounded rate stands for', () {
    for (final (rate, opposite) in [
      ('0.26666667', '3.75'),
      ('0.00001117', '89500'),
      ('0.00000071', '1400000'),
      ('0.01844000', '54.22993'),
      ('0.00000001', '100000000'),
      ('100000000', '0.00000001'),
      ('1', '1'),
      ('4', '0.25'),
    ]) {
      expect('${CurrencyRate.oppositeOf(d(rate))}', startsWith(opposite), reason: rate);
    }
    expect(CurrencyRate.oppositeOf(d('0')), isNull);
  });

  group('two foreign currencies', () {
    final rates = DayRates.fromJson(ratesJson());

    test('are priced through the base currency, dated by the older rate', () {
      final rate = rates.between('USD', 'KWD')!;
      expect((rate.base, rate.quote, formatRate(rate.number)), ('USD', 'KWD', '0.3066'));
      expect(formatRate(rate.opposite), '3.2611');
      expect((rate.rateOn, rate.source), ('2026-12-19', RateSource.feed));
    });

    test('have no rate here when one of them is the own rate of the workspace, or unknown', () {
      expect(rates.between('USD', 'SEK'), isNull);
      expect(rates.between('USD', 'XYZ'), isNull);
      expect(rates.between('SEK', 'EGP')!.source, RateSource.override);
    });

    test('a rate that cannot be read is left out', () {
      final broken = DayRates.fromJson(ratesJson(rates: [rateJson('USD', '0.00000000'), rateJson('AED', '1e3')]));
      expect(broken.rates, isEmpty);
    });
  });

  test('only a small rate the API calculated is "about"', () {
    CurrencyRate read(String rate, {bool own = false, bool derived = false}) =>
        CurrencyRate.fromJson(rateJson('LBP', rate, quote: 'USD', own: own, derived: derived))!;
    expect(read('0.00001117', own: true, derived: true).isRough, isTrue);
    expect(read('0.00001117', own: true).isRough, isFalse, reason: 'typed like this');
    expect(read('0.00001117').isRough, isTrue);
    expect(read('0.01844000').isRough, isFalse);
  });

  // The same table as apps/web/layers/currency/tests/decimals.test.ts: both apps read the same text the same way. Here the
  // decimals stay as they were typed, and there is no number below zero.
  test('a number is read as on the web', () {
    for (final (text, plain) in [
      ('1250.50', '1250.50'),
      ('1,250.50', '1250.50'),
      (' 1 250 000 ', '1250000'),
      ('1\u00a0250.5', '1250.5'),
      ("1'250'000.25", '1250000.25'),
      ('1’250', '1250'),
      ('007', '7'),
      ('0', '0'),
      ('.5', '0.5'),
      ('5.', '5'),
      ('١٢٥٠٫٥٠', '1250.50'),
      ('١٬٢٥٠٬٠٠٠٫٧٥', '1250000.75'),
      ('۱۲۵۰', '1250'),
      ('\u200f١٢٫٥\u200e', '12.5'),
      ('١٢.٥', '12.5'),
      ('1,250', '1250'),
      ('١،٢٥٠', '1250'),
      ('12,5', '12.5'),
      ('12,50', '12.50'),
      ('0,500', '0.500'),
      ('1250,500', '1250.500'),
      ('1.250', '1.250'),
    ]) {
      expect(readNumber(text)?.plain, plain, reason: text);
    }
    for (final wrong in [
      ...['', '-', '.', ',', 'abc', '12a', '1.2.3', '1.250,50', '1,25,000', '1,250,50', '12 50', '1,250 000', '1e5'],
      ...['½', '-12', '--5', '9' * 61],
    ]) {
      expect(readNumber(wrong), isNull, reason: wrong);
    }
    expect((readNumber('1,250')!.comma, readNumber('1250.5')!.comma), (true, false));
  });

  test('a comma that was taken for thousands can be a decimal one when the person says so', () {
    expect(readNumber('12,505')!.asDecimal!.plain, '12.505');
    for (final sure in ['12,5', '0,505', '12505', '1,250,000', '1,250.5', '12.505']) {
      expect(readNumber(sure)!.asDecimal, isNull, reason: sure);
    }
  });

  test('what is only the start of a number is told from what cannot become one', () {
    for (final start in ['.', ',', '1,250,5', '1 2', '1,250,00']) {
      expect(isUnfinished(start), isTrue, reason: start);
    }
    for (final other in ['1,250', '1,25,0', '1.2.3', '1.250,5']) {
      expect(isUnfinished(other), isFalse, reason: other);
    }
  });

  test('amounts become minor units with the decimals of the currency, without rounding', () {
    int? amount(String text, int exponent) => typedAmount(text, exponent: exponent).amount;
    expect(amount('1,250.5', 2), 125050);
    expect(amount('0.29', 2), 29);
    expect(amount('1.005', 3), 1005);
    expect(amount('1250', 0), 1250);
    expect(amount('0', 2), 0);
    expect(typedAmount('', exponent: 2), (amount: null, problem: null));
    expect(typedAmount('1.005', exponent: 2).problem, AmountProblem.tooManyDecimals);
    expect(typedAmount('1.250', exponent: 2).problem, AmountProblem.tooManyDecimals, reason: 'never 1.25 in silence');
    expect(typedAmount('12.00', exponent: 0).problem, AmountProblem.tooManyDecimals);
    expect(amount('1.250', 3), 1250);
    expect(amount('1,250', 2), 125000);
    expect(amount('1,250', 3), 1250000);
    expect(amount('12,5', 2), 1250);
    expect(typedAmount('1.250,50', exponent: 2).problem, AmountProblem.notANumber);
    expect(typedAmount('1.5', exponent: 0).problem, AmountProblem.tooManyDecimals);
    expect(amount('90071992547409.91', 2), largestAmount);
    expect(typedAmount('90071992547409.92', exponent: 2).problem, AmountProblem.tooLarge);
    expect(amountToType(125050, exponent: 2), '1,250.50');
    expect(amountToType(425000, exponent: 2), '4,250');
    expect(amountToType(5, exponent: 3), '0.005');
    expect(amountToType(1250, exponent: 0), '1,250');
  });

  group('typing', () {
    /// Types [keys] one by one; `<` is backspace.
    TextEditingValue press(String keys, [TextEditingValue from = TextEditingValue.empty]) {
      var value = from.selection.isValid ? from : from.copyWith(selection: const TextSelection.collapsed(offset: 0));
      for (final key in keys.split('')) {
        final at = value.selection.start;
        final next = key == '<'
            ? value.replaced(TextRange(start: at - 1, end: at), '')
            : value.replaced(value.selection, key);
        value = const NumberInputFormatter().formatEditUpdate(value, next);
      }
      return value;
    }

    TextEditingValue at(String text, int start, [int? end]) => TextEditingValue(
      text: text,
      selection: TextSelection(baseOffset: start, extentOffset: end ?? start),
    );

    test('key by key a text means what it means when it is pasted, and no sign is dropped', () {
      for (final (keys, plain) in [
        ('1,250', '1250'),
        ('1,250.5', '1250.5'),
        ('1,250,000', '1250000'),
        ('12,5', '12.5'),
        ('12,50', '12.50'),
        ('54,23', '54.23'),
        ('٥٤٫٢٣', '54.23'),
        ('١٬٢٥٠', '1250'),
        ('005', '5'),
        ('0.05', '0.05'),
        ('1250<<', '12'),
        ('-5e x', '5'),
      ]) {
        expect(readNumber(press(keys).text)?.plain, plain, reason: keys);
      }
      expect(press('1,250').text, '1,250');
      expect(press('5.2.3').text, '5.2.3', reason: 'said under the field, not made 5.23');
    });

    test('the caret stays where the user is', () {
      final inside = press('٩', at('1250', 1));
      expect((inside.text, inside.selection.baseOffset), ('19250', 2));
      final deleted = press('<', at('1250.50', 4));
      expect((deleted.text, deleted.selection.baseOffset), ('125.50', 3));
    });

    test('a selection is replaced, and a pasted amount loses its currency', () {
      TextEditingValue paste(TextEditingValue from, String text) =>
          const NumberInputFormatter().formatEditUpdate(from, from.replaced(from.selection, text));
      for (final (text, shown) in [
        ('EGP 1,250.50', '1,250.50'),
        ('\u20664,250\u2069 ج.م', '4,250'),
        ('ج.م.50', '50'),
        ('54.23 EGP', '54.23'),
        (r'$ .50', '.50'),
        ('1,5', '1,5'),
      ]) {
        expect(paste(at('1250', 0, 4), text).text, shown, reason: text);
      }
      for (final wrong in ['-3', '50 -', '1e5', 'abc', '12/5', '5 x 3']) {
        expect(paste(at('12', 0, 2), wrong).text, '12', reason: wrong);
      }
    });
  });

  test('the search knows codes and both languages, and the order starts with what people here use', () {
    for (final query in ['usd', 'dollar', 'دولار', 'أمريكي', 'امريكي', '']) {
      expect(currencyMatches(query, 'USD'), isTrue, reason: query);
    }
    expect(currencyMatches('dollar', 'EGP'), isFalse);
    expect(mainFirst(['AED', 'EGP', 'SEK', 'USD', 'ZAR'], (code) => code, base: 'EGP'), [
      'EGP',
      'USD',
      'AED',
      'SEK',
      'ZAR',
    ]);
    expect(mainCurrencies.toSet(), hasLength(mainCurrencies.length));
  });
}
