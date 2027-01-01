import 'dart:async';

import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:lucide_icons_flutter/lucide_icons.dart';
import 'package:material_ui/material_ui.dart';

import '../../../app/app_strings.dart';
import '../../../core/api/api_failure.dart';
import '../../../core/money/money_formatter.dart';
import '../../../core/session/session_providers.dart';
import '../../../core/widgets/widgets.dart';
import '../../contacts/contacts_feature.dart' show openDue;
import '../../projects/projects_feature.dart' show isolate, openProject, workOwnerProvider;
import '../../transactions/transactions_feature.dart'
    show
        EyeAction,
        LoadError,
        OfflineNotice,
        OwnerGuard,
        RecordRow,
        TransactionStatus,
        dayName,
        isLost,
        openTransaction,
        todayOnPhone;
import '../domain/draft.dart' show daysBetween;
import '../domain/invoice.dart';
import '../domain/sheet.dart';
import 'invoice_form_screen.dart';
import 'invoice_pdf.dart';
import 'invoice_sheet.dart';
import 'invoicing_providers.dart';
import 'parts.dart';
import 'pay_screen.dart';
import 'send_screen.dart';

/// Opens the invoice [id]. It needs `invoicing.view`. [isReady] when it just got its number and somebody sends it by
/// hand: the page says so and offers the PDF.
Future<void> openInvoice(BuildContext context, String id, {bool isReady = false}) => Navigator.of(context).push(
  MaterialPageRoute<void>(
    builder: (_) => InvoiceScreen(id: id, isReady: isReady),
  ),
);

/// One invoice: who owes what until when, what the client gets, what was paid, and what `can` allows.
class InvoiceScreen extends StatelessWidget {
  const InvoiceScreen({super.key, required this.id, this.isReady = false});

  final String id;
  final bool isReady;

  @override
  Widget build(BuildContext context) => OwnerGuard(
    child: _InvoicePage(id: id, isReady: isReady),
  );
}

class _InvoicePage extends ConsumerStatefulWidget {
  const _InvoicePage({required this.id, required this.isReady});

  final String id;
  final bool isReady;

  @override
  ConsumerState<_InvoicePage> createState() => _InvoicePageState();
}

class _InvoicePageState extends ConsumerState<_InvoicePage> {
  late bool _isReady = widget.isReady;
  bool _busy = false;
  Object? _error;

  InvoiceLoader get _loader => ref.read(invoiceLoaderProvider(widget.id).notifier);

  void _retry() {
    ref
      ..invalidate(invoiceLoaderProvider(widget.id))
      ..invalidate(settingsLoaderProvider);
  }

  Future<void> _send(FullInvoice invoice) async {
    final ready = await sendInvoice(context, invoice.id);
    if (ready != null && mounted) setState(() => _isReady = ready == Sent.byHand);
  }

  Future<void> _edit(FullInvoice invoice) async {
    if (await changeInvoice(context, invoice) == Next.send && mounted) await _send(invoice);
  }

  /// Asks, then does [write]. After a lost answer the API is asked whether it was done: [isDone] tells.
  Future<void> _remove({
    required String title,
    required String message,
    required String confirm,
    required Future<void> Function(InvoicesChanges changes) write,
    required bool Function(FullInvoice? now) isDone,
    required String done,
    String? keep,
    bool closes = false,
  }) async {
    final confirmed = await showAppConfirm(
      context,
      title: title,
      message: message,
      confirmLabel: confirm,
      cancelLabel: keep,
      danger: true,
    );
    if (!confirmed || !mounted) return;
    setState(() {
      _busy = true;
      _error = null;
    });
    // The answer may come after the user left the page or the workspace.
    final messages = LateMessages(context);
    final container = ProviderScope.containerOf(context, listen: false);
    final owner = container.read(workOwnerProvider);
    ApiFailure? failure;
    try {
      await write(ref.read(invoicesChangesProvider.notifier));
    } on ApiFailure catch (caught) {
      failure = caught;
      if (isLost(caught) && mounted) {
        final now = await _loader.look();
        if (mounted && isDone(now)) failure = null;
      }
    }
    if (container.read(workOwnerProvider) != owner) return;
    if (!mounted || !isPageOpen(context)) {
      if (failure is! UnauthenticatedFailure) {
        messages.say(failure == null ? done : leftMessage(messages.strings, failure));
      }
      return;
    }
    setState(() {
      _busy = false;
      _error = failure;
    });
    if (failure?.code == 'due_has_payments') {
      setState(() => _error = null);
      final now = ref.read(invoiceProvider(widget.id)).value?.value;
      if (now != null) await _refuse(now);
      return;
    }
    if (failure != null) return;
    messages.say(done);
    if (closes) closePage(context);
  }

  Future<void> _cancel(FullInvoice invoice) => _remove(
    title: context.t('invoices.one.cancel.title', {'number': isolate(invoice.number!)}),
    message: context.t('invoices.one.cancel.text', {'name': isolate(invoice.contact.name)}),
    confirm: context.t('invoices.one.cancel.action'),
    keep: context.t('invoices.one.cancel.keep'),
    write: (changes) => changes.cancel(invoice.id),
    isDone: (now) => now?.status == InvoiceStatus.cancelled,
    done: context.t('invoices.one.cancel.done', {'number': isolate(invoice.number!)}),
  );

  Future<void> _delete(FullInvoice invoice) => _remove(
    title: context.t('invoices.one.delete.title'),
    message: context.t('invoices.one.delete.text'),
    confirm: context.t('invoices.one.delete.action'),
    write: (changes) => changes.delete(invoice.id),
    isDone: (_) => ref.read(invoiceProvider(widget.id)).error is NotFoundFailure,
    done: context.t('invoices.one.delete.done'),
    closes: true,
  );

  /// It has payments: says what to do about them, and leads there.
  Future<void> _refuse(FullInvoice invoice) async {
    final dueId = invoice.dueId;
    final leads = dueId != null && ref.read(_mayChangePaymentsProvider);
    final go = await showDialog<bool>(
      context: context,
      builder: (context) => AlertDialog(
        title: Text(context.t('invoices.one.cancel.refused_title')),
        content: Text(context.t('invoices.one.cancel.refused')),
        actionsPadding: const EdgeInsetsDirectional.fromSTEB(AppSpacing.lg, 0, AppSpacing.lg, AppSpacing.lg),
        actions: [
          AppButton(
            label: context.t('invoices.one.cancel.keep'),
            kind: leads ? AppButtonKind.text : AppButtonKind.primary,
            expand: false,
            onPressed: () => Navigator.of(context).pop(false),
          ),
          if (leads)
            AppButton(
              key: const Key('refused-payments'),
              label: context.t('invoices.one.payments.change'),
              expand: false,
              onPressed: () => Navigator.of(context).pop(true),
            ),
        ],
      ),
    );
    if ((go ?? false) && mounted) await openDue(context, dueId!);
  }

  @override
  Widget build(BuildContext context) {
    ref.listen(invoiceProvider(widget.id), (before, now) {
      // Deleted by somebody else: the lists behind this screen still name it. Not at once: other providers may be loading
      // again right now for the same reason.
      if (now.error is NotFoundFailure && before?.error is! NotFoundFailure) {
        final changes = ref.read(invoicesChangesProvider.notifier);
        scheduleMicrotask(() => changes.gone(widget.id));
      }
    });
    final loaded = ref.watch(invoiceProvider(widget.id));
    final invoice = loaded.value?.value;
    return AppPage(
      title: switch (invoice) {
        null => context.t('invoices.sheet.label'),
        FullInvoice(:final number?) => isolate(number),
        _ => context.t('invoices.one.draft_title'),
      },
      onRefresh: () => Future.wait([_loader.refresh(), ref.read(settingsLoaderProvider.notifier).refresh()]),
      actions: [if (invoice != null) const EyeAction()],
      bottom: invoice == null ? null : _main(context, invoice),
      children: switch (loaded) {
        AsyncValue(value: (:final value, :final stale)) => [
          // In one piece: what is scrolled away stays as it is.
          Column(
            crossAxisAlignment: CrossAxisAlignment.stretch,
            children: _content(context, value, stale: stale),
          ),
        ],
        AsyncValue(error: NotFoundFailure()) => [ErrorState(message: context.t('invoices.gone'))],
        AsyncValue(:final error?) => [LoadError(error, onRetry: _retry)],
        _ => const [LoadingBlocks(rows: 3, rowHeight: 120)],
      },
    );
  }

  /// The one thing that is most often done next, under the thumb.
  Widget? _main(BuildContext context, FullInvoice invoice) {
    if (invoice.canPay) {
      return AppButton(
        key: const Key('invoice-pay'),
        label: context.t('invoices.one.pay'),
        icon: LucideIcons.arrowDownLeft,
        onPressed: _busy ? null : () => payInvoice(context, invoice),
      );
    }
    if (invoice.isDraft && invoice.canSend) {
      return AppButton(
        key: const Key('invoice-send'),
        label: context.t('invoices.form.review'),
        icon: LucideIcons.send,
        onPressed: _busy ? null : () => _send(invoice),
      );
    }
    return null;
  }

  List<Widget> _content(BuildContext context, FullInvoice invoice, {required bool stale}) {
    final settings = ref.watch(invoiceSettingsProvider).value?.value;
    final today = todayOnPhone(ref);
    return [
      if (stale) OfflineNotice(onRetry: () => unawaited(_loader.refresh())),
      // One that was cancelled since is not sent any more.
      if (_isReady && !invoice.isDraft && invoice.status != InvoiceStatus.cancelled) ...[
        _Ready(invoice),
        const SectionGap(),
      ],
      if (invoice.isHeldByStage) ...[
        NoticeCard(
          key: const Key('invoice-held'),
          icon: LucideIcons.flag,
          message: context.t('invoices.send.no_stage'),
        ),
        const SectionGap(),
      ],
      _Hero(invoice, today: today),
      const SectionGap(),
      _actions(context, invoice),
      const SectionGap(),
      InvoiceSheet(SheetData.of(invoice, today: today, settings: settings)),
      const SectionGap(),
      if (invoice.status != InvoiceStatus.cancelled || invoice.payments.isNotEmpty) ...[
        _Payments(invoice),
        const SectionGap(),
      ],
      if (invoice.project case final project?) ...[_ProjectRow(project), const SectionGap()],
      _History(invoice),
      const SectionGap(),
      InvoiceError(_error),
      ..._ends(context, invoice),
    ];
  }

  Widget _actions(BuildContext context, FullInvoice invoice) {
    final buttons = [
      if (invoice.canUpdate)
        AppButton(
          key: const Key('invoice-edit'),
          label: context.t('invoices.form.edit'),
          kind: AppButtonKind.secondary,
          icon: LucideIcons.pencil,
          onPressed: _busy ? null : () => _edit(invoice),
        ),
      if (invoice.canSend && !invoice.isDraft)
        AppButton(
          key: const Key('invoice-send'),
          label: context.t(invoice.lastSentAt == null ? 'invoices.one.send_first' : 'invoices.one.send_again'),
          kind: AppButtonKind.secondary,
          icon: LucideIcons.send,
          onPressed: _busy ? null : () => _send(invoice),
        ),
      PdfButton(key: const Key('invoice-pdf'), invoice: invoice, label: context.t('invoices.one.pdf')),
    ];
    return SideBySide(children: buttons);
  }

  List<Widget> _ends(BuildContext context, FullInvoice invoice) {
    Widget button(String key, String label, IconData icon, VoidCallback onPressed) => AppButton(
      key: Key(key),
      label: context.t(label),
      kind: AppButtonKind.danger,
      icon: icon,
      loading: _busy,
      onPressed: onPressed,
    );
    if (invoice.canDelete) {
      return [button('invoice-delete', 'invoices.one.delete.action', LucideIcons.trash2, () => _delete(invoice))];
    }
    if (invoice.canCancel) {
      return [button('invoice-cancel', 'invoices.one.cancel.action', LucideIcons.ban, () => _cancel(invoice))];
    }
    // Who may send it could cancel it, were it not for the payments.
    if (invoice.canSend && !invoice.isDraft && invoice.hasPayments) {
      return [button('invoice-cancel', 'invoices.one.cancel.action', LucideIcons.ban, () => _refuse(invoice))];
    }
    return const [];
  }
}

/// It got its number, and somebody sends it by hand: the PDF is what they need now.
class _Ready extends StatelessWidget {
  const _Ready(this.invoice);

  final FullInvoice invoice;

  @override
  Widget build(BuildContext context) => Container(
    key: const Key('invoice-ready'),
    padding: const EdgeInsetsDirectional.all(AppSpacing.lg),
    decoration: BoxDecoration(color: AppColors.primarySoft, borderRadius: BorderRadius.circular(AppRadius.tile)),
    child: Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      spacing: AppSpacing.md,
      children: [
        Text(
          context.t('invoices.send.ready', {'number': isolate(invoice.number!)}),
          style: AppText.body.copyWith(color: AppColors.primaryStrong),
        ),
        PdfButton(
          key: const Key('ready-pdf'),
          invoice: invoice,
          label: context.t('invoices.send.open_pdf'),
          kind: AppButtonKind.primary,
        ),
      ],
    ),
  );
}

/// Who owes what, and until when.
class _Hero extends ConsumerWidget {
  const _Hero(this.invoice, {required this.today});

  final FullInvoice invoice;
  final String today;

  String _untilWhen(AppStrings strings, String day) {
    final days = daysBetween(today, day);
    final date = {'date': formatIsoDay(strings, day)};
    if (days == 0) return strings.t('invoices.one.pay_by_today');
    return days > 0
        ? strings.counted('invoices.one.pay_by', days, date)
        : strings.counted('invoices.one.was_due', -days, date);
  }

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final strings = context.strings;
    final format = ref.watch(moneyFormatterProvider).format;
    final title = strings.t(
      switch (invoice.status) {
        InvoiceStatus.draft => 'invoices.one.draft_hero',
        InvoiceStatus.cancelled => 'invoices.one.void_hero',
        InvoiceStatus.paid => 'invoices.one.paid_hero',
        _ => 'invoices.one.owes',
      },
      {'name': isolate(invoice.contact.name)},
    );
    final isLate = invoice.isOverdue && invoice.status.isOwed;
    return Column(
      key: const Key('invoice-hero'),
      crossAxisAlignment: CrossAxisAlignment.start,
      children: [
        Text(title, style: AppText.heroLabel),
        MoneyText(
          invoice.status.isOwed ? invoice.remaining : invoice.total,
          sign: MoneySign.none,
          style: invoice.status == InvoiceStatus.cancelled
              ? AppText.heroFigure.copyWith(color: AppColors.muted)
              : AppText.heroFigure,
        ),
        if (invoice.isDraft)
          Text(strings.t('invoices.one.draft_about'), style: AppText.body.copyWith(color: AppColors.muted)),
        if (invoice.status.isOwed) ...[
          if (invoice.dueOn case final day?)
            Text(
              _untilWhen(strings, day),
              style: AppText.body.copyWith(color: isLate ? AppColors.attention : AppColors.muted),
            ),
          if (invoice.paid.amount != 0)
            Text(
              strings.t('invoices.one.paid_of', {'paid': format(invoice.paid), 'total': format(invoice.total)}),
              style: AppText.body.copyWith(color: AppColors.muted),
            ),
          if (invoice.waiting.amount != 0)
            Text(
              strings.t('invoices.one.in_waiting', {'amount': format(invoice.waiting)}),
              style: AppText.body.copyWith(color: AppColors.muted),
            ),
        ],
      ],
    );
  }
}

/// Whether the amount owed, where payments are, has something to change for this member: a payment is taken off by who may
/// change the amount or its transaction. Which of them, `can` says there.
final _mayChangePaymentsProvider = Provider<bool>(
  (ref) =>
      ref.watch(canProvider('dues.view')) &&
      (ref.watch(canProvider('dues.update')) || ref.watch(canProvider('transactions.update'))),
);

/// What the client paid. A payment is taken off, or tied to a transaction that is there already, where the amount owed
/// is.
class _Payments extends ConsumerWidget {
  const _Payments(this.invoice);

  final FullInvoice invoice;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final sees = ref.watch(canProvider('transactions.view'));
    final today = todayOnPhone(ref);
    final dueId = invoice.dueId;
    final changes = invoice.payments.isNotEmpty && dueId != null && ref.watch(_mayChangePaymentsProvider);
    return Column(
      key: const Key('invoice-payments'),
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        SectionTitle(
          title: context.t('invoices.one.payments.title'),
          actionLabel: changes ? context.t('invoices.one.payments.change') : null,
          onAction: changes ? () => openDue(context, dueId) : null,
        ),
        const SizedBox(height: AppSpacing.sm),
        if (invoice.payments.isEmpty)
          AppCard(
            child: Text(
              context.t(
                invoice.isDraft
                    ? 'invoices.one.payments.draft'
                    : invoice.canPay
                    ? 'invoices.one.payments.empty'
                    : 'invoices.one.payments.empty_viewer',
              ),
              style: AppText.body.copyWith(color: AppColors.muted),
            ),
          )
        else
          AppListCard(children: [for (final payment in invoice.payments) _row(context, payment, today, sees: sees)]),
      ],
    );
  }

  Widget _row(BuildContext context, InvoicePayment payment, String today, {required bool sees}) {
    final id = payment.transactionId;
    final isCancelled = payment.status == TransactionStatus.cancelled;
    final counts = payment.status == TransactionStatus.recorded;
    return RecordRow(
      key: ValueKey('payment-${payment.id}'),
      title: dayName(context, payment.day, today),
      faded: isCancelled,
      onTap: id == null || !sees ? null : () => openTransaction(context, id),
      amount: MoneyText(
        payment.amount,
        sign: counts ? MoneySign.incoming : MoneySign.none,
        style: isCancelled
            ? AppText.rowAmount.copyWith(color: AppColors.muted, decoration: TextDecoration.lineThrough)
            : AppText.rowAmount,
      ),
      lines: [
        if (isCancelled)
          StatusText(context.t('invoices.one.payments.void'), color: AppColors.muted)
        else if (!counts)
          StatusText(context.t('invoices.one.payments.waiting')),
      ],
    );
  }
}

/// The project it is for.
class _ProjectRow extends ConsumerWidget {
  const _ProjectRow(this.project);

  final ({String id, String name}) project;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final opens = ref.watch(canProvider('projects.view'));
    return AppListCard(
      children: [
        AppListRow(
          key: const Key('invoice-project'),
          leading: const RoundMark(LucideIcons.briefcase),
          title: project.name,
          caption: context.t('invoices.one.project'),
          trailing: opens ? const Icon(LucideIcons.chevronRightDir, size: 20, color: AppColors.muted) : null,
          onTap: opens ? () => openProject(context, project.id) : null,
        ),
      ],
    );
  }
}

/// What the API tells of the life of an invoice, the newest first.
class _History extends ConsumerWidget {
  const _History(this.invoice);

  final FullInvoice invoice;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final strings = context.strings;
    final author = invoice.createdBy;
    final by = author == null
        ? null
        : author.id == ref.watch(currentUserProvider)?.id
        ? strings.t('invoices.one.happened.by_you')
        : strings.t('invoices.one.happened.by', {'name': isolate(author.name)});
    Widget row(String key, IconData icon, String title, String? about, DateTime at) => AppListRow(
      key: ValueKey('happened-$key'),
      leading: RoundMark(icon),
      title: title,
      caption: [?about, formatMoment(strings, at)].join('\n'),
    );
    final FullInvoice(lastSentAt: sentAt, :issuedAt, createdAt: madeAt) = invoice;
    return Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        SectionTitle(title: strings.t('invoices.one.history')),
        const SizedBox(height: AppSpacing.sm),
        AppListCard(
          children: [
            if (sentAt != null)
              row(
                'emailed',
                LucideIcons.send,
                invoice.sentCount > 1
                    ? strings.counted('invoices.one.happened.emailed_times', invoice.sentCount)
                    : strings.t('invoices.one.happened.emailed'),
                invoice.lastSentTo == null ? null : isolate(invoice.lastSentTo!),
                sentAt,
              ),
            // Sent from here it got both at once.
            if (issuedAt != null && sentAt == null)
              row(
                'issued',
                LucideIcons.check,
                strings.t('invoices.one.happened.issued'),
                strings.t('invoices.one.happened.issued_as'),
                issuedAt,
              ),
            if (madeAt != null) row('made', LucideIcons.fileText, strings.t('invoices.one.happened.made'), by, madeAt),
          ],
        ),
      ],
    );
  }
}
