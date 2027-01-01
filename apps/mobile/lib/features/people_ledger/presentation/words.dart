import '../../../app/app_strings.dart';
import '../../../core/api/api_failure.dart';
import '../../../core/money/money.dart';
import '../../../core/money/money_formatter.dart';
import '../../../core/widgets/widgets.dart' show failureMessage, formatIsoDay;
import '../../contacts/contacts_feature.dart' show DueDirection, DueKind;
import '../../projects/projects_feature.dart' show counted, isolate;
import '../../transactions/transactions_feature.dart' show isLost, mayBeRecorded;
import '../domain/people.dart';

/// The story behind an open amount in one line, the same in the lists and on the home page. Where all of it is of one
/// currency, that one stands beside the amount that is left, and the story does without.
String storyOf(AppStrings strings, MoneyFormatter formatter, PersonSide row) {
  final (person: _, :direction, :side) = row;
  final only = side.amounts.length == 1 ? side.amounts.first.remaining.currency : null;
  String amount(Money money) =>
      isolate(money.currency == only ? formatter.parts(money).number : formatter.format(money));

  String ofLoan(Money of, Money settled) => strings.t(
    'people.story.${direction == DueDirection.receivable ? 'lent' : 'borrowed'}${settled.amount == 0 ? '' : '_part'}',
    {'amount': amount(of), 'paid': amount(settled)},
  );

  // Several loans read as one, but only when these are all there is.
  if (only != null && side.count == side.dues.length && side.dues.every((due) => due.kind == DueKind.loan)) {
    return ofLoan(side.amounts.first.amount, side.amounts.first.settled);
  }
  final named = [
    for (final due in side.dues.take(side.count > 2 ? 1 : 2))
      if (due.kind == DueKind.loan)
        ofLoan(due.amount, due.settled)
      else if (due.settled.amount == 0)
        isolate(due.title)
      else
        strings.t('people.story.other_part', {'title': isolate(due.title), 'paid': amount(due.settled)}),
  ];
  final more = side.count - named.length;
  return [...named, if (more > 0) counted(strings, 'people.story.more', more)].join(strings.t('common.list_separator'));
}

/// Until when it should be paid back, or null where no day was agreed.
String? dayWords(AppStrings strings, BalanceSide side) => side.dueOn == null
    ? null
    : strings.t(side.isOverdue ? 'people.was_by' : 'people.by', {'date': formatIsoDay(strings, side.dueOn!)});

/// The sentence for [error], about a loan. After a lost answer to a write nobody knows what became of it.
String peopleFailureMessage(AppStrings strings, Object error, {bool isWrite = false}) {
  if (isWrite && isLost(error)) return strings.t('contacts.error.maybe_done');
  // A field no form shows by itself: its own message says more than "check what you entered".
  if (error is ValidationFailure && error.fields.isNotEmpty) return error.first(error.fields.keys.first)!;
  final key = switch (error is ApiFailure ? error.code : '') {
    'loan_needs_approval' => 'people.error.needs_approval',
    'loan_transaction_hidden' => 'people.error.transaction_hidden',
    'due_has_payments' => 'people.loan.cancel.not.paid',
    'due_busy' => 'dues.error.busy',
    'exchange_rate_missing' => 'transactions.rate_needed',
    'amount_out_of_range' => 'amount.too_large',
    'balance_out_of_range' => 'transactions.error.balance',
    'idempotency_in_progress' => 'dues.error.in_progress',
    'idempotency_key_reused' => 'people.lend.unsure.stuck',
    _ => null,
  };
  return key == null ? failureMessage(strings, error) : strings.t(key);
}

/// What to tell somebody who left the form before [failure] came. The next form sends anew, so it never promises that a
/// second try is safe.
String leftLoanMessage(AppStrings strings, ApiFailure failure) => mayBeRecorded(failure)
    ? strings.t('people.lend.unsure.stuck')
    : strings.t('leave.not_saved', {'reason': peopleFailureMessage(strings, failure)});
