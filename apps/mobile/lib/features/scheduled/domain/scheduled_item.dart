import '../../../core/api/json.dart';
import '../../../core/money/money.dart';
import '../../accounts/accounts_feature.dart' show AccountType;
import '../../categories/categories_feature.dart' show CategoryKind;
import '../../contacts/contacts_feature.dart' show ContactSummary;
import '../../transactions/transactions_feature.dart' show TransactionStatus;

/// The most the API takes for a schedule.
const maxInterval = 366;
const maxTimes = 1200;

/// The longest name the API takes.
const maxTitle = 150;

/// Which way the money goes. Its [name] is the API's value.
enum FlowDirection {
  outflow(CategoryKind.expense),
  inflow(CategoryKind.income);

  const FlowDirection(this.categoryKind);

  /// The kind of category that fits.
  final CategoryKind categoryKind;

  bool get isIncoming => this == inflow;
}

/// What repeats, in the order of the form. Its [api] is the API's value.
enum ScheduledKind {
  expense('recurring_expense', FlowDirection.outflow),
  subscription('subscription', FlowDirection.outflow),
  bill('variable_bill', FlowDirection.outflow),
  salary('salary', FlowDirection.inflow),
  income('recurring_income', FlowDirection.inflow),

  // Paid in parts. The phone shows them and records their days; they are made and changed on the web.
  // A loan goes either way, which its item says.
  loan('loan', FlowDirection.outflow),
  installment('installment', FlowDirection.outflow),
  cardInstallment('card_installment', FlowDirection.outflow),
  gameya('gameya', FlowDirection.outflow);

  const ScheduledKind(this.api, this.direction);

  /// One the app does not know is another expense or another income.
  static ScheduledKind parse(Object? value, FlowDirection direction) =>
      values.firstWhere((kind) => kind.api == value, orElse: () => direction.isIncoming ? income : expense);

  final String api;
  final FlowDirection direction;

  /// The ones the form knows.
  static Iterable<ScheduledKind> get simple => values.where((kind) => !kind.isInParts);

  /// It has terms of its own, such as interest or a turn, and the form has no fields for them.
  bool get isInParts => index >= loan.index;

  /// Its amount is another one each time, so it is always asked for.
  bool get isEstimate => this == bill;
}

/// What the number of a rhythm counts. Its [name] is the API's value; [custom] counts days.
enum Frequency {
  custom,
  weekly,
  monthly,
  quarterly,
  yearly;

  static Frequency parse(Object? value) => values.asNameMap()[value] ?? monthly;
}

/// Every how many days, weeks, months, quarters or years.
typedef Rhythm = ({Frequency frequency, int interval});

/// How often things mostly repeat. Everything else is written with a number and a unit.
const List<Rhythm> usualRhythms = [
  (frequency: Frequency.weekly, interval: 1),
  (frequency: Frequency.weekly, interval: 2),
  (frequency: Frequency.monthly, interval: 1),
  (frequency: Frequency.quarterly, interval: 1),
  (frequency: Frequency.monthly, interval: 6),
  (frequency: Frequency.yearly, interval: 1),
];

/// Which form of a counted noun goes with [count]. Arabic has one of its own for two, and counts 3 to 10 differently
/// from 11 to 99.
String countedForm(String languageCode, int count) {
  if (count == 1) return 'one';
  if (languageCode != 'ar') return 'other';
  if (count == 2) return 'two';
  return switch (count % 100) {
    >= 3 && <= 10 => 'few',
    >= 11 => 'many',
    _ => 'other',
  };
}

/// What happens when a day comes. Its [api] is the API's value.
enum PostingMode {
  ask('confirm'),
  auto('auto');

  const PostingMode(this.api);

  static PostingMode parse(Object? value) => value == auto.api ? auto : ask;

  final String api;
}

/// Its [name] is the API's value.
enum ScheduledStatus {
  active,
  paused,
  completed;

  static ScheduledStatus parse(Object? value) => values.asNameMap()[value] ?? active;
}

typedef ScheduledAccount = ({String id, String name, AccountType type});
typedef ScheduledCategory = ({String id, String name, String? icon, String? color});

ScheduledAccount _account(Object? value) {
  final json = asJson(value);
  return (id: asString(json['id']), name: asString(json['name']), type: AccountType.of(json['type']));
}

/// On which days it comes. All days are `YYYY-MM-DD`.
class Schedule {
  const Schedule({
    required this.rhythm,
    required this.startsOn,
    this.endsOn,
    this.times,
    this.lastOn,
    this.continuesOn,
  });

  factory Schedule.fromJson(Json json) => Schedule(
    rhythm: (frequency: Frequency.parse(json['frequency']), interval: asInt(json['interval'], 1)),
    startsOn: asString(json['starts_on']),
    endsOn: asStringOrNull(json['ends_on']),
    times: asIntOrNull(json['total_occurrences']),
    lastOn: asStringOrNull(json['last_on']),
    continuesOn: asStringOrNull(json['continues_on']),
  );

  final Rhythm rhythm;
  final String startsOn;

  /// It ends on this day, or after this many [times]. Neither when it does not end.
  final String? endsOn;
  final int? times;

  /// The last day, when it ends.
  final String? lastOn;

  /// The next day nobody decided about yet: where a changed plan goes on.
  final String? continuesOn;

  /// How many of its days come before [day], which is one of them.
  int numberOf(String day) {
    final (from, to) = (DateTime.parse('${startsOn}T00:00:00Z'), DateTime.parse('${day}T00:00:00Z'));
    final months = (to.year - from.year) * 12 + to.month - from.month;
    return switch (rhythm.frequency) {
          Frequency.custom => to.difference(from).inDays,
          Frequency.weekly => to.difference(from).inDays ~/ 7,
          Frequency.monthly => months,
          Frequency.quarterly => months ~/ 3,
          Frequency.yearly => months ~/ 12,
        } ~/
        rhythm.interval;
  }

  /// The part the API takes.
  Json toJson() => {
    'frequency': rhythm.frequency.name,
    'interval': rhythm.interval,
    'starts_on': startsOn,
    'ends_on': endsOn,
    'total_occurrences': times,
  };
}

/// A salary, the rent, a bill or a subscription: what comes again and again.
class ScheduledItem {
  const ScheduledItem({
    required this.id,
    required this.kind,
    required this.direction,
    required this.title,
    required this.amount,
    required this.isEstimate,
    required this.account,
    required this.schedule,
    required this.mode,
    required this.status,
    this.category,
    this.contact,
    this.nextOn,
    this.isPrivate = false,
    this.canUpdate = false,
    this.canPause = false,
    this.canResume = false,
    this.canDelete = false,
  });

  factory ScheduledItem.fromJson(Json json) {
    final direction = FlowDirection.values.asNameMap()[json['direction']] ?? FlowDirection.outflow;
    final category = asJson(json['category']);
    final contact = asJson(json['contact']);
    final can = asJson(json['can']);
    return ScheduledItem(
      id: asString(json['id']),
      kind: ScheduledKind.parse(json['kind'], direction),
      direction: direction,
      title: asString(json['title']),
      amount: Money.fromJson(asJson(json['amount'])),
      isEstimate: asBool(json['amount_is_estimate']),
      account: _account(json['account']),
      category: category.isEmpty
          ? null
          : (
              id: asString(category['id']),
              name: asString(category['name']),
              icon: asStringOrNull(category['icon']),
              color: asStringOrNull(category['color']),
            ),
      contact: contact.isEmpty ? null : ContactSummary.fromJson(contact),
      schedule: Schedule.fromJson(asJson(json['schedule'])),
      nextOn: asStringOrNull(json['next_on']),
      mode: PostingMode.parse(json['posting_mode']),
      status: ScheduledStatus.parse(json['status']),
      isPrivate: json['visibility'] == 'private',
      canUpdate: asBool(can['update']),
      canPause: asBool(can['pause']),
      canResume: asBool(can['resume']),
      canDelete: asBool(can['delete']),
    );
  }

  /// The part of [json] that a list shows and the phone may keep: not who it is paid to.
  static Json forPhone(Json json) => {
    for (final MapEntry(:key, :value) in json.entries)
      if (key != 'contact' && key != 'can') key: value,
  };

  final String id;
  final ScheduledKind kind;
  final FlowDirection direction;
  final String title;
  final Money amount;

  /// [amount] is only the usual one.
  final bool isEstimate;
  final ScheduledAccount account;
  final ScheduledCategory? category;
  final ContactSummary? contact;
  final Schedule schedule;

  /// Null when no day is left.
  final String? nextOn;
  final PostingMode mode;
  final ScheduledStatus status;

  /// Only the user sees it, because its account is private.
  final bool isPrivate;
  final bool canUpdate;
  final bool canPause;
  final bool canResume;
  final bool canDelete;

  bool get isActive => status == ScheduledStatus.active;
}

/// What became of one day. Its [name] is the API's value.
enum OccurrenceStatus {
  upcoming,
  due,
  overdue,
  posted,
  skipped;

  /// One the app does not know says nothing about itself.
  static OccurrenceStatus parse(Object? value) => values.asNameMap()[value] ?? upcoming;
}

/// Why the API could not record a day by itself. Its [api] is the API's value.
enum OccurrenceProblem {
  rateMissing('rate_missing'),
  accountArchived('account_archived'),
  categoryArchived('category_archived'),
  contactArchived('contact_archived'),
  memberLeft('member_left'),
  other('other');

  const OccurrenceProblem(this.api);

  static OccurrenceProblem? parse(Object? value) =>
      value == null ? null : values.firstWhere((problem) => problem.api == value, orElse: () => other);

  final String api;
}

typedef OccurrenceItem = ({
  String id,
  FlowDirection direction,
  String title,
  bool isEstimate,
  ScheduledAccount account,
});

/// The transaction of a day: recorded, or waiting for approval.
typedef OccurrenceEntry = ({String id, TransactionStatus status, String accountId, Money amount, String occurredOn});

/// One day of something that repeats.
class Occurrence {
  const Occurrence({
    required this.id,
    required this.item,
    required this.dueOn,
    required this.amount,
    required this.status,
    this.problem,
    this.entry,
    this.isHidden = false,
    this.canConfirm = false,
    this.canSkip = false,
    this.canReopen = false,
  });

  factory Occurrence.fromJson(Json json) {
    final item = asJson(json['item']);
    final entry = asJson(json['transaction']);
    final can = asJson(json['can']);
    return Occurrence(
      id: asString(json['id']),
      item: (
        id: asString(item['id']),
        direction: FlowDirection.values.asNameMap()[item['direction']] ?? FlowDirection.outflow,
        title: asString(item['title']),
        isEstimate: asBool(item['amount_is_estimate']),
        account: _account(item['account']),
      ),
      dueOn: asString(json['due_on']),
      amount: Money.fromJson(asJson(json['amount'])),
      status: OccurrenceStatus.parse(json['status']),
      problem: OccurrenceProblem.parse(json['problem']),
      entry: entry.isEmpty
          ? null
          : (
              id: asString(entry['id']),
              status: TransactionStatus.parse(entry['status']),
              accountId: asString(entry['account_id']),
              amount: Money.fromJson(asJson(entry['amount'])),
              occurredOn: asString(entry['occurred_on']),
            ),
      isHidden: asBool(json['transaction_is_hidden']),
      canConfirm: asBool(can['confirm']),
      canSkip: asBool(can['skip']),
      canReopen: asBool(can['reopen']),
    );
  }

  /// The part of [json] that a list shows and the phone may keep. Nothing can be answered without the API.
  static Json forPhone(Json json) => {
    for (final MapEntry(:key, :value) in json.entries)
      if (key != 'can') key: value,
  };

  final String id;
  final OccurrenceItem item;

  /// `YYYY-MM-DD`.
  final String dueOn;

  /// The plan.
  final Money amount;
  final OccurrenceStatus status;
  final OccurrenceProblem? problem;
  final OccurrenceEntry? entry;

  /// It was recorded in an account the user does not see.
  final bool isHidden;
  final bool canConfirm;
  final bool canSkip;
  final bool canReopen;

  /// Its day has come and nobody said what happened.
  bool get isWaiting => status == OccurrenceStatus.due || status == OccurrenceStatus.overdue;

  /// Nobody decided about it yet.
  bool get isOpen => isWaiting || status == OccurrenceStatus.upcoming;

  /// What really moved, or the plan.
  Money get moved => entry?.amount ?? amount;

  /// [moved] is only the usual amount.
  bool get isGuess => item.isEstimate && !isHidden && status != OccurrenceStatus.posted;
}

/// The next days of a plan, before it is saved.
class SchedulePreview {
  const SchedulePreview({required this.days, this.count, this.lastOn});

  factory SchedulePreview.fromJson(Json json) => SchedulePreview(
    days: asStringList(json['days']),
    count: asIntOrNull(json['count']),
    lastOn: asStringOrNull(json['last_on']),
  );

  final List<String> days;

  /// How many there are in all, when it ends; in [restOf] how many are still to come.
  final int? count;
  final String? lastOn;

  /// What is still to come of an item that keeps the days of [plan]. The answer is counted from the very first day, and
  /// names every day from today on, also those that were recorded ahead. Null when it cannot be told.
  SchedulePreview? restOf(Schedule plan) {
    final Schedule(:continuesOn, lastOn: before) = plan;
    bool isLeft(String day) =>
        continuesOn != null ? day.compareTo(continuesOn) >= 0 : before == null || day.compareTo(before) > 0;
    final left = [...days.where(isLeft)];
    if (left.isEmpty && days.isNotEmpty && (lastOn == null || isLeft(lastOn!))) {
      // There are more than the answer names.
      if (continuesOn == null) return null;
      left.add(continuesOn);
    }
    if (left.isEmpty) return const SchedulePreview(days: []);
    return SchedulePreview(
      days: left,
      count: count == null ? null : count! - plan.numberOf(left.first),
      lastOn: lastOn,
    );
  }
}
