import '../../../core/api/json.dart';
import '../../../core/money/money.dart';
import '../../forecast/forecast_feature.dart' show Movement, addDays, addMonths, daysBetween;

// The shapes of packages/contracts/openapi/calendar.yaml.

/// How far ahead somebody can turn the pages: what is planned is known for about a year.
const monthsAhead = 12;

/// The first and the last day of [month], `YYYY-MM`.
({String from, String to}) daysOf(String month) => (from: '$month-01', to: addDays('${addMonths(month, 1)}-01', -1));

/// The weeks of [month], each from Saturday to Friday, with the days of the months beside it.
List<List<String>> weeksOf(String month) {
  final (:from, :to) = daysOf(month);
  final first = addDays(from, -((DateTime.parse(from).weekday + 1) % 7));
  return [
    for (var at = 0; at <= daysBetween(first, to); at += 7)
      [for (var day = 0; day < 7; day++) addDays(first, at + day)],
  ];
}

/// A day with something on it: the first five of it, and how many [more] there are.
typedef CalendarDay = ({String on, List<Movement> entries, int more});

/// `GET /calendar` for one month.
class CalendarMonth {
  const CalendarMonth({
    required this.from,
    required this.today,
    required this.stillIn,
    required this.stillOut,
    required this.days,
    required this.missingCurrencies,
  });

  /// Throws a [FormatException] for something else.
  factory CalendarMonth.fromJson(Json json) {
    final today = asString(json['today']);
    if (DateTime.tryParse(today) == null) throw const FormatException();
    return CalendarMonth(
      from: asString(json['from']),
      today: today,
      stillIn: Money.fromJson(asJson(json['still_in'])),
      stillOut: Money.fromJson(asJson(json['still_out'])),
      days: [
        for (final day in asJsonList(json['days']))
          (
            on: asString(day['on']),
            entries: [for (final entry in asJsonList(day['entries'])) Movement.fromJson(entry)],
            more: asInt(day['more']),
          ),
      ],
      missingCurrencies: asStringList(json['missing_currencies']),
    );
  }

  final String from;

  /// The day it is in the workspace.
  final String today;
  final Money stillIn;
  final Money stillOut;
  final List<CalendarDay> days;
  final List<String> missingCurrencies;
}

/// What a calendar on a phone can show.
enum FeedPart {
  moneyIn('in'),
  moneyOut('out'),
  dues('dues');

  const FeedPart(this.word);

  /// The word of the API.
  final String word;
}

/// An address that somebody made for the calendar on a phone. The address itself is not in it: nobody can read it again.
class CalendarFeed {
  const CalendarFeed({
    required this.id,
    required this.name,
    required this.include,
    required this.showsAmounts,
    required this.canDelete,
    this.createdAt,
  });

  factory CalendarFeed.fromJson(Json json) {
    final include = asStringList(json['include']);
    return CalendarFeed(
      id: asString(json['id']),
      name: asString(json['name']),
      include: [
        for (final part in FeedPart.values)
          if (include.contains(part.word)) part,
      ],
      showsAmounts: asBool(json['shows_amounts']),
      canDelete: asBool(asJson(json['can'])['delete']),
      createdAt: DateTime.tryParse(asString(json['created_at'])),
    );
  }

  final String id;
  final String name;
  final List<FeedPart> include;
  final bool showsAmounts;
  final bool canDelete;
  final DateTime? createdAt;
}

/// A new one with its address, which the API says once. It stays in the page that asked for it and goes nowhere else: no
/// provider, no cache and no log has it. Its text never says it either.
class MadeFeed {
  const MadeFeed(this.feed, this.address);

  final CalendarFeed feed;
  final Uri address;
}
