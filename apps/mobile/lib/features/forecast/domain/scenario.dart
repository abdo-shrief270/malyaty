import '../../../core/api/json.dart';
import '../../../core/money/money.dart';
import 'forecast.dart';

// The shapes of packages/contracts/openapi/planning.yaml.

/// One thing that somebody tries.
sealed class Adjustment {
  const Adjustment();

  /// Null for a type this app does not know.
  static Adjustment? parse(Json json) {
    final amount = Money.fromJson(asJson(json['amount']));
    final title = asStringOrNull(json['title']);
    return switch (json['type']) {
      'purchase' => Purchase(title: title, on: asString(json['on']), amount: amount),
      'monthly' => Monthly(title: title, on: asString(json['on']), amount: amount, isIn: json['direction'] == 'in'),
      'change_item' => ChangeItem(asString(json['item_id']), from: asString(json['from']), amount: amount),
      'leave_out' => LeaveOut(asString(json['item_id'])),
      _ => null,
    };
  }

  Json toJson();
}

class Purchase extends Adjustment {
  const Purchase({required this.title, required this.on, required this.amount});

  final String? title;
  final String on;
  final Money amount;

  @override
  Json toJson() => {'type': 'purchase', 'title': title, 'on': on, 'amount': amount.toJson()};
}

class Monthly extends Adjustment {
  const Monthly({required this.title, required this.on, required this.amount, this.isIn = false});

  final String? title;

  /// The first day.
  final String on;
  final Money amount;
  final bool isIn;

  @override
  Json toJson() => {
    'type': 'monthly',
    'title': title,
    'direction': isIn ? 'in' : 'out',
    'on': on,
    'amount': amount.toJson(),
  };
}

/// Something that repeats, at another amount from a month on.
class ChangeItem extends Adjustment {
  const ChangeItem(this.itemId, {required this.from, required this.amount});

  final String itemId;

  /// `YYYY-MM`.
  final String from;
  final Money amount;

  @override
  Json toJson() => {'type': 'change_item', 'item_id': itemId, 'from': from, 'amount': amount.toJson()};
}

class LeaveOut extends Adjustment {
  const LeaveOut(this.itemId);

  final String itemId;

  @override
  Json toJson() => {'type': 'leave_out', 'item_id': itemId};
}

/// What something that is tried comes to.
class Outcome {
  const Outcome({required this.lowest, required this.lowestChange, required this.endChange, required this.ignored});

  factory Outcome.fromJson(Json json, {String lowest = 'lowest'}) {
    final difference = asJson(json['difference']);
    return Outcome(
      lowest: Lowest.fromJson(asJson(json[lowest])),
      lowestChange: asInt(asJson(difference['lowest'])['amount']),
      endChange: asInt(asJson(difference['end'])['amount']),
      ignored: [for (final one in asJsonList(json['ignored'])) asString(one['reason'])],
    );
  }

  final Lowest lowest;

  /// How much more or less than without it, in minor units.
  final int lowestChange;
  final int endChange;

  /// Why some of the changes do nothing, one for each of them.
  final List<String> ignored;
}

/// Something that the member tried and kept.
class Scenario {
  const Scenario({
    required this.id,
    required this.name,
    required this.changes,
    required this.items,
    this.outcome,
    this.canUpdate = false,
    this.canDelete = false,
  });

  factory Scenario.fromJson(Json json) {
    final outcome = asJson(json['outcome']);
    final can = asJson(json['can']);
    return Scenario(
      id: asString(json['id']),
      name: asString(json['name']),
      changes: asJsonList(json['adjustments']),
      items: {for (final item in asJsonList(json['items'])) asString(item['id']): asString(item['title'])},
      outcome: outcome.isEmpty ? null : Outcome.fromJson(outcome),
      canUpdate: asBool(can['update']),
      canDelete: asBool(can['delete']),
    );
  }

  final String id;
  final String name;

  /// What it changes, as the API has it, also what this app does not know.
  final List<Json> changes;

  /// The titles of what repeats in it, by id. What is gone, or hidden from the member, is missing.
  final Map<String, String> items;

  /// Only in the list.
  final Outcome? outcome;
  final bool canUpdate;
  final bool canDelete;

  /// The one change this app can fill a form with. Null for one with several, or with one it does not know: there only
  /// the name can be changed.
  Adjustment? get only => changes.length == 1 ? adjustments.firstOrNull : null;

  List<Adjustment> get adjustments => [for (final change in changes) ?Adjustment.parse(change)];
}

/// The balance day by day without the changes and with them.
class ScenarioView {
  const ScenarioView({required this.points, required this.withChanges, required this.lowest, required this.outcome});

  factory ScenarioView.fromJson(Json json) {
    final points = asJsonList(json['points']);
    if (points.isEmpty) throw const FormatException();
    return ScenarioView(
      points: [
        for (final point in points) (on: asString(point['on']), balance: Money.fromJson(asJson(point['balance']))),
      ],
      withChanges: [for (final point in points) Money.fromJson(asJson(point['with_changes']))],
      lowest: Lowest.fromJson(asJson(json['lowest'])),
      outcome: Outcome.fromJson(json, lowest: 'lowest_with_changes'),
    );
  }

  final List<DayBalance> points;
  final List<Money> withChanges;
  final Lowest lowest;
  final Outcome outcome;
}

/// Something that repeats, to choose from.
typedef Repeating = ({String id, String title, Money amount});
