import 'dart:async';

import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:lucide_icons_flutter/lucide_icons.dart';
import 'package:material_ui/material_ui.dart';

import '../../../app/app_strings.dart';
import '../../../core/api/api_failure.dart';
import '../../../core/money/money_formatter.dart';
import '../../../core/session/session_providers.dart';
import '../../../core/widgets/widgets.dart';
import '../../attachments/attachments_feature.dart' show AttachmentsSection;
import '../../contacts/contacts_feature.dart'
    show
        DueFigure,
        DuePayment,
        PaymentsSection,
        changeDue,
        contactsChangesProvider,
        dueSentence,
        dueStatus,
        openContact,
        removeDuePayment,
        settleDue;
import '../../projects/projects_feature.dart' show Loaded, WorkProgress, workOwnerProvider;
import '../../transactions/transactions_feature.dart'
    show EyeAction, Loading, OfflineNotice, OnceKey, OwnerGuard, isLost, openTransaction;
import '../domain/people.dart';
import 'parts.dart';
import 'people_providers.dart';
import 'words.dart';

/// Opens the loan [id]. It needs `people_ledger.view` and `dues.view`.
Future<void> openLoan(BuildContext context, String id) => Navigator.of(context).push(
  MaterialPageRoute<void>(
    builder: (_) => OwnerGuard(child: LoanScreen(id: id)),
  ),
);

/// One loan: what is left of it, how it was recorded, what was paid back, and the way to take back a mistake.
class LoanScreen extends ConsumerStatefulWidget {
  const LoanScreen({super.key, required this.id});

  final String id;

  @override
  ConsumerState<LoanScreen> createState() => _LoanScreenState();
}

class _LoanScreenState extends ConsumerState<LoanScreen> {
  final _once = OnceKey();
  bool _busy = false;
  Object? _error;

  LoanLoader get _loader => ref.read(loanLoaderProvider(widget.id).notifier);

  /// Runs [write]. After a lost answer the API is asked whether it was done: [isDone] tells.
  Future<void> _run(Future<void> Function() write, String done, {bool Function(Loan now)? isDone}) async {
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
      await write();
    } on ApiFailure catch (caught) {
      failure = caught;
      if (isDone != null && mounted) {
        _once.forgetIfStuck(caught, ref.read(clockProvider)());
        final now = isLost(caught) ? await _loader.look() : null;
        if (now != null && isDone(now)) failure = null;
      }
    }
    if (container.read(workOwnerProvider) != owner) return;
    if (!mounted || !isPageOpen(context)) {
      if (failure is UnauthenticatedFailure) return;
      messages.say(failure == null ? done : peopleFailureMessage(messages.strings, failure, isWrite: true));
      return;
    }
    setState(() {
      _busy = false;
      _error = failure;
    });
    if (failure == null) messages.say(done);
  }

  Future<void> _cancel(Loan loan) async {
    final confirmed = await showAppConfirm(
      context,
      title: context.t('people.loan.cancel.title'),
      message: context.t(loan.transaction == null ? 'people.loan.cancel.text_old' : 'people.loan.cancel.text'),
      confirmLabel: context.t('people.loan.cancel.action'),
      cancelLabel: context.t('dues.cancel_no'),
      danger: true,
    );
    if (!confirmed || !mounted) return;
    await _run(
      () => ref.read(loansChangesProvider.notifier).cancel(loan.id, once: _once),
      context.t('people.loan.cancel.done'),
      isDone: (now) => now.due.isCancelled,
    );
  }

  Future<void> _removePayment(Loan loan, DuePayment payment) => removeDuePayment(
    context,
    payment,
    (done) => _run(() => ref.read(contactsChangesProvider.notifier).removePayment(loan.due.id, payment.id), done),
  );

  void _edit(Loan loan) => unawaited(
    changeDue(context, loan.due, fixed: loan.transaction == null ? null : context.t('people.loan.edit_help')),
  );

  @override
  Widget build(BuildContext context) {
    final loaded = ref.watch(loanProvider(widget.id));
    final loan = loaded.value?.value;
    final due = loan?.due;
    void retry() => ref.invalidate(loanLoaderProvider(widget.id));
    return AppPage(
      title: due?.title ?? context.t('dues.kind.loan'),
      onRefresh: () => _loader.refresh(),
      actions: [if (loaded.hasValue) const EyeAction()],
      bottom: due != null && due.canSettle
          ? AppButton(
              key: const Key('loan-pay'),
              label: context.t('people.loan.pay.${loan!.direction.name}'),
              icon: loan.direction == LoanDirection.lent ? LucideIcons.arrowDownLeft : LucideIcons.arrowUpRight,
              onPressed: _busy ? null : () => settleDue(context, due),
            )
          : null,
      children: [
        if (loaded.error is NotFoundFailure && !loaded.hasValue)
          ErrorState(message: context.t('people.loan.gone'))
        else
          Loading<Loaded<Loan>>(
            value: loaded,
            onRetry: retry,
            builder: (context, loaded) => Column(
              crossAxisAlignment: CrossAxisAlignment.stretch,
              children: [
                if (loaded.stale) OfflineNotice(onRetry: retry),
                ..._content(context, loaded.value),
              ],
            ),
          ),
      ],
    );
  }

  /// Why somebody who may cancel loans may not cancel this one.
  String? _whyNot(Loan loan) {
    if (loan.canCancel || loan.due.isCancelled || !ref.watch(canProvider('people_ledger.delete'))) return null;
    if (loan.due.hasPayments) return 'people.loan.cancel.not.paid';
    return (loan.transaction?.isHidden ?? false) ? 'people.loan.cancel.not.hidden' : null;
  }

  List<Widget> _content(BuildContext context, Loan loan) {
    final strings = context.strings;
    final Loan(:due, :transaction) = loan;
    final way = loan.direction.name;
    final seesContact = ref.watch(canProvider('contacts.view'));
    final entryId = ref.watch(canProvider('transactions.view')) ? transaction?.id : null;
    final whyNot = _whyNot(loan);
    return [
      Text(dueSentence(strings, due), style: AppText.heroLabel),
      DueFigure(due, style: AppText.heroFigure),
      ...dueStatus(context, due),
      if (due.isOwed && due.settled.amount > 0)
        Padding(
          padding: const EdgeInsetsDirectional.only(top: AppSpacing.md),
          child: WorkProgress(due.settled.amount * 100 ~/ due.amount.amount),
        ),
      const SectionGap(),
      AppListCard(
        children: [
          FactRow.words(
            key: const Key('loan-contact'),
            label: context.t('people.loan.with'),
            text: due.contact.name,
            onTap: seesContact ? () => openContact(context, due.contact.id) : null,
          ),
          FactRow(
            label: context.t('people.loan.amount.$way'),
            value: MoneyText(due.amount, sign: MoneySign.none),
          ),
          if (due.settled.amount != 0)
            FactRow(
              label: context.t('dues.paid'),
              value: MoneyText(due.settled, sign: MoneySign.none),
            ),
          FactRow.words(
            key: const Key('loan-account'),
            label: context.t('people.loan.account.$way'),
            text: switch (transaction) {
              null => context.t('people.loan.no_account'),
              LoanTransaction(isHidden: false, :final account?) => account.name,
              _ => context.t('people.loan.hidden'),
            },
            onTap: entryId == null ? null : () => openTransaction(context, entryId),
          ),
          if (transaction?.day case final day?)
            FactRow.words(label: context.t('people.lend.day'), text: formatIsoDay(strings, day)),
          FactRow.words(
            label: context.t('people.lend.due'),
            text: due.dueOn == null ? context.t('dues.no_day') : formatIsoDay(strings, due.dueOn!),
          ),
          if (due.notes case final notes?) AppListRow(title: context.t('people.lend.note'), caption: notes),
        ],
      ),
      if (transaction?.amount case final moved? when moved != due.amount && !due.isCancelled)
        QuietLine(
          key: const Key('loan-moved'),
          icon: LucideIcons.info,
          text: context.t('people.loan.moved.$way', {'amount': ref.watch(moneyFormatterProvider).format(moved)}),
        ),
      if (due.payments.isNotEmpty) ...[
        const SectionGap(),
        PaymentsSection(due: due, onRemove: _busy ? null : (payment) => _removePayment(loan, payment)),
      ],
      const SectionGap(),
      AttachmentsSection(
        recordType: 'due',
        recordId: due.id,
        attachments: due.attachments,
        canChange: due.canUpdate,
        onReload: () => _loader.refresh(),
      ),
      const SectionGap(),
      ErrorLine(_error == null ? null : peopleFailureMessage(strings, _error!, isWrite: true)),
      if (due.canUpdate)
        AppButton(
          key: const Key('loan-edit'),
          label: context.t('transactions.edit'),
          kind: AppButtonKind.secondary,
          icon: LucideIcons.pencil,
          onPressed: _busy ? null : () => _edit(loan),
        ),
      if (loan.canCancel) ...[
        const SizedBox(height: AppSpacing.sm),
        AppButton(
          key: const Key('loan-cancel'),
          label: context.t('people.loan.cancel.action'),
          kind: AppButtonKind.danger,
          icon: LucideIcons.ban,
          loading: _busy,
          onPressed: () => _cancel(loan),
        ),
      ],
      if (whyNot != null)
        Padding(
          padding: const EdgeInsetsDirectional.only(top: AppSpacing.md, start: AppSpacing.xs),
          child: Text(context.t(whyNot), key: const Key('loan-why-not'), style: AppText.caption),
        ),
    ];
  }
}
