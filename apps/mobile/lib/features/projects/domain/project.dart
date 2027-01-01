import '../../../core/api/json.dart';
import '../../../core/money/money.dart';
import '../../contacts/contacts_feature.dart' show ContactSummary;

/// Where a project stands. Only people change it. Its [name] is the API's value.
enum ProjectStatus {
  /// Not started yet, perhaps never.
  lead,
  active,
  paused,
  done,
  cancelled;

  static ProjectStatus parse(Object? value) => values.asNameMap()[value] ?? active;
}

/// How the client pays. Its [name] is the API's value.
enum BillingType {
  /// One price for all of it.
  fixed,
  hourly;

  static BillingType parse(Object? value) => values.asNameMap()[value] ?? fixed;
}

/// Where a stage stands. It follows what the client was asked for and paid; no client of the API sets it.
enum MilestoneStatus {
  /// Nothing is owed for it.
  planned,

  /// The client owes it, perhaps with a part paid.
  due,

  /// An issued invoice asks for it.
  invoiced,
  paid;

  static MilestoneStatus parse(Object? value) => values.asNameMap()[value] ?? planned;
}

Money? moneyOrNull(Object? json) => json is Json ? Money.fromJson(json) : null;

/// The invoice a stage or time is on (`WorkInvoice`). A cancelled one lets go of it.
class WorkInvoice {
  const WorkInvoice({required this.id, required this.status, this.number, this.dueOn});

  static WorkInvoice? fromJson(Object? value) {
    final json = asJson(value);
    if (json.isEmpty) return null;
    return WorkInvoice(
      id: asString(json['id']),
      status: asString(json['status']),
      number: asStringOrNull(json['number']),
      dueOn: asStringOrNull(json['due_on']),
    );
  }

  final String id;

  /// `draft`, `sent`, `partial` or `paid`.
  final String status;

  /// Null for a draft nobody typed a number for.
  final String? number;

  /// `YYYY-MM-DD`
  final String? dueOn;

  /// It was sent and is not paid in full.
  bool get isOpen => status == 'sent' || status == 'partial';
}

/// Time worked on a project by everybody, in minutes.
typedef WorkedMinutes = ({int worked, int billable});

WorkedMinutes? _minutes(Object? value) {
  final json = asJson(value);
  return json.isEmpty ? null : (worked: asInt(json['worked']), billable: asInt(json['billable']));
}

/// What the client was asked for and paid, in the currency of the project. The same for everybody who sees it.
class ProjectAmounts {
  const ProjectAmounts({
    required this.billed,
    required this.paid,
    required this.open,
    required this.overdue,
    required this.planned,
  });

  factory ProjectAmounts.fromJson(Json json) => ProjectAmounts(
    billed: Money.fromJson(asJson(json['billed'])),
    paid: Money.fromJson(asJson(json['paid'])),
    open: Money.fromJson(asJson(json['open'])),
    overdue: Money.fromJson(asJson(json['overdue'])),
    planned: Money.fromJson(asJson(json['planned'])),
  );

  /// [paid] and [open] together.
  final Money billed;
  final Money paid;

  /// Still owed, late or not.
  final Money open;
  final Money overdue;

  /// The stages nobody asked money for yet.
  final Money planned;
}

/// A part of the work of a project with its own price. The API calls it a milestone, the app a stage.
class Milestone {
  const Milestone({
    required this.id,
    required this.title,
    required this.amount,
    required this.status,
    required this.paid,
    this.dueOn,
    this.isOverdue = false,
    this.dueId,
    this.invoice,
    this.canUpdate = false,
    this.canDelete = false,
    this.canMarkDue = false,
    this.canUndo = false,
  });

  factory Milestone.fromJson(Json json) {
    final can = asJson(json['can']);
    return Milestone(
      id: asString(json['id']),
      title: asString(json['title']),
      amount: Money.fromJson(asJson(json['amount'])),
      status: MilestoneStatus.parse(json['status']),
      paid: Money.fromJson(asJson(json['paid'])),
      dueOn: asStringOrNull(json['due_on']),
      isOverdue: asBool(json['is_overdue']),
      dueId: asStringOrNull(json['due_id']),
      invoice: WorkInvoice.fromJson(json['invoice']),
      canUpdate: asBool(can['update']),
      canDelete: asBool(can['delete']),
      canMarkDue: asBool(can['mark_due']),
      canUndo: asBool(can['undo']),
    );
  }

  final String id;
  final String title;

  /// In the currency of the project.
  final Money amount;
  final MilestoneStatus status;

  /// What is paid of its own due. Zero for one on an invoice.
  final Money paid;

  /// The day it is planned for, or has to be paid.
  final String? dueOn;

  /// It is [MilestoneStatus.due] and its day has passed.
  final bool isOverdue;

  /// The due (`openDue`) its payments go to. Null when it is planned or on an issued invoice.
  final String? dueId;

  /// The invoice it is on, a draft included.
  final WorkInvoice? invoice;
  final bool canUpdate;
  final bool canDelete;
  final bool canMarkDue;
  final bool canUndo;
}

/// Work for one client, for a fixed price or by the hour (`Project` in packages/contracts/openapi/projects.yaml).
class Project {
  const Project({
    required this.id,
    required this.name,
    required this.contact,
    required this.status,
    required this.billing,
    required this.currency,
    required this.amounts,
    this.price,
    this.hourlyRate,
    this.budget,
    this.startsOn,
    this.endsOn,
    this.notes,
    this.stageCount = 0,
    this.paidStageCount = 0,
    this.minutes,
    this.isBilled = false,
    this.milestones,
    this.canUpdate = false,
    this.canDelete = false,
  });

  factory Project.fromJson(Json json) {
    final can = asJson(json['can']);
    final counts = asJson(json['milestone_counts']);
    return Project(
      id: asString(json['id']),
      name: asString(json['name']),
      contact: ContactSummary.fromJson(asJson(json['contact'])),
      status: ProjectStatus.parse(json['status']),
      billing: BillingType.parse(json['billing_type']),
      currency: asString(json['currency']),
      amounts: ProjectAmounts.fromJson(asJson(json['amounts'])),
      price: moneyOrNull(json['contract_amount']),
      hourlyRate: moneyOrNull(json['hourly_rate']),
      budget: moneyOrNull(json['budget']),
      startsOn: asStringOrNull(json['starts_on']),
      endsOn: asStringOrNull(json['ends_on']),
      notes: asStringOrNull(json['notes']),
      stageCount: asInt(counts['total']),
      paidStageCount: asInt(counts['paid']),
      minutes: _minutes(json['minutes']),
      isBilled: asBool(json['is_billed']),
      milestones: json['milestones'] is List ? asJsonList(json['milestones']).map(Milestone.fromJson).toList() : null,
      canUpdate: asBool(can['update']),
      canDelete: asBool(can['delete']),
    );
  }

  /// The part of a project that the list shows. Only this is kept on the phone: no notes and no stages.
  static Json forPhone(Json json) => {
    for (final key in const [
      'id',
      'name',
      'contact',
      'status',
      'billing_type',
      'currency',
      'contract_amount',
      'hourly_rate',
      'amounts',
      'milestone_counts',
      'minutes',
    ])
      key: json[key],
  };

  final String id;
  final String name;

  /// The client.
  final ContactSummary contact;
  final ProjectStatus status;
  final BillingType billing;

  /// Of every amount of the project.
  final String currency;
  final ProjectAmounts amounts;

  /// What was agreed for a [BillingType.fixed] one. Null when nothing is agreed yet, and always by the hour.
  final Money? price;

  /// By the hour there is one. With a fixed price it is for work outside it, or null.
  final Money? hourlyRate;

  /// What may be spent on it. Shown and not enforced.
  final Money? budget;
  final String? startsOn;
  final String? endsOn;
  final String? notes;
  final int stageCount;
  final int paidStageCount;

  /// Null when time is not recorded in the workspace, or may not be seen.
  final WorkedMinutes? minutes;

  /// Its client and its currency are fixed. Only known from an answer with one project.
  final bool isBilled;

  /// Its stages, in the order they were made. Null in a list.
  final List<Milestone>? milestones;

  /// Also decides about its stages.
  final bool canUpdate;

  /// One in use is still refused.
  final bool canDelete;

  bool get isFixed => billing == BillingType.fixed;

  /// What is still to come of what was agreed: the stages nobody asked money for yet, or, without stages, the rest of the
  /// price. Null when nothing was agreed ahead, as for work by the hour.
  Money? get stillToCome {
    if (stageCount > 0) return amounts.planned;
    final price = this.price;
    if (price == null) return null;
    final rest = price.amount - amounts.billed.amount;
    return Money(rest < 0 ? 0 : rest, price.currency);
  }
}

/// What a project brought in after what was spent on it, for the signed-in user, in the base currency (`Profitability`).
/// What is in somebody else's private account is not in it, so two members can get different numbers.
class Earned {
  const Earned({
    required this.income,
    required this.expenses,
    required this.profit,
    this.minutes,
    this.perHour,
    this.isConverted = false,
    this.unconverted = const [],
  });

  factory Earned.fromJson(Json json) => Earned(
    income: Money.fromJson(asJson(json['income'])),
    expenses: Money.fromJson(asJson(json['expenses'])),
    profit: Money.fromJson(asJson(json['profit'])),
    minutes: _minutes(json['minutes']),
    perHour: moneyOrNull(json['effective_hourly_rate']),
    isConverted: asBool(json['is_converted']),
    unconverted: asStringList(json['unconverted_currencies']),
  );

  final Money income;
  final Money expenses;

  /// Negative when it cost more than it brought in.
  final Money profit;
  final WorkedMinutes? minutes;

  /// [profit] for each hour worked. Null when no time was recorded.
  final Money? perHour;
  final bool isConverted;
  final List<String> unconverted;
}

/// What the chips of the list stand for. Nothing is hidden for good: a paused project is with the active ones.
enum ProjectShow {
  active([ProjectStatus.active, ProjectStatus.paused]),
  lead([ProjectStatus.lead]),
  done([ProjectStatus.done, ProjectStatus.cancelled]),
  all([]),

  /// What a picker offers. Work that is over too: there can be something left to add to it.
  toPick([ProjectStatus.lead, ProjectStatus.active, ProjectStatus.paused, ProjectStatus.done]);

  const ProjectShow(this.statuses);

  /// Empty for every status.
  final List<ProjectStatus> statuses;
}

/// Which projects a list asks for.
typedef ProjectQuery = ({ProjectShow show, String? contactId, String search});

/// The largest amount the API takes, in minor units.
const maxWorkAmount = 999999999999999;

/// The first and the last day the API takes.
const firstWorkDay = '1900-01-01';
const lastWorkDay = '2200-12-31';
