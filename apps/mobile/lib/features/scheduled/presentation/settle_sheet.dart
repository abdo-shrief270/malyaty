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
    show OnceKey, OwnerGuard, PickRow, dayName, firstEntryDay, maxEntryAmount, mayBeRecorded, partError, todayOnPhone;
import '../domain/scheduled_item.dart';
import 'parts.dart';
import 'plan_parts.dart';
import 'scheduled_providers.dart';

/// Asks what it took to pay all that is left of [item] at once, with what it costs today filled in. It needs
/// `can.settle_early`.
Future<void> settleEarly(BuildContext context, ScheduledItem item) => showModalBottomSheet<void>(
  context: context,
  isScrollControlled: true,
  useSafeArea: true,
  // Pulling it down would throw away what was typed without a question.
  enableDrag: false,
  showDragHandle: false,
  builder: (_) => OwnerGuard(
    isSheet: true,
    child: _SettleSheet(item: item, plan: item.plan!),
  ),
);

/// Somebody else decided first, or it cannot be done like this: what the sheet asks is no question any more.
bool _isBehind(ApiFailure failure) =>
    failure is NotFoundFailure ||
    const {
      'nothing_to_settle',
      'occurrence_changed',
      'transaction_is_void',
      'transaction_wrong_status',
    }.contains(failure.code);

class _SettleSheet extends ConsumerStatefulWidget {
  const _SettleSheet({required this.item, required this.plan});

  final ScheduledItem item;
  final ItemPlan plan;

  @override
  ConsumerState<_SettleSheet> createState() => _SettleSheetState();
}

class _SettleSheetState extends ConsumerState<_SettleSheet> {
  ScheduledItem get _item => widget.item;
  FlowDirection get _direction => _item.direction;
  Money get _left => widget.plan.left;
  late final Money _cost = widget.plan.toSettle ?? _left;

  late Money? _amount = _cost;
  late String? _accountId = _item.account.id;

  /// Null for today of the workspace.
  String? _day;
  late bool _amountShown = !ref.read(balanceHiddenProvider);
  final _once = OnceKey();
  bool _touched = false;
  bool _busy = false;

  /// Nobody knows whether a try was recorded. It is said until it is known, whatever became of a later one.
  bool _unsure = false;
  Object? _error;

  AccountList? get _accounts => ref.read(accountsProvider).value;

  /// An account in the archive takes nothing new: another one has to be chosen.
  void _checkAccount() {
    if (_accounts?.find(_accountId)?.isArchived ?? false) _accountId = null;
  }

  @override
  void initState() {
    super.initState();
    _checkAccount();
  }

  void _change(Set<String> fields, VoidCallback change) => setState(() {
    change();
    _touched = true;
    _error = withoutFields(_error, fields);
  });

  Future<void> _save() async {
    final amount = _amount;
    final account = _accounts?.find(_accountId);
    final missing = {
      'amount': ?switch (amount?.amount) {
        null => context.t('validation.required'),
        <= 0 => context.t('transactions.error.amount'),
        > maxEntryAmount => context.t('amount.too_large'),
        _ => null,
      },
      if (_accountId == null)
        'account_id': context.t('transactions.pick_account')
      else if (account != null && account.currency != _left.currency)
        'account_id': context.t('scheduled.plan.missing.currency', {
          'currency': currencyName(context.strings, _left.currency),
        }),
    };
    if (missing.isNotEmpty) {
      return setState(() {
        _error = localValidation(missing);
        _amountShown = _amountShown || missing.containsKey('amount');
      });
    }
    final Json body = {
      // Always the one on the screen: what it costs is another tomorrow.
      'amount': amount!.toJson(),
      if (_accountId != _item.account.id) 'account_id': _accountId,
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
      await ref.read(scheduledChangesProvider.notifier).settle(_item.id, body, once: _once);
      if (!isHere()) return;
      messages.say(messages.strings.t('scheduled.settle.done.${_direction.name}'));
      if (mounted) closePage<void>(context);
    } on ApiFailure catch (failure) {
      if (!isHere() || failure is UnauthenticatedFailure) return;
      if (!mounted || !isPageOpen(context) || _isBehind(failure)) {
        messages.say(scheduledFailureMessage(messages.strings, failure));
        if (mounted) closePage<void>(context);
        return;
      }
      // The item itself refuses to be settled twice.
      _once.forgetIfStuck(failure, now());
      setState(() {
        _busy = false;
        _unsure = _unsure || mayBeRecorded(failure);
        _error = mayBeRecorded(failure) ? null : failure;
        if (partError(failure, 'amount') != null) _amountShown = true;
      });
    }
  }

  Future<void> _pickAccount() async {
    final picked = await pickAccount(
      context,
      title: context.t('scheduled.form.account.${_direction.name}'),
      currentId: _accountId,
    );
    if (picked != null && mounted) _change(const {'account_id'}, () => _accountId = picked.id);
  }

  Future<void> _pickDay() async {
    final today = todayOnPhone(ref);
    final picked = await pickDay(context, current: _day ?? today, first: firstEntryDay, last: today, today: today);
    if (picked != null && mounted) _change(const {'occurred_on'}, () => _day = picked);
  }

  String _text(BuildContext context) {
    final format = ref.watch(moneyFormatterProvider).format;
    final isLoan = _item.kind == ScheduledKind.loan;
    final left = context.t(isLoan ? 'scheduled.settle.text_loan.${_direction.name}' : 'scheduled.settle.text', {
      'amount': format(_left),
    });
    // No part of the debt: interest of payments whose day has come, or the fee of the bank.
    final extra = _cost.amount - _left.amount;
    if (extra <= 0) return left;
    final more = context.t(isLoan ? 'scheduled.settle.with_interest' : 'scheduled.settle.with_fee', {
      'extra': format(Money(extra, _left.currency)),
      'amount': format(_cost),
    });
    return '$left $more';
  }

  @override
  Widget build(BuildContext context) {
    // The field learns from it how many decimals a currency has.
    ref.watch(currenciesProvider);
    final accounts = ref.watch(accountsProvider).value;
    ref.listen(accountsProvider, (_, _) => setState(_checkAccount));
    final account = accounts?.find(_accountId);
    final today = todayOnPhone(ref);
    // The item is private, and what goes into a shared account everybody sees, by its name too.
    final becomesShared = _item.isPrivate && account != null && !account.isPrivate;
    final amountLabel = context.t('scheduled.settle.amount.${_direction.name}');
    return LeaveGuard(
      unsaved: _touched,
      saving: _busy,
      child: Padding(
        padding: EdgeInsetsDirectional.only(bottom: MediaQuery.viewInsetsOf(context).bottom),
        child: SingleChildScrollView(
          key: const Key('settle-sheet'),
          padding: const EdgeInsetsDirectional.all(AppSpacing.gutter),
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.stretch,
            mainAxisSize: MainAxisSize.min,
            children: [
              Semantics(
                header: true,
                child: Text(
                  context.t('scheduled.settle.title.${_direction.name}', {'title': isolated(_item.title)}),
                  style: AppText.sectionTitle,
                ),
              ),
              Text(_text(context), style: AppText.body.copyWith(color: AppColors.muted)),
              const SizedBox(height: AppSpacing.lg),
              if (_amountShown)
                AmountField(
                  key: const Key('settle-amount'),
                  label: amountLabel,
                  currency: _left.currency,
                  initialAmount: _amount?.amount,
                  help: switch (_item.kind) {
                    ScheduledKind.loan => context.t('scheduled.settle.amount_hint'),
                    ScheduledKind.cardInstallment => context.t('scheduled.settle.amount_hint_card'),
                    _ => null,
                  },
                  error: partError(_error, 'amount'),
                  onChanged: (amount) => _change(const {'amount'}, () => _amount = amount),
                )
              else
                HiddenAmount(
                  key: const Key('settle-amount-hidden'),
                  title: amountLabel,
                  amount: _amount,
                  onShow: () => setState(() => _amountShown = true),
                ),
              const SizedBox(height: AppSpacing.md),
              AppListCard(
                children: [
                  PickRow(
                    key: const Key('settle-account'),
                    leading: _accountId == null ? null : AccountIcon(account?.type ?? _item.account.type),
                    title: context.t('scheduled.form.account.${_direction.name}'),
                    value: account?.name ?? (_accountId == _item.account.id ? _item.account.name : null),
                    none: context.t('transactions.pick_account'),
                    isPrivate: account?.isPrivate ?? false,
                    error: partError(_error, 'account_id'),
                    onPick: _busy ? null : _pickAccount,
                  ),
                  PickRow(
                    key: const Key('settle-day'),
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
                    key: const Key('settle-shared'),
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
                    child: NoticeCard(key: const Key('settle-unsure'), message: context.t('scheduled.confirm.unsure')),
                  ),
                ),
              if (!const ['amount', 'account_id', 'occurred_on'].any((name) => partError(_error, name) != null))
                ScheduledError(_error),
              Row(
                children: [
                  Expanded(
                    flex: 2,
                    child: AppButton(
                      key: const Key('settle-save'),
                      label: context.t('scheduled.confirm.save'),
                      loading: _busy,
                      onPressed: _save,
                    ),
                  ),
                  const SizedBox(width: AppSpacing.md),
                  Expanded(
                    child: AppButton(
                      key: const Key('settle-cancel'),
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
