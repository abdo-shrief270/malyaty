import 'dart:async';

import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:lucide_icons_flutter/lucide_icons.dart';
import 'package:material_ui/material_ui.dart';

import '../../../app/app_strings.dart';
import '../../../app/workspace/choice_screen.dart' show currencyName;
import '../../../core/api/api_failure.dart';
import '../../../core/api/json.dart';
import '../../../core/money/money_formatter.dart';
import '../../../core/privacy/balance_visibility.dart';
import '../../../core/session/session_providers.dart';
import '../../../core/widgets/widgets.dart';
import '../../accounts/accounts_feature.dart' show AccountIcon, AccountList, accountsProvider, pickAccount;
import '../../currency/currency_feature.dart' show AmountField, currenciesProvider, pickDay;
import '../../transactions/transactions_feature.dart'
    show
        OnceKey,
        OwnerGuard,
        PickRow,
        RecordRow,
        dayName,
        firstEntryDay,
        maxEntryAmount,
        mayBeRecorded,
        openTransaction,
        partError,
        todayOnPhone;
import '../domain/scheduled_item.dart';
import 'parts.dart';
import 'plan_parts.dart';
import 'scheduled_item_screen.dart';
import 'scheduled_providers.dart';

/// Which answers a row offers: all that `can` allows, only leaving the day out, or none.
enum RowAnswers { all, skip, none }

/// Asks what really happened on the day of [occurrence], with the plan filled in, and records it. In the usual case
/// nothing has to be typed.
Future<void> answerDay(BuildContext context, Occurrence occurrence) => showModalBottomSheet<void>(
  // Not the row's own context: a sheet takes over its theme, and buttons on a card are white.
  context: Navigator.of(context).context,
  isScrollControlled: true,
  useSafeArea: true,
  // Pulling it down would throw away what was typed without a question.
  enableDrag: false,
  showDragHandle: false,
  builder: (_) => OwnerGuard(isSheet: true, child: _AnswerSheet(occurrence: occurrence)),
);

/// Somebody else answered first, or its transaction was changed: what the sheet asks is no question any more.
bool _isBehind(ApiFailure failure) =>
    failure is NotFoundFailure ||
    const {
      'occurrence_not_open',
      'occurrence_changed',
      'transaction_is_void',
      'transaction_wrong_status',
    }.contains(failure.code);

class _AnswerSheet extends ConsumerStatefulWidget {
  const _AnswerSheet({required this.occurrence});

  final Occurrence occurrence;

  @override
  ConsumerState<_AnswerSheet> createState() => _AnswerSheetState();
}

class _AnswerSheetState extends ConsumerState<_AnswerSheet> {
  Occurrence get _occurrence => widget.occurrence;
  FlowDirection get _direction => _occurrence.direction;

  /// The account it starts with: the one of the transaction that waits already, or the plan's.
  late final String _plannedAccount = _occurrence.entry?.accountId ?? _occurrence.item.account.id;
  late Money? _amount = _occurrence.moved;
  late String? _accountId = _plannedAccount;

  /// Null for today of the workspace: a day that has not come is paid ahead now.
  late String? _day = _occurrence.isWaiting ? _occurrence.entry?.occurredOn ?? _occurrence.dueOn : null;

  /// Hidden amounts stay hidden here too, until the person wants to change it. One that changes is always asked for.
  late bool _amountShown = _occurrence.item.isEstimate || !ref.read(balanceHiddenProvider);
  final _once = OnceKey();
  bool _touched = false;
  bool _busy = false;

  /// Nobody knows whether the last try was recorded.
  bool _unsure = false;
  Object? _error;

  AccountList? get _accounts => ref.read(accountsProvider).value;

  String get _currency => _accounts?.find(_accountId)?.currency ?? _occurrence.moved.currency;

  @override
  void initState() {
    super.initState();
    _checkAccount();
  }

  /// An account in the archive takes nothing new: another one has to be chosen.
  void _checkAccount() {
    if (_occurrence.entry == null && (_accounts?.find(_accountId)?.isArchived ?? false)) _accountId = null;
  }

  /// What the payment takes off a debt: less than that it cannot be. What is above it counts as interest or as a fee.
  Money? get _least => _occurrence.item.kind == ScheduledKind.gameya ? null : _occurrence.principal;

  /// What is asked for, or what becomes of more than that.
  String? get _hint {
    final extra = _occurrence.interest?.amount ?? 0;
    return switch (_occurrence.item.kind) {
      _ when _occurrence.item.isEstimate => context.t('scheduled.confirm.estimate'),
      ScheduledKind.loan => context.t('scheduled.confirm.loan'),
      ScheduledKind.cardInstallment => context.t(extra > 0 ? 'scheduled.confirm.fee' : 'scheduled.confirm.card'),
      _ => null,
    };
  }

  Future<void> _save() async {
    final amount = _amount;
    final least = _least;
    final otherCurrency = least != null && _currency != least.currency;
    final missing = {
      'amount': ?switch (amount?.amount) {
        null => context.t('validation.required'),
        <= 0 => context.t('transactions.error.amount'),
        > maxEntryAmount => context.t('amount.too_large'),
        final value when least != null && !otherCurrency && value < least.amount => context.t(
          'scheduled.confirm.less',
          {'amount': ref.read(moneyFormatterProvider).format(least)},
        ),
        _ => null,
      },
      if (_accountId == null)
        'account_id': context.t('transactions.pick_account')
      else if (otherCurrency)
        'account_id': context.t('scheduled.plan.missing.currency', {
          'currency': currencyName(context.strings, least.currency),
        }),
    };
    if (missing.isNotEmpty) {
      return setState(() {
        _error = localValidation(missing);
        _amountShown = _amountShown || missing.containsKey('amount');
      });
    }
    // Only what is different from the plan.
    final Json body = {
      if (amount != _occurrence.moved) 'amount': amount!.toJson(),
      if (_accountId != _plannedAccount) 'account_id': _accountId,
      'occurred_on': ?_day,
    };
    setState(() {
      _busy = true;
      _error = null;
    });
    // The answer may come after the user left the sheet or the workspace.
    final messages = LateMessages(context);
    final container = ProviderScope.containerOf(context, listen: false);
    final owner = container.read(scheduledOwnerProvider);
    bool isHere() => container.read(scheduledOwnerProvider) == owner;
    final now = ref.read(clockProvider);
    try {
      final answer = await ref.read(scheduledChangesProvider.notifier).confirm(_occurrence.id, body, once: _once);
      if (!isHere()) return;
      messages.say(
        messages.strings.t(
          // It stays open until somebody approves its transaction.
          answer.isOpen ? 'transactions.needs_approval' : 'scheduled.confirm.${_direction.name}.done',
        ),
      );
      if (mounted) closePage<void>(context);
    } on ApiFailure catch (failure) {
      if (!isHere() || failure is UnauthenticatedFailure) return;
      if (!mounted || !isPageOpen(context) || _isBehind(failure)) {
        messages.say(scheduledFailureMessage(messages.strings, failure));
        if (mounted) closePage<void>(context);
        return;
      }
      // The day itself refuses to be recorded twice.
      _once.forgetIfStuck(failure, now());
      setState(() {
        _busy = false;
        // Said until it is known: what an earlier try recorded is there, whatever became of this one.
        _unsure = _unsure || mayBeRecorded(failure);
        _error = failure;
        if (partError(failure, 'amount') != null) _amountShown = true;
      });
    }
  }

  Future<void> _pickAccount() async {
    final picked = await pickAccount(
      context,
      title: context.t('scheduled.confirm.account.${_direction.name}'),
      currentId: _accountId,
    );
    if (picked == null || !mounted) return;
    setState(() {
      // It moves as another amount in another currency.
      if (picked.currency != _currency) {
        _amount = picked.currency == _occurrence.moved.currency ? _occurrence.moved : null;
        _amountShown = true;
      }
      _accountId = picked.id;
      _touched = true;
      _error = withoutFields(_error, const {'account_id', 'amount'});
    });
  }

  Future<void> _pickDay() async {
    final today = todayOnPhone(ref);
    final due = _occurrence.isWaiting ? _occurrence.dueOn : today;
    final picked = await pickDay(
      context,
      current: _day ?? today,
      first: firstEntryDay,
      // The workspace can be a day ahead of the phone.
      last: due.compareTo(today) > 0 ? due : today,
      today: today,
    );
    if (picked == null || !mounted) return;
    setState(() {
      _day = picked;
      _touched = true;
      _error = withoutFields(_error, const {'occurred_on'});
    });
  }

  @override
  Widget build(BuildContext context) {
    // The field learns from it how many decimals a currency has.
    ref.watch(currenciesProvider);
    final accounts = ref.watch(accountsProvider).value;
    ref.listen(accountsProvider, (_, _) => setState(_checkAccount));
    final account = accounts?.find(_accountId);
    final planned = _occurrence.item.account;
    final today = todayOnPhone(ref);
    // The item is private, and what goes into a shared account everybody sees, by its name too.
    final becomesShared = account != null && !account.isPrivate && (accounts?.find(planned.id)?.isPrivate ?? false);
    final isEstimate = _occurrence.item.isEstimate;
    return LeaveGuard(
      unsaved: _touched,
      saving: _busy,
      child: Padding(
        padding: EdgeInsetsDirectional.only(bottom: MediaQuery.viewInsetsOf(context).bottom),
        child: SingleChildScrollView(
          key: const Key('answer-sheet'),
          padding: const EdgeInsetsDirectional.all(AppSpacing.gutter),
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.stretch,
            mainAxisSize: MainAxisSize.min,
            children: [
              Semantics(
                header: true,
                child: Text(
                  context.t('scheduled.confirm.${_direction.name}.title', {'title': isolated(_occurrence.item.title)}),
                  style: AppText.sectionTitle,
                ),
              ),
              Text(
                context.t('scheduled.confirm.text', {'date': formatIsoDay(context.strings, _occurrence.dueOn)}),
                style: AppText.body.copyWith(color: AppColors.muted),
              ),
              const SizedBox(height: AppSpacing.lg),
              if (_amountShown)
                AmountField(
                  key: ValueKey('answer-amount $_currency'),
                  label: context.t('transactions.amount'),
                  currency: _currency,
                  initialAmount: _amount?.amount,
                  autofocus: isEstimate,
                  help: _hint,
                  error: partError(_error, 'amount'),
                  onChanged: (amount) => setState(() {
                    _amount = amount;
                    _touched = true;
                    _error = withoutFields(_error, const {'amount'});
                  }),
                )
              else
                HiddenAmount(
                  key: const Key('answer-amount-hidden'),
                  title: context.t('transactions.amount'),
                  amount: _amount,
                  onShow: () => setState(() => _amountShown = true),
                ),
              const SizedBox(height: AppSpacing.md),
              AppListCard(
                children: [
                  PickRow(
                    key: const Key('answer-account'),
                    leading: _accountId == null ? null : AccountIcon(account?.type ?? planned.type),
                    title: context.t('scheduled.confirm.account.${_direction.name}'),
                    value: account?.name ?? (_accountId == planned.id ? planned.name : null),
                    none: context.t('transactions.pick_account'),
                    isPrivate: account?.isPrivate ?? false,
                    error: partError(_error, 'account_id'),
                    onPick: _busy ? null : _pickAccount,
                  ),
                  PickRow(
                    key: const Key('answer-day'),
                    title: context.t('transactions.day'),
                    value: dayName(context, _day ?? today, today),
                    error: partError(_error, 'occurred_on'),
                    onPick: _busy ? null : _pickDay,
                  ),
                ],
              ),
              if (becomesShared)
                Padding(
                  padding: const EdgeInsetsDirectional.only(top: AppSpacing.md),
                  child: NoticeCard(
                    key: const Key('answer-shared'),
                    icon: LucideIcons.users,
                    message: context.t('scheduled.confirm.shared'),
                  ),
                ),
              const SizedBox(height: AppSpacing.lg),
              if (_unsure)
                Padding(
                  padding: const EdgeInsetsDirectional.only(bottom: AppSpacing.md),
                  child: Semantics(
                    liveRegion: true,
                    child: NoticeCard(key: const Key('answer-unsure'), message: context.t('scheduled.confirm.unsure')),
                  ),
                ),
              if (!(_unsure && _error is ApiFailure && mayBeRecorded(_error! as ApiFailure)) &&
                  !const ['amount', 'account_id', 'occurred_on'].any((name) => partError(_error, name) != null))
                ScheduledError(_error),
              Row(
                children: [
                  Expanded(
                    flex: 2,
                    child: AppButton(
                      key: const Key('answer-save'),
                      label: context.t('scheduled.confirm.save'),
                      loading: _busy,
                      onPressed: _save,
                    ),
                  ),
                  const SizedBox(width: AppSpacing.md),
                  Expanded(
                    child: AppButton(
                      key: const Key('answer-cancel'),
                      label: context.t('common.cancel'),
                      kind: AppButtonKind.secondary,
                      onPressed: () => unawaited(Navigator.of(context).maybePop()),
                    ),
                  ),
                ],
              ),
            ],
          ),
        ),
      ),
    );
  }
}

/// One day of something that repeats, with what can be done about it.
class OccurrenceRow extends ConsumerStatefulWidget {
  const OccurrenceRow({super.key, required this.occurrence, this.answers = RowAnswers.all, this.ofItem = false});

  final Occurrence occurrence;
  final RowAnswers answers;

  /// On the screen of its item, where the day is its name. Elsewhere the row opens the item.
  final bool ofItem;

  @override
  ConsumerState<OccurrenceRow> createState() => _OccurrenceRowState();
}

class _OccurrenceRowState extends ConsumerState<OccurrenceRow> {
  /// Which answer is on its way.
  String? _busy;

  Occurrence get _occurrence => widget.occurrence;

  Future<void> _run(String what, Future<void> Function(ScheduledChanges changes) write) async {
    // The answer may come after the row is gone, or the workspace.
    final messages = LateMessages(context);
    final container = ProviderScope.containerOf(context, listen: false);
    final owner = container.read(scheduledOwnerProvider);
    bool isHere() => container.read(scheduledOwnerProvider) == owner;
    setState(() => _busy = what);
    try {
      await write(ref.read(scheduledChangesProvider.notifier));
      if (isHere()) messages.say(messages.strings.t('scheduled.$what.done'));
    } on ApiFailure catch (failure) {
      if (isHere() && failure is! UnauthenticatedFailure) {
        messages.say(scheduledFailureMessage(messages.strings, failure));
      }
    } finally {
      if (mounted) setState(() => _busy = null);
    }
  }

  Future<void> _skip() async {
    final owner = ref.read(scheduledOwnerProvider);
    final confirmed = await showAppConfirm(
      context,
      title: context.t('scheduled.skip.title', {
        'title': isolated(_occurrence.item.title),
        'date': formatIsoDay(context.strings, _occurrence.dueOn),
      }),
      message: context.t(_occurrence.item.kind.isInParts ? 'scheduled.skip.text_plan' : 'scheduled.skip.text'),
      confirmLabel: context.t('scheduled.skip.action'),
    );
    if (!confirmed || !mounted || ref.read(scheduledOwnerProvider) != owner) return;
    await _run('skip', (changes) => changes.skip(_occurrence.id));
  }

  @override
  Widget build(BuildContext context) {
    final occurrence = _occurrence;
    final strings = context.strings;
    final direction = occurrence.direction;
    final day = formatIsoDay(strings, occurrence.dueOn);
    final entry = occurrence.entry;
    final isSkipped = occurrence.status == OccurrenceStatus.skipped;
    final confirms = widget.answers == RowAnswers.all && occurrence.canConfirm;
    final skips = widget.answers != RowAnswers.none && occurrence.canSkip;
    final reopens = widget.answers != RowAnswers.none && occurrence.canReopen;
    final sees = widget.ofItem && entry != null && !occurrence.isOpen && ref.watch(canProvider('transactions.view'));

    Widget button(String what, String label, VoidCallback onPressed) => Semantics(
      // Said to who hears the buttons without the row.
      label: strings.t('scheduled.action_of', {'action': label, 'title': isolated(occurrence.item.title), 'date': day}),
      button: true,
      enabled: _busy == null,
      onTap: _busy == null ? onPressed : null,
      excludeSemantics: true,
      child: AppButton(
        key: ValueKey('$what-${occurrence.id}'),
        label: label,
        kind: AppButtonKind.secondary,
        expand: false,
        loading: _busy == what,
        onPressed: _busy == null ? onPressed : null,
      ),
    );
    final buttons = [
      if (confirms)
        button(
          'confirm',
          strings.t('scheduled.confirm.${direction.name}.action'),
          () => answerDay(context, occurrence),
        ),
      if (skips) button('skip', strings.t('scheduled.skip.action'), _skip),
      if (reopens)
        button(
          'reopen',
          strings.t('scheduled.reopen.action'),
          () => _run('reopen', (changes) => changes.reopen(occurrence.id)),
        ),
      if (sees) button('see', strings.t('scheduled.see'), () => openTransaction(context, entry.id)),
    ];
    final figure = PlannedFigure(occurrence.moved, direction: direction, isGuess: occurrence.isGuess, faded: isSkipped);

    final lines = <Widget>[
      if (!widget.ofItem) Text('$day · ${isolated(occurrence.item.account.name)}', style: AppText.caption),
      if (occurrence.isTurn)
        Text(strings.t('scheduled.plan.your_turn'), style: AppText.caption)
      else if (occurrence.interest case final extra? when extra.amount > 0)
        Text(
          strings.t(
            occurrence.item.kind == ScheduledKind.loan ? 'scheduled.plan.with_interest' : 'scheduled.plan.with_fee',
            {'amount': ref.watch(moneyFormatterProvider).format(extra)},
          ),
          style: AppText.caption,
        ),
      ...switch (occurrence.status) {
        OccurrenceStatus.overdue => [StatusText(strings.t('scheduled.states.overdue'))],
        OccurrenceStatus.due => [StatusText(strings.t('scheduled.states.due'))],
        OccurrenceStatus.posted => [
          StatusText(strings.t('scheduled.states.posted.${direction.name}'), color: AppColors.positive),
        ],
        OccurrenceStatus.skipped => [
          StatusText(
            strings.t(occurrence.isSettled ? 'scheduled.states.settled' : 'scheduled.states.skipped'),
            color: AppColors.muted,
          ),
        ],
        OccurrenceStatus.upcoming => const [],
      },
      if (occurrence.isHidden)
        Text(strings.t('scheduled.hidden'), style: AppText.caption)
      else if (occurrence.problem case final problem?)
        StatusText(strings.t('scheduled.problems.${problem.api}')),
    ];

    return Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        // A row by itself is as high as a finger, which leaves a gap when only a day stands over the buttons.
        if (lines.isEmpty && buttons.isNotEmpty)
          Padding(
            padding: const EdgeInsetsDirectional.fromSTEB(
              AppSpacing.cardPadding,
              AppSpacing.md,
              AppSpacing.cardPadding,
              AppSpacing.sm,
            ),
            child: Text(day, style: AppText.rowTitle),
          )
        else
          RecordRow(
            title: widget.ofItem ? day : occurrence.item.title,
            onTap: widget.ofItem ? null : () => openScheduledItem(context, occurrence.item.id),
            amount: buttons.isEmpty ? figure : null,
            lines: lines,
          ),
        if (buttons.isNotEmpty)
          Padding(
            padding: const EdgeInsetsDirectional.fromSTEB(
              AppSpacing.cardPadding,
              0,
              AppSpacing.cardPadding,
              AppSpacing.md,
            ),
            child: Row(
              children: [
                Expanded(
                  child: Wrap(spacing: AppSpacing.sm, runSpacing: AppSpacing.sm, children: buttons),
                ),
                const SizedBox(width: AppSpacing.sm),
                ConstrainedBox(constraints: const BoxConstraints(maxWidth: 140), child: figure),
              ],
            ),
          ),
      ],
    );
  }
}
