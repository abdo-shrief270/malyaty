import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';

import '../../../app/app_strings.dart';
import '../../../core/money/money_formatter.dart';
import '../../../core/session/session_providers.dart';
import '../../../core/widgets/widgets.dart';
import '../../holdings/holdings_feature.dart' show weightWords;
import '../../people_ledger/people_ledger_feature.dart' show FactRow;
import '../../transactions/transactions_feature.dart' show openTransaction;
import '../domain/zakat.dart';

/// The refusals of zakat.yaml in the words of the app.
const zakatCodes = {
  'metal_price_missing': 'zakat.error.no_price',
  'zakat_has_payments': 'zakat.error.has_payments',
  'zakat_nothing_left': 'zakat.error.nothing_left',
};

/// May record that they paid: a payment is an expense of an account.
final mayPayZakatProvider = Provider<bool>(
  (ref) => const ['zakat.create', 'transactions.create', 'accounts.view'].every((one) => ref.watch(canProvider(one))),
);

/// `1 Ramadan 1448`
String hijriWords(AppStrings strings, HijriDay hijri) => strings.t('zakat.hijri.date', {
  'day': hijri.day,
  'month': strings.t('zakat.hijri.months.${hijri.month}'),
  'year': hijri.year,
});

/// [day] in the calendar somebody goes by, and in the other one.
String bothWords(AppStrings strings, String day, ZakatCalendar calendar, HijriDay? hijri) {
  final date = formatIsoDay(strings, day);
  return calendar == ZakatCalendar.hijri && hijri != null
      ? strings.t('zakat.hijri.both', {'hijri': hijriWords(strings, hijri), 'date': date})
      : date;
}

/// What a line of what counts is called.
String groupWords(AppStrings strings, ZakatGroup group) => switch (group) {
  ZakatGroup(kind: 'accounts') => strings.t('worth.accounts'),
  ZakatGroup(kind: 'receivables') => strings.t('zakat.receivables'),
  ZakatGroup(kind: 'gold', :final grams?) => strings.t('zakat.gold', {'weight': weightWords(strings, grams)}),
  ZakatGroup(:final kind, :final count) => strings.t(
    kind != 'gold' && count == 1 ? 'worth.types.$kind' : 'worth.types_many.$kind',
  ),
};

/// `paid January 10, 2027`, or that it waits for an approval.
String paidWords(AppStrings strings, ZakatPayment payment) => strings.t(
  payment.counts ? 'zakat.before.paid' : 'zakat.before.waits',
  {'date': formatIsoDay(strings, payment.day)},
);

/// A payment leads to its transaction: to cancel that is how it is taken back.
VoidCallback? toPayment(BuildContext context, WidgetRef ref, ZakatPayment payment) =>
    payment.transactionId == null || !ref.watch(canProvider('transactions.view'))
    ? null
    : () => openTransaction(context, payment.transactionId!);

/// What was paid of one year.
class ZakatPayments extends ConsumerWidget {
  const ZakatPayments(this.payments, {super.key});

  final List<ZakatPayment> payments;

  @override
  Widget build(BuildContext context, WidgetRef ref) => AppListCard(
    children: [
      for (final payment in payments)
        FactRow(
          key: ValueKey('payment-${payment.id}'),
          label: paidWords(context.strings, payment),
          value: MoneyText(payment.amount),
          onTap: toPayment(context, ref, payment),
        ),
    ],
  );
}

/// How much of [money] is meant, in a sentence.
String moneyWords(WidgetRef ref, Money money) => ref.watch(moneyFormatterProvider).format(money);
