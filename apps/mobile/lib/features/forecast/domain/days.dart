// Business days are plain `YYYY-MM-DD`, read and written in UTC: the zone of the phone never moves one.

DateTime _utc(String day) => DateTime.parse('${day}T00:00:00Z');
String _iso(DateTime day) => day.toIso8601String().substring(0, 10);

String addDays(String day, int count) => _iso(_utc(day).add(Duration(days: count)));

int daysBetween(String from, String to) => _utc(to).difference(_utc(from)).inDays;

/// `2027-02` of `2027-02-14`.
String monthOf(String day) => day.substring(0, 7);

/// The month that many after [month], both `YYYY-MM`.
String addMonths(String month, int count) =>
    monthOf(_iso(DateTime.utc(int.parse(month.substring(0, 4)), int.parse(month.substring(5, 7)) + count)));

/// How many months of `GET /forecast` reach [day] from [today]: 1 to 12.
int monthsTo(String today, String day) {
  final from = _utc(today);
  for (var months = 1; months < 12; months++) {
    final last = DateTime.utc(from.year, from.month + months + 1, 0).day;
    final to = DateTime.utc(from.year, from.month + months, from.day < last ? from.day : last);
    if (_iso(to).compareTo(day) >= 0) return months;
  }
  return 12;
}
