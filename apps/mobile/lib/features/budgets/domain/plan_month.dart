import '../../projects/projects_feature.dart' show addDays;

// The months of a plan, `YYYY-MM`.

/// How far ahead the API lets somebody plan.
const monthsAhead = 12;

/// The month [day] is in.
String monthOf(String day) => day.substring(0, 7);

String addMonths(String month, int count) {
  final at = int.parse(month.substring(0, 4)) * 12 + int.parse(month.substring(5, 7)) - 1 + count;
  return '${(at ~/ 12).toString().padLeft(4, '0')}-${(at % 12 + 1).toString().padLeft(2, '0')}';
}

/// Its first and its last day.
({String from, String to}) daysOf(String month) =>
    (from: '$month-01', to: addDays('${addMonths(month, 1)}-01', -1));

/// Where a month stands beside the one that runs.
enum MonthIs {
  past,
  now,
  ahead;

  static MonthIs of(String month, {required String now}) => switch (month.compareTo(now)) {
    < 0 => past,
    > 0 => ahead,
    _ => MonthIs.now,
  };
}
