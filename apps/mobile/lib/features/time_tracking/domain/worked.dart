import '../../../core/text/digits.dart';
import '../../projects/projects_feature.dart' show minutesOfDay;
import 'time_entry.dart';

/// What is wrong with a time as it was typed.
enum DurationProblem { missing, hours, minutes, long }

typedef TypedDuration = ({int? minutes, DurationProblem? problem});

/// The minutes of [hours] and [minutes] as typed, or what is wrong with them. Empty is none of it.
TypedDuration readDuration(String hours, String minutes) {
  final (h, m) = (_whole(hours), _whole(minutes));
  if (h == null) return (minutes: null, problem: DurationProblem.hours);
  // "90" minutes are an hour and a half, as people say it. With hours beside them they are a slip.
  if (m == null || (h > 0 && m > 59)) return (minutes: null, problem: DurationProblem.minutes);
  final all = h * 60 + m;
  if (all == 0) return (minutes: null, problem: DurationProblem.missing);
  return all > minutesOfDay ? (minutes: null, problem: DurationProblem.long) : (minutes: all, problem: null);
}

/// Null for what is no whole number: "1.5" is not 15.
int? _whole(String text) {
  final digits = westernDigits(text).trim();
  if (digits.isEmpty) return 0;
  return RegExp(r'^\d{1,4}$').hasMatch(digits) ? int.parse(digits) : null;
}

/// The time of one day. [minutes] is null while there may be more of that day on the next page.
typedef TimeDay = ({String day, List<TimeEntry> entries, int? minutes});

/// [entries] by day, in the order they came.
List<TimeDay> timeDays(List<TimeEntry> entries, {required bool hasMore}) {
  final days = <String, List<TimeEntry>>{};
  for (final entry in entries) {
    (days[entry.workedOn] ??= []).add(entry);
  }
  final last = days.keys.lastOrNull;
  return [
    for (final MapEntry(key: day, value: entries) in days.entries)
      (day: day, entries: entries, minutes: hasMore && day == last ? null : _sum(entries)),
  ];
}

int _sum(Iterable<TimeEntry> entries) => entries.fold(0, (sum, entry) => sum + entry.minutes);

/// The time of one project that can go on an invoice.
typedef OpenTime = ({NamedOne project, int minutes});

/// [entries] added up by project, the most first.
List<OpenTime> openByProject(List<TimeEntry> entries) {
  final found = <String, List<TimeEntry>>{};
  for (final entry in entries) {
    (found[entry.project.id] ??= []).add(entry);
  }
  return [for (final of in found.values) (project: of.first.project, minutes: _sum(of))]
    ..sort((a, b) => b.minutes.compareTo(a.minutes));
}
