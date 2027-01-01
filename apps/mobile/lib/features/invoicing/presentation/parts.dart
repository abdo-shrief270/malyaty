import 'dart:async';

import 'package:flutter/services.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:lucide_icons_flutter/lucide_icons.dart';
import 'package:material_ui/material_ui.dart';

import '../../../app/app_strings.dart';
import '../../../core/api/api_failure.dart';
import '../../../core/money/money_formatter.dart';
import '../../../core/widgets/widgets.dart';
import '../../projects/projects_feature.dart' show isolate;
import '../../projects/projects_feature.dart' as work show counted;
import '../../transactions/transactions_feature.dart' show RecordRow, isLost, mayBeRecorded, partError, todayOnPhone;
import '../domain/draft.dart' show daysBetween;
import '../domain/invoice.dart';

// ---------------------------------------------------------------------------------------------------------------
// Words

extension InvoiceWords on AppStrings {
  /// Arabic counts one, two, 3 to 10 and 11 and more each its own way.
  String counted(String key, int count, [Map<String, Object?> params = const {}]) =>
      work.counted(this, key, count, params);

  /// `December 31, 2026` and `31 ديسمبر 2026`, as the PDF writes a day.
  String longDay(String day) {
    final date = DateTime.tryParse(day);
    if (date == null) return day;
    return t('invoices.sheet.day', {'day': date.day, 'month': t('invoices.month.${date.month}'), 'year': date.year});
  }

  String invoiceName(Invoice invoice) => invoice.number == null ? t('invoices.draft') : isolate(invoice.number!);

  /// `3 days late`
  String lateBy(String dueOn, String today) {
    final days = daysBetween(dueOn, today);
    return counted('invoices.days_late', days < 1 ? 1 : days);
  }

  /// `due Jan 14, 2027`
  String dueWords(Invoice invoice) => t(invoice.isOverdue ? 'invoices.work.was_due_on' : 'invoices.work.due_on', {
    'date': formatIsoDay(this, invoice.dueOn!),
  });
}

/// How far an invoice is, in a few words: the same in the list, on the home page and on its own page.
({String text, Color color}) statusWords(AppStrings strings, MoneyFormatter formatter, Invoice invoice, String today) {
  ({String text, Color color}) plain(String key, Color color) =>
      (text: strings.t('invoices.status.$key'), color: color);
  return switch (invoice.status) {
    InvoiceStatus.draft => plain('draft', AppColors.muted),
    InvoiceStatus.cancelled => plain('void', AppColors.muted),
    InvoiceStatus.paid => plain('paid', AppColors.positive),
    _ when invoice.isOverdue && invoice.dueOn != null => (
      text: strings.lateBy(invoice.dueOn!, today),
      color: AppColors.attention,
    ),
    InvoiceStatus.partial => (
      text: strings.t('invoices.status.left', {'amount': formatter.format(invoice.remaining)}),
      color: AppColors.primary,
    ),
    InvoiceStatus.sent => plain(invoice.lastSentAt == null ? 'issued' : 'sent', AppColors.primary),
  };
}

// ---------------------------------------------------------------------------------------------------------------
// What goes wrong

/// The app's own sentence for the refusal [code]. Null for one whose message says enough.
String? _refusal(AppStrings strings, String code) => switch (code) {
  'work_already_invoiced' => strings.t('invoices.error.work_already_invoiced'),
  'milestone_has_payments' => strings.t('invoices.error.milestone_has_payments'),
  'invoice_not_draft' => strings.t('invoices.error.invoice_not_draft'),
  'invoice_is_draft' => strings.t('invoices.error.invoice_is_draft'),
  'invoice_is_void' => strings.t('invoices.error.invoice_is_void'),
  'invoice_total_zero' => strings.t('invoices.error.invoice_total_zero'),
  'email_not_verified' => strings.t('invoices.error.email_not_verified'),
  // It cannot be cancelled while something of it is paid.
  'due_has_payments' => strings.t('invoices.one.cancel.refused'),
  'due_cancelled' => strings.t('invoices.error.invoice_is_void'),
  'due_over_settled' => strings.t('dues.error.over_settled'),
  'due_currency_mismatch' => strings.t('dues.error.currency'),
  'contact_is_archived' => strings.t('dues.error.contact_archived'),
  'due_busy' => strings.t('dues.error.busy'),
  'exchange_rate_missing' => strings.t('transactions.rate_needed'),
  'amount_out_of_range' => strings.t('invoices.form.missing.large'),
  'balance_out_of_range' => strings.t('transactions.error.balance'),
  'idempotency_in_progress' || 'idempotency_key_reused' => strings.t('invoices.lost.change'),
  _ => null,
};

/// The sentence for [error]. After a write nobody knows the end of, it says that instead of "try again".
String invoiceFailureMessage(AppStrings strings, Object error, {bool written = true}) {
  if (written && isLost(error)) return strings.t('invoices.lost.change');
  // A field no form shows by itself: its own message says more than "check what you entered".
  if (error is ValidationFailure && error.fields.isNotEmpty) return error.first(error.fields.keys.first)!;
  return (error is ApiFailure ? _refusal(strings, error.code) : null) ?? failureMessage(strings, error);
}

/// The sentence under a form for [error]. When one of the form's [fields] says it already, it sends the person there:
/// the field may be out of sight.
class InvoiceError extends StatelessWidget {
  const InvoiceError(this.error, {super.key, this.fields = const [], this.message});

  final Object? error;
  final List<String> fields;

  /// Instead of the usual sentence.
  final String? message;

  @override
  Widget build(BuildContext context) {
    final error = this.error;
    if (error == null) return const SizedBox.shrink();
    final isInField = fields.any((field) => partError(error, field) != null);
    return Padding(
      padding: const EdgeInsetsDirectional.only(bottom: AppSpacing.md),
      child: Semantics(
        liveRegion: true,
        child: Text(
          message ?? (isInField ? context.t('error.validation') : invoiceFailureMessage(context.strings, error)),
          key: const Key('form-error'),
          style: AppText.body.copyWith(color: AppColors.danger),
        ),
      ),
    );
  }
}

// ---------------------------------------------------------------------------------------------------------------
// Fields

/// Like `AppTextField`, over several lines.
class LongField extends StatelessWidget {
  const LongField({
    super.key,
    required this.label,
    required this.controller,
    required this.maxLength,
    this.lines = 2,
    this.error,
    this.hint,
    this.enabled = true,
    this.autofocus = false,
    this.direction,
    this.onChanged,
  });

  final String label;
  final TextEditingController controller;

  /// Of what is typed, when it is in another language than the app.
  final TextDirection? direction;

  /// The longest text the API takes.
  final int maxLength;

  /// How many are seen before anything is typed.
  final int lines;
  final String? error;
  final String? hint;
  final bool enabled;
  final bool autofocus;
  final ValueChanged<String>? onChanged;

  @override
  Widget build(BuildContext context) => Column(
    crossAxisAlignment: CrossAxisAlignment.start,
    mainAxisSize: MainAxisSize.min,
    children: [
      Padding(
        padding: const EdgeInsetsDirectional.only(start: AppSpacing.xs, bottom: 6),
        child: Text(
          label,
          style: AppText.caption.copyWith(color: AppColors.ink, fontWeight: FontWeight.w600),
        ),
      ),
      TextField(
        controller: controller,
        enabled: enabled,
        autofocus: autofocus,
        minLines: lines,
        maxLines: lines + 4,
        keyboardType: TextInputType.multiline,
        inputFormatters: [LengthLimitingTextInputFormatter(maxLength)],
        onChanged: onChanged,
        textDirection: direction,
        style: AppText.body,
        decoration: InputDecoration(hintText: hint, errorText: error, errorMaxLines: 3),
      ),
    ],
  );
}

// ---------------------------------------------------------------------------------------------------------------
// Rows and figures

/// An invoice in a list: who it is for, its number with the day that counts, what it is about and how far it is.
class InvoiceRow extends ConsumerWidget {
  const InvoiceRow({super.key, required this.invoice, required this.onTap, this.withClient = true});

  final Invoice invoice;
  final VoidCallback onTap;

  /// False on a page that is about one client's work: the number leads the row there.
  final bool withClient;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final strings = context.strings;
    final isCancelled = invoice.status == InvoiceStatus.cancelled;
    final status = statusWords(strings, ref.watch(moneyFormatterProvider), invoice, todayOnPhone(ref));
    final day = invoice.status.isOwed
        ? (invoice.dueOn == null ? null : strings.dueWords(invoice))
        : invoice.isDraft || invoice.issuedOn == null
        ? null
        : formatIsoDay(strings, invoice.issuedOn!);
    final caption = [if (withClient) strings.invoiceName(invoice), ?day].join(' · ');
    return RecordRow(
      title: withClient ? invoice.contact.name : strings.invoiceName(invoice),
      faded: isCancelled,
      onTap: onTap,
      amount: Column(
        crossAxisAlignment: CrossAxisAlignment.end,
        mainAxisSize: MainAxisSize.min,
        children: [
          MoneyText(
            invoice.total,
            sign: MoneySign.none,
            style: isCancelled
                ? AppText.rowAmount.copyWith(color: AppColors.muted, decoration: TextDecoration.lineThrough)
                : AppText.rowAmount,
          ),
          Text(
            status.text,
            style: AppText.status.copyWith(color: status.color),
            textAlign: TextAlign.end,
          ),
        ],
      ),
      lines: [if (caption.isNotEmpty) Text(caption, style: AppText.caption)],
    );
  }
}

/// Says what a total in the base currency leaves out or was converted for. Shows nothing for a plain one.
class ConversionNote extends ConsumerWidget {
  const ConversionNote(this.totals, {super.key});

  final InvoiceTotals totals;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    if (!totals.isConverted && totals.unconverted.isEmpty) return const SizedBox.shrink();
    final formatter = ref.watch(moneyFormatterProvider);
    return Padding(
      padding: const EdgeInsetsDirectional.only(top: AppSpacing.sm, start: AppSpacing.xs),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          if (totals.isConverted) Text(context.t('balance.converted'), style: AppText.caption),
          if (totals.unconverted.isNotEmpty)
            Text(
              context.t('balance.unconverted', {
                'currencies': totals.unconverted.map(formatter.currencyLabel).join(context.t('common.list_separator')),
              }),
              style: AppText.status.copyWith(color: AppColors.attention),
            ),
        ],
      ),
    );
  }
}

/// An icon in a quiet circle, at the start of a row.
class RoundMark extends StatelessWidget {
  const RoundMark(this.icon, {super.key});

  final IconData icon;

  @override
  Widget build(BuildContext context) => ExcludeSemantics(
    child: Container(
      width: 40,
      height: 40,
      decoration: const BoxDecoration(color: AppColors.ground, shape: BoxShape.circle),
      child: Icon(icon, size: 20, color: AppColors.ink),
    ),
  );
}

// ---------------------------------------------------------------------------------------------------------------
// Forms

/// Which sentence of [words] says what may have become of something after [failure].
String unsureKey(String words, ApiFailure failure, {required bool isStuck}) => isStuck
    ? '$words.stuck'
    : failure.code == 'idempotency_in_progress'
    ? '$words.running'
    : '$words.lost';

/// What to tell somebody who left the form before [failure] came. The next form sends anew, so it never promises that a
/// second try is safe.
String leftMessage(AppStrings strings, ApiFailure failure) => mayBeRecorded(failure)
    ? strings.t('invoices.lost.change')
    : strings.t('leave.not_saved', {'reason': invoiceFailureMessage(strings, failure)});

/// To what is wrong, or to what is said at the top of a form.
void scrollToTop(BuildContext context) {
  final scroll = PrimaryScrollController.maybeOf(context);
  if (scroll?.hasClients ?? false) {
    unawaited(scroll!.animateTo(0, duration: const Duration(milliseconds: 200), curve: Curves.easeOut));
  }
}

/// Folds what is seldom needed in and out.
class MoreDetails extends StatelessWidget {
  const MoreDetails({super.key, required this.isOpen, required this.onTap});

  final bool isOpen;
  final VoidCallback onTap;

  @override
  Widget build(BuildContext context) => Align(
    alignment: AlignmentDirectional.centerStart,
    child: AppButton(
      label: context.t(isOpen ? 'transactions.less' : 'transactions.more'),
      kind: AppButtonKind.text,
      icon: isOpen ? LucideIcons.chevronUp : LucideIcons.chevronDown,
      expand: false,
      onPressed: onTap,
    ),
  );
}

/// Buttons beside each other, or under each other where their words need the room.
class SideBySide extends StatelessWidget {
  const SideBySide({super.key, required this.children});

  final List<Widget> children;

  @override
  Widget build(BuildContext context) => LayoutBuilder(
    builder: (context, constraints) => constraints.maxWidth / MediaQuery.textScalerOf(context).scale(1) >= 300
        ? Row(
            spacing: AppSpacing.sm,
            children: [for (final child in children) Expanded(child: child)],
          )
        : Column(spacing: AppSpacing.sm, children: children),
  );
}
