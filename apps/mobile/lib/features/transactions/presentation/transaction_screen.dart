import 'dart:async';

import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:lucide_icons_flutter/lucide_icons.dart';
import 'package:material_ui/material_ui.dart';

import '../../../app/app_strings.dart';
import '../../../core/api/api_failure.dart';
import '../../../core/session/session_providers.dart';
import '../../../core/widgets/widgets.dart';
import '../../accounts/accounts_feature.dart' show AccountScreen;
import '../../attachments/attachments_feature.dart' show AttachmentsSection;
import '../../contacts/contacts_feature.dart' show openContact;
import '../../currency/currency_feature.dart' show CurrencyRate, Decimal, RateSource, rateSentence;
import '../domain/transaction.dart';
import 'entry_form_screen.dart';
import 'entry_links.dart';
import 'entry_cost_centers.dart';
import 'entry_projects.dart';
import 'many_at_once.dart';
import 'parts.dart';
import 'rate_part.dart';
import 'transactions_providers.dart';

/// Opens the screen of the transaction [id]. It needs `transactions.view`.
Future<void> openTransaction(BuildContext context, String id) => Navigator.of(context).push(
  MaterialPageRoute<void>(
    builder: (_) => OwnerGuard(child: _TransactionPage(id: id)),
  ),
);

/// One transaction: everything about it, its files, its other side, what needs it as it is, and what `can` allows.
class _TransactionPage extends ConsumerStatefulWidget {
  const _TransactionPage({required this.id});

  final String id;

  @override
  ConsumerState<_TransactionPage> createState() => _TransactionPageState();
}

class _TransactionPageState extends ConsumerState<_TransactionPage> {
  /// Which button is working.
  String? _busy;
  Object? _error;
  var _once = OnceKey();

  Future<bool> _reload() => ref.read(transactionLoaderProvider(widget.id).notifier).reload();

  Future<bool> _run<T>(
    String button,
    Future<T> Function(TransactionChanges changes) write,
    String Function(T answer) done,
  ) async {
    if (_busy != null) return false;
    setState(() {
      _busy = button;
      _error = null;
    });
    // The answer may come after the user left the screen or the workspace.
    final messages = LateMessages(context);
    final container = ProviderScope.containerOf(context, listen: false);
    final owner = container.read(transactionsOwnerProvider);
    bool isHere() => container.read(transactionsOwnerProvider) == owner;
    try {
      final answer = await write(ref.read(transactionChangesProvider.notifier));
      if (isHere()) messages.say(messages.strings.t(done(answer)));
      if (!mounted) return false;
      _once = OnceKey();
      setState(() => _busy = null);
      return true;
    } on ApiFailure catch (failure) {
      // Its status says whether it was done: it is never cancelled or recorded twice.
      _once.forgetIfStuck(failure, container.read(clockProvider)());
      if (mounted && isPageOpen(context)) {
        setState(() {
          _busy = null;
          _error = failure;
        });
      } else if (isHere() && failure is! UnauthenticatedFailure) {
        messages.say(leftFormMessage(messages.strings, failure, Tried.change));
      }
      return false;
    }
  }

  /// It may still be waiting afterwards: somebody has to approve it first.
  Future<void> _post(Transaction entry) => _run(
    'post',
    (changes) => changes.post(entry.id, once: _once),
    (saved) => saved.status == TransactionStatus.waiting ? 'transactions.needs_approval' : 'transactions.added',
  );

  Future<void> _submit(Transaction entry) => _run(
    'submit',
    (changes) => changes.submit(entry.id, once: _once),
    (saved) => saved.status == TransactionStatus.recorded ? 'transactions.added' : 'transactions.added_waiting',
  );

  Future<void> _cancel(Transaction entry) async {
    final reason = await askForReason(context);
    if (reason == null || !mounted) return;
    await _run('cancel', (changes) => changes.cancel(entry.id, reason, once: _once), (_) => 'transactions.cancelled');
  }

  Future<void> _delete(Transaction entry) async {
    final confirmed = await showAppConfirm(
      context,
      title: context.t('transactions.delete_title'),
      message: context.t('transactions.delete_help'),
      confirmLabel: context.t('transactions.delete'),
      danger: true,
    );
    if (!confirmed || !mounted) return;
    final deleted = await _run('delete', (changes) => changes.delete(entry.id), (_) => 'transactions.deleted');
    if (deleted && mounted) closePage(context);
  }

  @override
  Widget build(BuildContext context) {
    ref.listen(transactionProvider(widget.id), (before, now) {
      // Gone, or hidden with its account by somebody else: the lists behind this screen still name it.
      if (now.error is NotFoundFailure && before?.error is! NotFoundFailure) {
        // Not while the providers are at it: the same answer may be loading the lists again right now.
        scheduleMicrotask(() {
          if (mounted) ref.read(transactionChangesProvider.notifier).gone(widget.id);
        });
      }
    });
    final loaded = ref.watch(transactionProvider(widget.id));
    return AppPage(
      title: context.t('transactions.one'),
      onRefresh: _reload,
      actions: [if (loaded.hasValue) const EyeAction()],
      children: [
        Loading<Loaded<Transaction>>(
          value: loaded,
          onRetry: () => ref.invalidate(transactionLoaderProvider(widget.id)),
          builder: (context, loaded) =>
              Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: _content(context, loaded)),
        ),
      ],
    );
  }

  List<Widget> _content(BuildContext context, Loaded<Transaction> loaded) {
    final (value: entry, :stale) = loaded;
    final strings = context.strings;
    final status = statusName(strings, entry.status);
    final heading = ref.watch(entryHoldersProvider)[entry.holder]?.headingOf(entry);
    return [
      if (stale) OfflineNotice(onRetry: () => unawaited(_reload())),
      if (entry.heldBy != null && !entry.isCancelled) ...[HeldNotice(entry), const SectionGap()],
      Text(heading == null ? typeName(strings, entry.type) : context.t(heading), style: AppText.heroLabel),
      EntryFigure(entry, style: AppText.heroFigure),
      Text(entryTitle(strings, entry), style: AppText.rowTitle),
      if (status != null) StatusText(status, color: entry.isCancelled ? AppColors.muted : AppColors.attention),
      if (entry.status == TransactionStatus.waiting || entry.status == TransactionStatus.draft)
        Text(context.t('transactions.not_counted'), style: AppText.caption),
      if (entry.isPrivate) const PrivateNote(),
      const SectionGap(),
      AppListCard(children: _facts(context, entry)),
      if (entry.isSplit) ...[
        const SectionGap(),
        SectionTitle(title: context.t('transactions.split.title')),
        const SizedBox(height: AppSpacing.md),
        AppListCard(
          children: [
            for (final line in entry.lines)
              RecordRow(
                leading: EntryLineIcon(line),
                title: line.category?.name ?? context.t('categories.pick_none'),
                lines: [if (line.note case final note?) Text(note, style: AppText.caption)],
                amount: MoneyText(line.amount, sign: MoneySign.none),
              ),
          ],
        ),
      ],
      const SectionGap(),
      AttachmentsSection(
        recordType: 'transaction',
        recordId: entry.id,
        attachments: entry.attachments,
        canChange: entry.canUpdate,
        onReload: _reload,
      ),
      const SectionGap(),
      TransactionsError(_error),
      ..._actions(context, entry),
    ];
  }

  List<Widget> _facts(BuildContext context, Transaction entry) {
    final strings = context.strings;
    Widget fact(String label, String value, {Key? key, VoidCallback? onTap, String? note}) =>
        PickRow(key: key, title: context.t(label), value: value, note: note, onPick: onTap);
    Widget money(String label, Money amount) => RecordRow(
      title: context.t(label),
      amount: MoneyText(amount, sign: MoneySign.none),
    );
    final seesAccounts = ref.watch(canProvider('accounts.view'));
    Widget account(String label, EntryAccount? account) => fact(
      label,
      account?.name ?? context.t('transactions.hidden_account'),
      key: ValueKey(label),
      onTap: account == null || !seesAccounts
          ? null
          : () => Navigator.of(context).push(MaterialPageRoute<void>(builder: (_) => AccountScreen(id: account.id))),
    );
    final contact = entry.contact;
    final worth = entry.worth;
    final isForeign = worth != null && worth.currency != entry.amount.currency;
    final (sent, received) = (entry.sent, entry.received);
    final hasTwo = entry.isTransfer && sent != null && received != null && sent.currency != received.currency;
    return [
      if (entry.isTransfer) ...[
        account('transactions.from', entry.from),
        account('transactions.to', entry.to),
        if (hasTwo) ...[
          money('transactions.sent', sent),
          money('transactions.received', received),
          Padding(
            padding: const EdgeInsetsDirectional.symmetric(horizontal: AppSpacing.cardPadding, vertical: AppSpacing.lg),
            child: UnitPrice(sent: sent, received: received),
          ),
        ],
      ] else ...[
        account('transactions.account', entry.account),
        if (!entry.isSplit)
          fact(
            'transactions.category',
            entry.categories.firstOrNull?.name ?? context.t('categories.pick_none'),
            note: entry.lines.firstOrNull?.note,
          ),
      ],
      fact('transactions.day', dayName(context, entry.day, todayOnPhone(ref))),
      if (isForeign && !hasTwo) ...[
        money('transactions.worth', worth),
        if (_rate(entry, worth.currency) case final rate?)
          fact(
            'transactions.rate',
            rateSentence(context, ref, rate.asSaid),
            note: entry.typedRate == null ? null : context.t('transactions.rate_typed'),
          ),
      ],
      if (contact != null)
        fact(
          'transactions.contact',
          contact.name,
          key: const Key('entry-contact'),
          onTap: ref.watch(canProvider('contacts.view')) ? () => openContact(context, contact.id) : null,
        ),
      if (ref.watch(entryProjectsProvider) case final projects?)
        for (final id in entry.projectIds)
          if (projects.nameOf(ref, id) case final name)
            fact(
              'transactions.project',
              nameOrWhy(context, name),
              key: ValueKey('entry-project-$id'),
              onTap: name == '' ? null : () => projects.open(context, id),
            ),
      if (ref.watch(entryCostCentersProvider) case final costCenters?)
        for (final id in entry.costCenterIds)
          if (costCenters.nameOf(ref, id) case final name)
            fact(
              'transactions.cost_center',
              nameOrWhy(context, name),
              key: ValueKey('entry-cost-center-$id'),
              onTap: name == '' ? null : () => costCenters.open(context, id),
            ),
      if (entry.tags.isNotEmpty)
        fact('transactions.tags', entry.tags.map((tag) => tag.name).join(strings.t('common.list_separator'))),
      if (entry.createdBy case final name?)
        fact('transactions.by', name, note: entry.createdAt == null ? null : formatMoment(strings, entry.createdAt!)),
      if (entry.voidReason case final reason?)
        fact(
          'transactions.cancel_reason_was',
          reason,
          note: entry.voidedAt == null ? null : formatMoment(strings, entry.voidedAt!),
        ),
    ];
  }

  /// The rate the API says, as the currency feature writes rates.
  CurrencyRate? _rate(Transaction entry, String base) {
    final number = Decimal.tryParse(entry.rate ?? '');
    final opposite = number == null || number.isZero ? null : CurrencyRate.oppositeOf(number);
    if (number == null || opposite == null) return null;
    return CurrencyRate(
      base: entry.amount.currency,
      quote: base,
      number: number,
      opposite: opposite,
      rateOn: entry.day,
      source: RateSource.override,
    );
  }

  List<Widget> _actions(BuildContext context, Transaction entry) {
    final isIdle = _busy == null;
    Widget button(
      String key,
      IconData icon,
      VoidCallback onPressed, {
      AppButtonKind kind = AppButtonKind.secondary,
      String? label,
    }) => Padding(
      padding: const EdgeInsetsDirectional.only(bottom: AppSpacing.sm),
      child: AppButton(
        key: Key('entry-$key'),
        label: context.t(label ?? 'transactions.$key'),
        kind: kind,
        icon: icon,
        loading: _busy == key,
        onPressed: isIdle ? onPressed : null,
      ),
    );
    final splitter = ref.watch(entrySplitterProvider);
    // What another record needs as it is, or is divided over several categories, has no one cost to share.
    final canShare =
        entry.type == TransactionType.expense &&
        entry.status == TransactionStatus.recorded &&
        entry.canUpdate &&
        entry.heldBy == null &&
        !entry.isSplit;
    return [
      if (entry.canPost) button('post', LucideIcons.check, () => _post(entry), kind: AppButtonKind.primary),
      if (entry.canSubmit) button('submit', LucideIcons.clock, () => _submit(entry)),
      if (entry.canUpdate) button('edit', LucideIcons.pencil, () => changeTransaction(context, entry)),
      if (canShare && splitter != null && splitter.isOffered(ref))
        button('share', LucideIcons.split, () => splitter.split(context, entry)),
      // Both sides have to be known to be recorded again.
      if (ref.watch(canProvider('transactions.create')) && !(entry.otherSide?.isHidden ?? false))
        button('template', LucideIcons.star, () => addTemplate(context, entry: entry), label: 'templates.make'),
      if (entry.canVoid) button('cancel', LucideIcons.ban, () => _cancel(entry), kind: AppButtonKind.danger),
      if (entry.canDelete) button('delete', LucideIcons.trash2, () => _delete(entry), kind: AppButtonKind.danger),
    ];
  }
}
