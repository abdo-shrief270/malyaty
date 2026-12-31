import '../../../core/api/json.dart';
import '../../../core/money/money.dart';
import 'conversation.dart' show AnswerProblem;

enum InsightStatus { none, thinking, done, failed }

/// `watch` is something to keep an eye on.
enum InsightTone { good, watch, plain }

/// What Claude wrote about one month of the member's own money (`AssistantInsight` of the contract).
class Insight {
  const Insight({
    required this.month,
    this.status = InsightStatus.none,
    this.problem,
    this.headline,
    this.points = const [],
    this.writtenAt,
  });

  factory Insight.fromJson(Json json) => Insight(
    month: asString(json['month']),
    status: InsightStatus.values.asNameMap()[json['status']] ?? InsightStatus.none,
    problem: AnswerProblem.parse(json['error']),
    headline: asStringOrNull(json['headline']),
    points: [
      for (final point in asJsonList(json['points']))
        (
          tone: InsightTone.values.asNameMap()[point['tone']] ?? InsightTone.plain,
          title: asString(point['title']),
          text: asString(point['text']),
          amount: point['amount'] == null ? null : Money.fromJson(asJson(point['amount'])),
        ),
    ],
    writtenAt: asDateTime(json['written_at']),
  );

  /// `YYYY-MM`.
  final String month;
  final InsightStatus status;
  final AnswerProblem? problem;
  final String? headline;

  /// The most telling first.
  final List<({InsightTone tone, String title, String text, Money? amount})> points;
  final DateTime? writtenAt;

  /// 1 to 12.
  int get monthNumber => int.tryParse(month.split('-').last) ?? 1;
}
