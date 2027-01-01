import 'package:flutter_test/flutter_test.dart';
import 'package:malyaty/core/money/money.dart';
import 'package:malyaty/features/holdings/domain/holding.dart';
import 'package:malyaty/features/holdings/domain/reckoning.dart';
import 'package:malyaty/features/holdings/domain/worth_line.dart';

/// What is worked out while somebody types, with the numbers the API would give.
void main() {
  test('grams and rates as the API takes them', () {
    expect(
      [
        for (final text in ['12.5', '١٢٫٥', '12,5', '0', '0.00001', '12345678', 'x', '']) readGrams(text),
      ],
      ['12.5', '12.5', '12.5', null, null, null, null, null],
    );
    expect(
      [
        for (final text in ['18', '17.50', '0', '1000', '1.23456']) readReturnRate(text),
      ],
      ['18', '17.5', '0', null, null],
    );
  });

  test('gold is its grams times the price, half up', () {
    expect(goldWorth('12.5', const Money(620000, 'EGP')), const Money(7750000, 'EGP'));
    expect(goldWorth('0.0001', const Money(5000, 'EGP')), const Money(1, 'EGP'));
    expect(goldWorth('0.0001', const Money(4999, 'EGP')), isNull);
    expect(goldWorth('9999999', const Money(999999999999, 'EGP')), isNull, reason: 'out of all bounds');
  });

  test('what a certificate pays each time', () {
    Money? pays(PayoutFrequency frequency, {String? first, String? last}) =>
        payoutOf(put: const Money(15000000, 'EGP'), rate: '18', frequency: frequency, first: first, last: last);
    expect(pays(PayoutFrequency.monthly), const Money(225000, 'EGP'));
    expect(pays(PayoutFrequency.quarterly), const Money(675000, 'EGP'));
    expect(pays(PayoutFrequency.yearly), const Money(2700000, 'EGP'));
    expect(pays(PayoutFrequency.atEnd), isNull);
    expect(pays(PayoutFrequency.atEnd, first: '2026-01-31', last: '2026-02-28'), const Money(225000, 'EGP'));
    expect(pays(PayoutFrequency.atEnd, first: '2026-01-01', last: '2026-01-11'), const Money(73973, 'EGP'));
    expect(monthsAfter('2026-08-31', 6), '2027-02-28');
  });

  test('the line: a flat one is no mountain, and the values beside it are round', () {
    final flat = WorthLine([
      for (final day in ['2026-01-01', '2026-02-01']) (day: day, amount: 100000),
    ], unit: 100);
    expect(flat.places.first.dy, flat.places.last.dy);
    final line = WorthLine([
      (day: '2026-01-01', amount: 90000000),
      (day: '2026-07-01', amount: 91000000),
      (day: '2026-12-22', amount: 94285000),
    ], unit: 100);
    expect(line.scale, TickScale.thousands);
    expect([for (final tick in line.ticks) line.write(tick.value)], ['900k', '920k', '940k']);
    expect(line.nearest(0.45), 1);
    final debt = WorthLine([(day: '2026-01-01', amount: -500000), (day: '2026-02-01', amount: 300000)], unit: 100);
    expect(debt.floor, lessThan(1), reason: 'zero is in sight');
    expect([for (final tick in debt.ticks) debt.write(tick.value)], contains('-5,000'));
    final dust = WorthLine([(day: '2026-01-01', amount: 0), (day: '2026-02-01', amount: 0)], unit: 100);
    expect(dust.ticks, isNotEmpty);
    final million = WorthLine([
      (day: '2026-01-01', amount: 120000000),
      (day: '2026-02-01', amount: 250000000),
    ], unit: 100);
    expect([for (final tick in million.ticks) million.write(tick.value)], ['1M', '1.5M', '2M', '2.5M']);
  });
}
