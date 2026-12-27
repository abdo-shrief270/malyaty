import 'dart:async';

import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:lucide_icons_flutter/lucide_icons.dart';
import 'package:material_ui/material_ui.dart';

import '../../../app/app_strings.dart';
import '../../../core/api/api_failure.dart';
import '../../../core/api/json.dart';
import '../../../core/money/money_formatter.dart';
import '../../../core/session/session_providers.dart';
import '../../../core/widgets/widgets.dart';
import '../../categories/categories_feature.dart' show searchKey;
import '../../currency/currency_feature.dart' show AmountField, currenciesProvider;
import '../../transactions/transactions_feature.dart'
    show
        EntryRow,
        OnceKey,
        Transaction,
        TransactionQuery,
        TransactionStatus,
        UnsureNotice,
        maxEntryAmount,
        mayBeRecorded,
        openTransactions,
        transactionFeedLoaderProvider,
        transactionFeedProvider;
import '../domain/due.dart';
import 'contacts_providers.dart';
import 'parts.dart';
import 'settle_screen.dart';

/// Lets the person choose the transaction that paid [due] already, and links it. Returns the due as it is afterwards, or
/// null. It needs `transactions.view`.
Future<Due?> linkPayment(BuildContext context, Due due) => Navigator.of(context).push(
  MaterialPageRoute<Due>(
    builder: (_) => OwnerGuard(child: _PickEntry(due: due)),
  ),
);

/// The transactions that can pay a due: they go its way, and are with its contact or with nobody.
class _PickEntry extends ConsumerStatefulWidget {
  const _PickEntry({required this.due});

  final Due due;

  @override
  ConsumerState<_PickEntry> createState() => _PickEntryState();
}

class _PickEntryState extends ConsumerState<_PickEntry> {
  final _search = TextEditingController();
  Timer? _pause;
  String _wanted = '';

  /// The API cannot be asked for "this contact or none", so a page can hold little that fits. Further ones are loaded
  /// without a tap until there is something to look at, but not for ever.
  int _loadedAlone = 0;
  static const _enough = 8;
  static const _mostAlone = 5;

  TransactionQuery get _query => TransactionQuery(type: widget.due.direction.paidAs, search: _wanted);

  @override
  void dispose() {
    _pause?.cancel();
    _search.dispose();
    super.dispose();
  }

  void _typed(String text) {
    _pause?.cancel();
    _pause = Timer(searchPause, () {
      if (!mounted || text.trim() == _wanted) return;
      setState(() {
        _wanted = text.trim();
        _loadedAlone = 0;
      });
    });
  }

  /// The ones that fit, newest first as they came. What is called exactly what was searched for stands before them.
  List<Transaction> _fitting(Due due, List<Transaction> entries) {
    final linked = {for (final payment in due.payments) payment.transactionId};
    final fitting = [
      for (final entry in entries)
        if ((entry.contact == null || entry.contact!.id == due.contact.id) && !linked.contains(entry.id)) entry,
    ];
    bool isExact(Transaction entry) =>
        _wanted.isNotEmpty && searchKey(entry.description?.trim() ?? '') == searchKey(_wanted);
    return [...fitting.where(isExact), ...fitting.where((entry) => !isExact(entry))];
  }

  Future<void> _pick(Due due, Transaction entry) async {
    final saved = await Navigator.of(context).push(
      MaterialPageRoute<Due>(
        builder: (_) => OwnerGuard(
          child: _LinkForm(due: due, entry: entry),
        ),
      ),
    );
    if (saved != null && mounted) closePage(context, saved);
  }

  @override
  Widget build(BuildContext context) {
    final due = dueNow(ref, widget.due);
    final query = _query;
    void more() => ref.read(transactionFeedLoaderProvider(query).notifier).loadMore();
    return AppPage(
      title: context.t('dues.link.pick'),
      actions: const [EyeAction()],
      children: [
        AppTextField(
          key: const Key('link-search'),
          controller: _search,
          label: context.t('common.search'),
          textInputAction: TextInputAction.search,
          onChanged: _typed,
        ),
        const SizedBox(height: AppSpacing.md),
        Text(context.t('dues.link.pick_help', {'name': due.contact.name}), style: AppText.caption),
        const SizedBox(height: AppSpacing.md),
        Loading(
          value: ref.watch(transactionFeedProvider(query)),
          onRetry: () => ref.invalidate(transactionFeedLoaderProvider(query)),
          builder: (context, feed) {
            final entries = _fitting(due, feed.items);
            final hasMore = feed.nextCursor != null;
            if (hasMore && !feed.loadingMore && feed.moreError == null && entries.length < _enough) {
              if (_loadedAlone < _mostAlone) {
                WidgetsBinding.instance.addPostFrameCallback((_) {
                  if (!mounted || query != _query) return;
                  _loadedAlone++;
                  more();
                });
              }
            }
            final isLooking = hasMore && feed.moreError == null && _loadedAlone < _mostAlone;
            return Column(
              crossAxisAlignment: CrossAxisAlignment.stretch,
              children: [
                if (feed.fromCache) OfflineNotice(onRetry: () => ref.invalidate(transactionFeedLoaderProvider(query))),
                if (entries.isNotEmpty)
                  AppListCard(
                    children: [
                      for (final entry in entries)
                        EntryRow(
                          key: ValueKey('link-${entry.id}'),
                          entry: entry,
                          withDay: true,
                          onTap: () => _pick(due, entry),
                        ),
                    ],
                  )
                else if (isLooking)
                  const LoadingBlocks(rows: 3)
                else if (!hasMore)
                  EmptyState(message: context.t(_wanted.isEmpty ? 'dues.link.empty' : 'common.no_match')),
                if (hasMore && !(entries.isEmpty && isLooking)) ...[
                  const SizedBox(height: AppSpacing.lg),
                  ContactsError(feed.moreError, tried: Tried.load),
                  AppButton(
                    key: const Key('link-more'),
                    label: context.t(feed.moreError == null ? 'common.show_more' : 'common.try_again'),
                    kind: AppButtonKind.secondary,
                    loading: feed.loadingMore,
                    onPressed: more,
                  ),
                ],
              ],
            );
          },
        ),
      ],
    );
  }
}

/// The chosen transaction with how much of it pays the due.
class _LinkForm extends ConsumerStatefulWidget {
  const _LinkForm({required this.due, required this.entry});

  final Due due;
  final Transaction entry;

  @override
  ConsumerState<_LinkForm> createState() => _LinkFormState();
}

class _LinkFormState extends ConsumerState<_LinkForm> {
  /// Only a part of it is wanted. Without that the API takes as much as fits: an amount nobody can read must never pass
  /// for "all of it".
  late bool _isPart = _needsAmount;
  Money? _amount;
  bool _touched = false;
  final _once = OnceKey();
  ({ApiFailure failure, bool isStuck})? _unsure;
  bool _busy = false;
  Object? _error;

  static const _fields = ['transaction_id', 'amount'];

  Transaction get _entry => widget.entry;

  /// What it pays cannot be read off a transaction in another currency.
  bool get _needsAmount => _entry.amount.currency != widget.due.amount.currency;

  String? _amountProblem(Due due) {
    if (!_isPart) return null;
    final amount = _amount?.amount;
    final formatter = ref.read(moneyFormatterProvider);
    if (amount == null) return context.t('validation.required');
    if (amount <= 0) return context.t('dues.amount_positive');
    if (amount > maxEntryAmount) return context.t('amount.too_large');
    // Once something was sent that may be recorded, only the API can tell what is left.
    if (_unsure != null) return null;
    if (amount > due.left.amount) {
      return due.left.amount <= 0
          ? context.t('dues.pay.nothing_left')
          : context.t('dues.pay.too_much', {'amount': formatter.format(due.left)});
    }
    if (!_needsAmount && amount > _entry.amount.amount) {
      return context.t('dues.error.over_used_left', {'amount': formatter.format(_entry.amount)});
    }
    return null;
  }

  void _show(Object error) => setState(() => _error = error);

  void _saveAsNew(Due due) {
    _once.forget();
    unawaited(_save(due));
  }

  Future<void> _save(Due due) async {
    final problem = _amountProblem(due);
    if (problem != null) return _show(localValidation({'amount': problem}));
    final Json body = {'transaction_id': _entry.id, if (_isPart) 'amount': _amount!.toJson()};
    setState(() {
      _busy = true;
      _error = null;
    });
    // The answer may come after the user left the form or the workspace.
    final messages = LateMessages(context);
    final container = ProviderScope.containerOf(context, listen: false);
    final owner = container.read(contactsOwnerProvider);
    bool isHere() => container.read(contactsOwnerProvider) == owner;
    final formatter = ref.read(moneyFormatterProvider);
    final changes = ref.read(contactsChangesProvider.notifier);
    try {
      final (due: saved, :payment) = await changes.settle(due.id, body, once: _once);
      if (!isHere()) return;
      messages.say(
        payment == null
            ? messages.strings.t('common.saved')
            : messages.strings.t(
                payment.status == TransactionStatus.recorded ? 'dues.link.done' : 'dues.link.done_waiting',
                {'amount': formatter.format(payment.amount)},
              ),
      );
      if (mounted) closePage(context, saved);
    } on ApiFailure catch (failure) {
      if (mounted && isPageOpen(context)) {
        setState(() => _busy = false);
        if (mayBeRecorded(failure)) {
          final isStuck = _once.isStuck(failure, ref.read(clockProvider)());
          return setState(() => _unsure = (failure: failure, isStuck: isStuck));
        }
        _show(paymentProblem(context.strings, formatter, failure));
      } else if (isHere() && failure is! UnauthenticatedFailure) {
        messages.say(leftFormMessage(messages.strings, failure, Tried.pay));
      }
    }
  }

  @override
  Widget build(BuildContext context) {
    // The field learns from it how many decimals a currency has.
    ref.watch(currenciesProvider);
    final due = dueNow(ref, widget.due);
    final problem = partError(_error, 'transaction_id');
    return LeaveGuard(
      unsaved: _touched || _unsure != null,
      saving: _busy,
      child: AppPage(
        title: context.t('dues.link'),
        actions: const [EyeAction()],
        bottom: Column(
          mainAxisSize: MainAxisSize.min,
          crossAxisAlignment: CrossAxisAlignment.stretch,
          children: [
            PaymentError(_error, fields: _fields),
            AppButton(
              key: const Key('link-save'),
              label: context.t('common.save'),
              icon: LucideIcons.link,
              loading: _busy,
              onPressed: () => unawaited(_save(due)),
            ),
          ],
        ),
        children: [
          if (_unsure case (:final failure, :final isStuck)) ...[
            UnsureNotice(
              failure,
              isStuck: isStuck,
              onLook: () => openTransactions(context),
              onAgain: _busy ? null : () => _saveAsNew(due),
            ),
            const SectionGap(),
          ],
          Text(dueSentence(context.strings, due), style: AppText.heroLabel),
          Text(due.title, style: AppText.rowTitle),
          const SizedBox(height: AppSpacing.md),
          AppListCard(
            children: [
              if (due.left.amount != 0)
                RecordRow(
                  title: context.t('dues.left'),
                  onTap: null,
                  amount: MoneyText(due.left, sign: MoneySign.none),
                ),
              EntryRow(key: const Key('link-entry'), entry: _entry, withDay: true),
            ],
          ),
          FieldProblem(problem),
          const SectionGap(),
          if (_isPart) ...[
            AmountField(
              key: const Key('link-amount'),
              label: context.t(_needsAmount ? 'dues.link.amount_other' : 'dues.link.amount'),
              currency: due.amount.currency,
              error: partError(_error, 'amount'),
              onChanged: (amount) => setState(() {
                _amount = amount;
                _touched = true;
                // The API said it about the amount before.
                if (partError(_error, 'amount') != null) _error = null;
              }),
            ),
            // Not next to the API's word that something else is left.
            if (_unsure == null && partError(_error, 'amount') == null) StaysLine(left: due.left, amount: _amount),
          ] else ...[
            Text(context.t('dues.link.all'), style: AppText.body),
            FieldProblem(partError(_error, 'amount')),
          ],
          if (!_needsAmount)
            Align(
              alignment: AlignmentDirectional.centerStart,
              child: AppButton(
                key: const Key('link-part'),
                label: context.t(_isPart ? 'dues.link.all_again' : 'dues.link.part'),
                kind: AppButtonKind.text,
                expand: false,
                onPressed: _busy
                    ? null
                    : () => setState(() {
                        _isPart = !_isPart;
                        _amount = null;
                        _error = null;
                      }),
              ),
            ),
          if (_entry.isPrivate) const PrivatePaymentNotice(),
        ],
      ),
    );
  }
}
