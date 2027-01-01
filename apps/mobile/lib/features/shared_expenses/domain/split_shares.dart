import '../../../core/api/json.dart';
import '../../contacts/contacts_feature.dart' show ContactSummary;
import 'division.dart';
import 'shared_expense.dart';

/// One of those who share a cost, while it is being split.
class SplitPerson {
  SplitPerson(this.contact, {this.amount, this.percent = '', this.due});

  /// Null for whoever paid.
  final ContactSummary? contact;

  /// Their part by amount, in minor units. Null while nothing that is an amount is typed.
  int? amount;

  /// Their part by percent, as it is typed.
  String percent;

  /// What they owe already, of a split that is changed.
  final ShareDue? due;

  int? get hundredths => readPercent(percent);
}

/// What is wrong with the part of one of them.
enum ShareProblem {
  /// Nothing is typed.
  part,

  /// What is typed is no percentage.
  percent,

  /// It comes to nothing.
  zero,
}

/// Who shares a cost, and what each part comes to while it is typed. The own part is what the others leave, so the parts
/// always add up; split equally, it is a part like the others.
class SplitShares {
  SplitShares([SharedExpense? split]) : method = split?.method ?? SplitMethod.equal {
    // In the order of the API: which part gets what is left over depends on it.
    final known = [
      for (final share in split?.shares ?? const <Share>[])
        SplitPerson(
          share.contact,
          amount: share.amount.amount,
          percent: percentText(readPercent(share.percent ?? '') ?? 0).replaceFirst(RegExp(r'^0$'), ''),
          due: share.due,
        ),
    ];
    final hasOwn = known.any((one) => one.contact == null);
    _withMe = split == null || hasOwn;
    people = [if (!hasOwn) SplitPerson(null), ...known];
    _start = _state;
  }

  SplitMethod method;
  late final List<SplitPerson> people;

  /// Whoever paid takes a part when it is split equally: a split from elsewhere may be without.
  late bool _withMe;
  late final String _start;

  /// In minor units. Null while nobody knows it.
  int? total;

  /// What the amounts are in. In another one the same minor units are another amount, so they are typed again. A field that
  /// is on the screen reads its digits again by itself.
  String? _currency;

  set currency(String now) {
    if (_currency != null && _currency != now) {
      for (final one in people) {
        one.amount = null;
      }
    }
    _currency = now;
  }

  /// The API takes no more parts.
  static const most = 50;

  Iterable<SplitPerson> get others => people.where((one) => one.contact != null);
  bool get isFull => people.length >= most;

  /// Whoever paid is left out, and can be counted in.
  bool get isWithoutMe => method == SplitMethod.equal && !_withMe;
  void countMe() => _withMe = true;

  int get _takenPercent => others.fold(0, (sum, one) => sum + (one.hundredths ?? 0));
  int get _takenAmount => others.fold(0, (sum, one) => sum + (one.amount ?? 0));

  /// The others take more than there is.
  bool get isOver => switch (method) {
    SplitMethod.equal => false,
    SplitMethod.exact => total != null && _takenAmount > total!,
    SplitMethod.percent => _takenPercent > wholePercent,
  };

  List<int> get _weights => [
    for (final one in people)
      switch (method) {
        SplitMethod.equal => one.contact != null || _withMe ? 1 : 0,
        _ when one.contact != null => one.hundredths ?? 0,
        _ => (wholePercent - _takenPercent).clamp(0, wholePercent),
      },
  ];

  /// What each of them pays, in the order of [people]. Null while that cannot be said.
  List<int?> get parts {
    final all = total;
    if (all == null || all <= 0 || isOver) {
      return [
        for (final one in people)
          method == SplitMethod.exact
              ? one.contact == null
                    ? null
                    : one.amount
              : null,
      ];
    }
    if (method != SplitMethod.exact) return divideAmount(all, _weights);
    return [for (final one in people) one.contact == null ? all - _takenAmount : one.amount];
  }

  int? partOf(SplitPerson one) => parts[people.indexOf(one)];
  int? get ownPart => parts[people.indexWhere((one) => one.contact == null)];
  int? get othersPart => ownPart == null ? null : total! - ownPart!;

  /// Another way to split starts with what stood there before.
  void setMethod(SplitMethod now) {
    if (now == method) return;
    final amounts = parts;
    final percents = divideAmount(
      wholePercent,
      method == SplitMethod.exact ? [for (final part in amounts) part ?? 0] : _weights,
    );
    final isBlank = others.every((one) => now == SplitMethod.exact ? one.amount == null : one.percent.trim().isEmpty);
    if (isBlank) {
      for (final (at, one) in people.indexed) {
        if (one.contact == null) continue;
        if (now == SplitMethod.exact) one.amount = amounts[at] == 0 ? null : amounts[at];
        if (now == SplitMethod.percent) one.percent = percents[at] == 0 ? '' : percentText(percents[at]);
      }
    }
    method = now;
    if (now != SplitMethod.equal) _withMe = true;
  }

  bool has(String contactId) => people.any((one) => one.contact?.id == contactId);
  void add(ContactSummary contact) => people.add(SplitPerson(contact));
  void remove(SplitPerson one) => people.remove(one);

  ShareProblem? problemOf(SplitPerson one) {
    if (one.contact == null) return null;
    if (method == SplitMethod.exact && one.amount == null) return ShareProblem.part;
    if (method == SplitMethod.percent && one.hundredths == null) {
      return one.percent.trim().isEmpty ? ShareProblem.part : ShareProblem.percent;
    }
    return !isOver && partOf(one) == 0 ? ShareProblem.zero : null;
  }

  // What the API gets ------------------------------------------------------------------------------------------------

  List<SplitPerson> get _sent => [
    for (final one in people)
      if (one.contact != null || !isWithoutMe) one,
  ];

  List<Json> input(String currency) => [
    for (final one in _sent)
      {
        'contact_id': one.contact?.id,
        if (method == SplitMethod.exact) 'amount': {'amount': partOf(one) ?? 0, 'currency': currency},
        if (method == SplitMethod.percent) 'percent': percentText(_weights[people.indexOf(one)]),
      },
  ];

  /// The place the API speaks of one of them by: `shares.1`.
  String fieldOf(SplitPerson one) => 'shares.${_sent.indexOf(one)}';

  String get _state => [
    method.name,
    _withMe,
    for (final one in people)
      (
        one.contact?.id,
        method == SplitMethod.exact && one.contact != null ? one.amount : null,
        method == SplitMethod.percent ? one.percent : null,
      ),
  ].join('|');

  bool get isChanged => _state != _start;

  /// Whether [split] says what stands here.
  bool isIn(SharedExpense split) {
    final wanted = {
      for (final one in people)
        if (one.contact != null || (partOf(one) ?? 0) != 0) '${one.contact?.id} ${partOf(one)}',
    };
    final there = {
      for (final share in split.shares)
        if (share.contact != null || share.amount.amount != 0) '${share.contact?.id} ${share.amount.amount}',
    };
    return split.method == method && wanted.length == there.length && wanted.containsAll(there);
  }
}
