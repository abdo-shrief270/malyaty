import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:lucide_icons_flutter/lucide_icons.dart';
import 'package:material_ui/material_ui.dart';

import '../../../app/app_strings.dart';
import '../../../core/money/money_formatter.dart';
import '../../../core/session/session_providers.dart';
import '../../../core/widgets/widgets.dart';
import '../../transactions/transactions_feature.dart' show LoadError, RecordRow, todayOnPhone;
import '../domain/invoice.dart';
import 'invoice_form_screen.dart';
import 'invoice_screen.dart';
import 'invoices_screen.dart';
import 'invoicing_providers.dart';
import 'parts.dart';

/// The home widget `invoices_unpaid`: what clients owe on invoices, and the ones whose day comes first.
class UnpaidInvoices extends ConsumerWidget {
  const UnpaidInvoices({super.key});

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final loaded = ref.watch(unpaidInvoicesProvider);
    final feed = loaded.value;
    // Neither figures nor a reason: the API has no data for it, so nothing is claimed.
    if (loaded.hasValue && feed == null) return const SizedBox.shrink();
    final canCreate = ref.watch(canProvider('invoicing.create'));
    final isEmpty = feed?.items.isEmpty ?? true;
    return Column(
      key: const Key('invoices-unpaid'),
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        SectionTitle(
          title: context.t('invoices.widget.title'),
          actionLabel: isEmpty ? null : context.t('invoices.work.see_all'),
          onAction: isEmpty ? null : () => openInvoices(context, show: InvoiceShow.waiting),
        ),
        const SizedBox(height: AppSpacing.sm),
        if (feed == null)
          loaded.hasError
              ? LoadError(loaded.error!, onRetry: () => ref.invalidate(unpaidLoaderProvider))
              : const LoadingBlocks(rows: 3)
        else if (isEmpty)
          EmptyState(
            message: context.t('invoices.widget.empty'),
            actionLabel: canCreate ? context.t('invoices.add') : null,
            actionIcon: LucideIcons.plus,
            onAction: canCreate ? () => writeInvoice(context) : null,
          )
        else
          AppListCard(
            children: [
              if (feed.totals case final totals?) _Sum(totals),
              for (final invoice in feed.items) _Row(invoice),
            ],
          ),
      ],
    );
  }
}

class _Sum extends ConsumerWidget {
  const _Sum(this.totals);

  final InvoiceTotals totals;

  @override
  Widget build(BuildContext context, WidgetRef ref) => Container(
    padding: const EdgeInsetsDirectional.all(AppSpacing.cardPadding),
    alignment: AlignmentDirectional.centerStart,
    child: Column(
      crossAxisAlignment: CrossAxisAlignment.start,
      children: [
        MoneyText(totals.open, key: const Key('unpaid-open'), sign: MoneySign.none, style: AppText.statFigure),
        if (totals.overdue.amount != 0)
          Text(
            context.t('invoices.widget.late', {'amount': ref.watch(moneyFormatterProvider).format(totals.overdue)}),
            key: const Key('unpaid-late'),
            style: AppText.status.copyWith(color: AppColors.attention),
          ),
        ConversionNote(totals),
      ],
    ),
  );
}

/// What is left of one invoice, and until when.
class _Row extends ConsumerWidget {
  const _Row(this.invoice);

  final Invoice invoice;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final strings = context.strings;
    final dueOn = invoice.dueOn;
    final (status, color) = switch (invoice) {
      Invoice(isOverdue: true) when dueOn != null => (strings.lateBy(dueOn, todayOnPhone(ref)), AppColors.attention),
      Invoice(status: InvoiceStatus.partial) => (
        strings.t('invoices.of', {'amount': ref.watch(moneyFormatterProvider).format(invoice.total)}),
        AppColors.muted,
      ),
      _ => (null, AppColors.muted),
    };
    return RecordRow(
      key: ValueKey('unpaid-${invoice.id}'),
      title: invoice.contact.name,
      onTap: () => openInvoice(context, invoice.id),
      amount: Column(
        crossAxisAlignment: CrossAxisAlignment.end,
        mainAxisSize: MainAxisSize.min,
        children: [
          MoneyText(invoice.remaining, sign: MoneySign.none),
          if (status != null)
            Text(
              status,
              style: AppText.status.copyWith(color: color),
              textAlign: TextAlign.end,
            ),
        ],
      ),
      lines: [if (dueOn != null) Text(strings.dueWords(invoice), style: AppText.caption)],
    );
  }
}
