import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:lucide_icons_flutter/lucide_icons.dart';
import 'package:material_ui/material_ui.dart';

import '../../../app/app_strings.dart';
import '../../../core/api/api_failure.dart';
import '../../../core/api/json.dart';
import '../../../core/money/money_formatter.dart';
import '../../../core/privacy/balance_visibility.dart';
import '../../../core/session/session_providers.dart';
import '../../../core/widgets/widgets.dart';
import '../../currency/currency_feature.dart' show AmountField, currenciesProvider, pickDay;
import '../../projects/projects_feature.dart' show WorkError, WorkFeed, isolate, workOwnerProvider;
import '../../transactions/transactions_feature.dart'
    show
        Loading,
        OfflineNotice,
        OnceKey,
        OwnerGuard,
        PickRow,
        RecordRow,
        UnsureNotice,
        dayName,
        firstEntryDay,
        mayBeRecorded,
        partError,
        todayOnPhone;
import '../domain/goal.dart';
import 'goal_form_screen.dart';
import 'goal_screen.dart';
import 'goals_providers.dart';
import 'parts.dart';
import 'pickers.dart';

/// Opens the form that notes money put aside for [goal]. Without one it is chosen there, from the goals that still take
/// money. It needs `goals.create`.
Future<void> putAside(BuildContext context, {Goal? goal}) => Navigator.of(context).push(
  MaterialPageRoute<void>(
    builder: (_) => OwnerGuard(child: goal == null ? const _AnyGoal() : _ContributionForm(goals: [goal])),
  ),
);

/// Asks for the goals first: the quick action of the home page knows none.
class _AnyGoal extends ConsumerStatefulWidget {
  const _AnyGoal();

  @override
  ConsumerState<_AnyGoal> createState() => _AnyGoalState();
}

class _AnyGoalState extends ConsumerState<_AnyGoal> {
  /// The goals the form opened with. What is typed stays while the list loads again.
  List<Goal>? _goals;

  @override
  Widget build(BuildContext context) {
    final feed = ref.watch(goalFeedProvider(GoalShow.current));
    final found = _goals ?? [...?feed.value?.items.where((goal) => goal.takesMoney)];
    if (found.isNotEmpty) return _ContributionForm(goals: _goals = found, isFixed: false);
    void retry() => ref.invalidate(goalFeedLoaderProvider(GoalShow.current));
    final canAdd = ref.watch(canProvider('goals.create'));
    return AppPage(
      title: context.t('goals.put_aside'),
      children: [
        Loading<WorkFeed<Goal>>(
          value: feed,
          onRetry: retry,
          // The list the phone kept does not say which goals take money.
          builder: (context, feed) => feed.fromCache
              ? OfflineNotice(onRetry: retry)
              : EmptyState(
                  message: context.t(feed.items.isEmpty ? 'goals.empty' : 'goals.put.none_left'),
                  actionLabel: canAdd ? context.t('goals.add') : null,
                  actionIcon: LucideIcons.plus,
                  // The new one is in the list then, and the form opens for it.
                  onAction: canAdd ? () => addGoal(context) : null,
                ),
        ),
      ],
    );
  }
}

class _ContributionForm extends ConsumerStatefulWidget {
  const _ContributionForm({required this.goals, this.isFixed = true});

  /// The goals to choose from, or the one it is for.
  final List<Goal> goals;
  final bool isFixed;

  @override
  ConsumerState<_ContributionForm> createState() => _ContributionFormState();
}

class _ContributionFormState extends ConsumerState<_ContributionForm> {
  late Goal? _goal = widget.goals.length == 1 ? widget.goals.single : null;
  Money? _amount;

  /// An amount that came from a transaction stays hidden while amounts are.
  bool _amountShown = true;
  int _amountRound = 0;

  /// Null for today, which the API knows better: it may be another day in the workspace.
  String? _day;
  final _note = TextEditingController();
  MovedMoney? _transaction;
  final _once = OnceKey();
  ({ApiFailure failure, bool isStuck})? _unsure;
  bool _touched = false;
  bool _busy = false;
  Object? _error;

  static const _fields = ['goal', 'amount', 'contributed_on', 'note', 'transaction_id'];

  @override
  void dispose() {
    _note.dispose();
    super.dispose();
  }

  String? _tooMuch() {
    final moved = _transaction?.amount;
    return moved == null || (_amount?.amount ?? 0) <= moved.amount
        ? null
        : context.t('goals.put.more_than_transaction', {'amount': ref.read(moneyFormatterProvider).format(moved)});
  }

  /// Something of [fields] is changed: what was wrong there is said no more.
  void _change(Set<String> fields, void Function() change) => setState(() {
    change();
    _touched = true;
    _error = withoutFields(_error, fields);
  });

  void _show(Object error) {
    setState(() {
      _error = error;
      // Nothing that is wrong may be hidden.
      if (partError(error, 'amount') != null) _amountShown = true;
    });
    if (error is ValidationFailure) toTheTop(context);
  }

  /// Somebody looked, and it is not there: it is noted as something new.
  void _saveAsNew() {
    _once.forget();
    _save();
  }

  Future<void> _save() async {
    if (_busy) return;
    final goal = _goal;
    final day = _day;
    final missing = {
      if (goal == null) 'goal': context.t('goals.put.missing_goal'),
      'amount': ?amountProblem(context.strings, _amount) ?? _tooMuch(),
      if (day != null && day.compareTo(todayOnPhone(ref)) > 0) 'contributed_on': context.t('goals.put.day_to_come'),
    };
    if (missing.isNotEmpty) return _show(localValidation(missing));
    final note = _note.text.trim();
    final Json body = {
      'amount': _amount!.toJson(),
      'contributed_on': ?day,
      if (note.isNotEmpty) 'note': note,
      'transaction_id': ?_transaction?.id,
    };
    setState(() {
      _busy = true;
      _error = null;
    });
    // The answer may come after the user left the form or the workspace.
    final messages = LateMessages(context);
    final container = ProviderScope.containerOf(context, listen: false);
    final owner = container.read(workOwnerProvider);
    bool isHere() => container.read(workOwnerProvider) == owner;
    try {
      final now = await ref.read(goalChangesProvider.notifier).putAside(goal!.id, body, once: _once);
      if (!isHere()) return;
      messages.say(
        messages.strings.t(now.isReached ? 'goals.put.reached' : 'goals.put.done', {'name': isolate(now.name)}),
      );
      if (mounted) closePage<void>(context);
    } on ApiFailure catch (failure) {
      if (!mounted || !isPageOpen(context)) {
        if (isHere() && failure is! UnauthenticatedFailure) {
          messages.say(leftGoalMessage(messages.strings, failure, lost: 'goals.unsure.put_left'));
        }
        return;
      }
      setState(() {
        _busy = false;
        // Said until it is known: what an earlier try noted is there, whatever became of this one.
        if (mayBeRecorded(failure)) {
          _unsure = (failure: failure, isStuck: _once.isStuck(failure, ref.read(clockProvider)()));
        }
      });
      mayBeRecorded(failure) ? toTheTop(context) : _show(failure);
    }
  }

  Future<void> _pickGoal() async {
    final picked = await pickGoal(context, currentId: _goal?.id);
    if (picked == null || !mounted) return;
    final isOther = picked.currency != _goal?.currency;
    _change(
      {
        'goal',
        if (isOther) ...const {'amount', 'transaction_id'},
      },
      () {
        if (isOther) {
          // A transaction is offered by its currency.
          _transaction = null;
          // The same digits mean another amount now. The field reads them again, and where there is none they are gone.
          if (!_amountShown) _amount = null;
          _amountShown = true;
        }
        _goal = picked;
      },
    );
  }

  Future<void> _pickDay() async {
    final today = todayOnPhone(ref);
    final picked = await pickDay(context, current: _day ?? today, first: firstEntryDay, last: today, today: today);
    if (picked == null || !mounted) return;
    _change(const {'contributed_on'}, () => _day = picked);
  }

  /// The transaction says how much and when, where nobody did.
  Future<void> _pickTransaction(String currency) async {
    final picked = await pickMovedMoney(context, currency: currency, currentId: _transaction?.id);
    if (picked == null || !mounted) return;
    _change(const {'transaction_id', 'amount', 'contributed_on'}, () {
      _transaction = picked;
      if (_amount == null) {
        _amount = picked.amount;
        _amountRound++;
        _amountShown = !ref.read(balanceHiddenProvider);
      }
      if (_day == null && picked.day.compareTo(todayOnPhone(ref)) <= 0) _day = picked.day;
    });
  }

  @override
  Widget build(BuildContext context) {
    // The field learns from it how many decimals a currency has.
    ref.watch(currenciesProvider);
    final goal = _goal;
    return LeaveGuard(
      unsaved: _touched || _note.text.trim().isNotEmpty,
      saving: _busy,
      child: AppPage(
        title: widget.isFixed && goal != null
            ? context.t('goals.put.title', {'name': isolate(goal.name)})
            : context.t('goals.put_aside'),
        bottom: Column(
          mainAxisSize: MainAxisSize.min,
          crossAxisAlignment: CrossAxisAlignment.stretch,
          children: [
            WorkError(_error, fields: _fields, codes: goalCodes),
            AppButton(
              key: const Key('contribution-save'),
              label: context.t('goals.put_aside'),
              loading: _busy,
              onPressed: _save,
            ),
          ],
        ),
        // In one piece: a list would forget what is typed in a field that is scrolled away.
        children: [Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: _content(context, goal))],
      ),
    );
  }

  List<Widget> _content(BuildContext context, Goal? goal) {
    final today = todayOnPhone(ref);
    final currency = goal?.currency ?? widget.goals.first.currency;
    final transaction = _transaction;
    return [
      if (_unsure case (:final failure, :final isStuck)) ...[
        UnsureNotice(
          failure,
          isStuck: isStuck,
          message: context.t(unsureGoalKey('goals.put.unsure', failure, isStuck: isStuck)),
          lookLabel: context.t('goals.put.unsure.look'),
          lookPermission: 'goals.view',
          onLook: () => openGoal(context, goal!.id),
          againLabel: context.t('goals.put.unsure.again'),
          onAgain: _busy ? null : _saveAsNew,
        ),
        const SectionGap(),
      ],
      Text(context.t('goals.put.text'), style: AppText.body.copyWith(color: AppColors.muted)),
      const SizedBox(height: AppSpacing.sm),
      if (widget.isFixed)
        GoalHint(goal!)
      else
        AppListCard(
          children: [
            PickRow(
              key: const Key('contribution-goal'),
              title: context.t('goals.put.goal'),
              value: goal?.name,
              none: context.t('goals.put.choose'),
              note: goal == null ? null : goalHint(context, ref, goal),
              error: partError(_error, 'goal'),
              onPick: _pickGoal,
            ),
          ],
        ),
      const SectionGap(),
      if (_amountShown)
        AmountField(
          key: ValueKey('contribution-amount $_amountRound'),
          label: context.t('goals.put.amount'),
          currency: currency,
          initialAmount: _amount?.amount,
          error: partError(_error, 'amount'),
          onChanged: (amount) => _change(const {'amount'}, () => _amount = amount),
        )
      else
        AppListCard(
          children: [
            RecordRow(
              key: const Key('contribution-amount-hidden'),
              title: context.t('goals.put.amount'),
              lines: [Text(context.t('transactions.amount_show'), style: AppText.caption)],
              amount: MoneyText(_amount!, sign: MoneySign.none),
              onTap: () => setState(() => _amountShown = true),
            ),
          ],
        ),
      const SectionGap(),
      AppTextField(
        key: const Key('contribution-note'),
        controller: _note,
        label: context.t('goals.put.note'),
        hint: context.t('goals.put.note_hint'),
        error: partError(_error, 'note'),
        maxLength: 200,
        textInputAction: TextInputAction.done,
        onChanged: (_) => _change(const {'note'}, () {}),
      ),
      const SectionGap(),
      AppListCard(
        children: [
          PickRow(
            key: const Key('contribution-day'),
            title: context.t('goals.put.day'),
            value: dayName(context, _day ?? today, today),
            error: partError(_error, 'contributed_on'),
            onPick: _pickDay,
          ),
          if (goal != null && ref.watch(canProvider('transactions.view')))
            PickRow(
              key: const Key('contribution-transaction-row'),
              title: context.t('goals.put.transaction'),
              value: transaction?.name,
              none: context.t('goals.put.no_transaction'),
              note: context.t('goals.put.transaction_hint'),
              clearLabel: context.t('goals.transaction.clear'),
              error: partError(_error, 'transaction_id'),
              onPick: () => _pickTransaction(currency),
              onClear: () => _change(const {'transaction_id', 'amount'}, () => _transaction = null),
            ),
        ],
      ),
    ];
  }
}
