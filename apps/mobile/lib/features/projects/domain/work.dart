import '../../../core/money/money.dart';
import '../../currency/currency_feature.dart' show isoDay;

// Days and minutes of work, for projects, time and invoices alike.

const minutesOfDay = 24 * 60;

/// [day] (`YYYY-MM-DD`) moved by whole days.
String addDays(String day, int count) {
  final date = DateTime.parse(day);
  return isoDay(DateTime.utc(date.year, date.month, date.day + count));
}

/// The Saturday a week starts on, as the API counts it for the widget `time_week`.
String weekStart(String day) => addDays(day, -((DateTime.parse(day).weekday + 1) % 7));

String monthStart(String day) => '${day.substring(0, 8)}01';

/// How much of [whole] is there, in whole percent, for a bar. Never above 100.
int percentOf(int part, int whole) {
  if (whole <= 0 || part <= 0) return 0;
  final percent = BigInt.from(part) * BigInt.from(100) ~/ BigInt.from(whole);
  return percent > BigInt.from(100) ? 100 : percent.toInt();
}

/// [money] without the part behind the point, for a sentence that says "about". [exponent] is the one of its currency.
Money wholeUnits(Money money, int exponent) {
  var unit = 1;
  for (var i = 0; i < exponent; i++) {
    unit *= 10;
  }
  final absolute = money.amount.abs();
  final rest = absolute % unit;
  final whole = absolute - rest + (2 * rest >= unit ? unit : 0);
  return Money(money.isNegative ? -whole : whole, money.currency);
}

/// Which form of a word stands beside [count]: Arabic counts one, two, 3 to 10 and 11 and more each its own way (CLDR).
String countForm(String languageCode, int count) {
  if (languageCode != 'ar') return count == 1 ? 'one' : 'other';
  if (count < 3) return const ['zero', 'one', 'two'][count];
  return switch (count % 100) {
    >= 3 && <= 10 => 'few',
    >= 11 => 'many',
    _ => 'other',
  };
}
