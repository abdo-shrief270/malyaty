import '../../../core/api/json.dart';
import '../../../core/money/money.dart';
import '../../projects/projects_feature.dart' show WorkInvoice, moneyOrNull;

/// A project or a member, by name.
typedef NamedOne = ({String id, String name});

NamedOne _named(Object? value) {
  final json = asJson(value);
  return (id: asString(json['id']), name: asString(json['name']));
}

/// Time one person worked on a project on one day (`TimeEntry` in packages/contracts/openapi/time_tracking.yaml).
class TimeEntry {
  const TimeEntry({
    required this.id,
    required this.project,
    required this.user,
    required this.workedOn,
    required this.minutes,
    this.note,
    this.isBillable = true,
    this.isInvoiced = false,
    this.invoice,
    this.canUpdate = false,
    this.canDelete = false,
  });

  factory TimeEntry.fromJson(Json json) {
    final can = asJson(json['can']);
    return TimeEntry(
      id: asString(json['id']),
      project: _named(json['project']),
      user: _named(json['user']),
      workedOn: asString(json['worked_on']),
      minutes: asInt(json['minutes']),
      note: asStringOrNull(json['note']),
      isBillable: asBool(json['billable']),
      isInvoiced: asBool(json['is_invoiced']),
      invoice: WorkInvoice.fromJson(json['invoice']),
      canUpdate: asBool(can['update']),
      canDelete: asBool(can['delete']),
    );
  }

  /// The part of the API's answer that may be kept on the phone. What may be done with it only the API says.
  static Json forPhone(Json json) => {
    for (final key in const [
      'id',
      'project',
      'user',
      'worked_on',
      'minutes',
      'note',
      'billable',
      'is_invoiced',
      'invoice',
    ])
      key: json[key],
  };

  final String id;
  final NamedOne project;

  /// Who worked. Also somebody who left.
  final NamedOne user;

  /// `YYYY-MM-DD`
  final String workedOn;
  final int minutes;
  final String? note;

  /// The client pays for it.
  final bool isBillable;

  /// On an invoice, a draft included. [invoice] is null then for whoever may not see invoices.
  final bool isInvoiced;
  final WorkInvoice? invoice;
  final bool canUpdate;
  final bool canDelete;
}

/// What the API adds up over everything a question matches.
class TimeTotals {
  const TimeTotals({
    required this.minutes,
    required this.billable,
    required this.notInvoiced,
    this.worth,
    this.isConverted = false,
    this.unconverted = const [],
  });

  factory TimeTotals.fromJson(Json json) => TimeTotals(
    minutes: asInt(json['minutes']),
    billable: asInt(json['billable_minutes']),
    notInvoiced: asInt(json['not_invoiced_minutes']),
    worth: moneyOrNull(json['not_invoiced_worth']),
    isConverted: asBool(json['is_converted']),
    unconverted: asStringList(json['unconverted_currencies']),
  );

  final int minutes;
  final int billable;

  /// Billable, and on no invoice and no draft.
  final int notInvoiced;

  /// What [notInvoiced] comes to in the base currency. Null for whoever may not see the prices of projects.
  final Money? worth;

  /// Other currencies are in [worth], at today's rates.
  final bool isConverted;

  /// Currencies without a rate: their hours are not in [worth].
  final List<String> unconverted;
}

/// Which time a list asks for: of one project, and of the days [from] to [to]. [toInvoice] keeps only what can go on an
/// invoice.
typedef TimeQuery = ({String? projectId, String? from, String? to, bool toInvoice});
