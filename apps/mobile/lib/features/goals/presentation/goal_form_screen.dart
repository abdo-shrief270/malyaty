import 'package:flutter/foundation.dart' show mapEquals;
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';

import '../../../app/app_strings.dart';
import '../../../core/api/api_failure.dart';
import '../../../core/api/json.dart';
import '../../../core/privacy/balance_visibility.dart';
import '../../../core/session/session_providers.dart';
import '../../../core/widgets/widgets.dart';
import '../../accounts/accounts_feature.dart' show pickAccount;
import '../../currency/currency_feature.dart' show AmountField, currenciesProvider, pickCurrency, pickDay;
import '../../projects/projects_feature.dart' show WorkError, WorkTried, lastWorkDay, workOwnerProvider;
import '../../transactions/transactions_feature.dart'
    show
        Named,
        OnceKey,
        OwnerGuard,
        PickRow,
        RecordRow,
        UnsureNotice,
        baseCurrencyProvider,
        mayBeRecorded,
        partError,
        todayOnPhone;
import '../domain/goal.dart';
import 'goals_providers.dart';
import 'goals_screen.dart';
import 'parts.dart';

/// Opens the form for a new goal. Returns it once it is there. It needs `goals.create`.
Future<Goal?> addGoal(BuildContext context) => _open(context, null);

/// Changes [goal]. It needs its `canUpdate`.
Future<Goal?> changeGoal(BuildContext context, Goal goal) => _open(context, goal);

Future<Goal?> _open(BuildContext context, Goal? goal) =>
    Navigator.of(context).push(MaterialPageRoute<Goal>(builder: (_) => OwnerGuard(child: _GoalForm(goal))));

class _GoalForm extends ConsumerStatefulWidget {
  const _GoalForm(this.goal);

  /// Null for a new one.
  final Goal? goal;

  @override
  ConsumerState<_GoalForm> createState() => _GoalFormState();
}

class _GoalFormState extends ConsumerState<_GoalForm> {
  late final _name = TextEditingController(text: widget.goal?.name);
  late Money? _target = widget.goal?.target;
  late String _currency = widget.goal?.currency ?? ref.read(baseCurrencyProvider);
  late String? _day = widget.goal?.day;
  late Named? _account = widget.goal?.account;

  /// The amount of a goal that exists stays hidden here too, until the person wants to change it.
  late bool _amountShown = widget.goal == null || !ref.read(balanceHiddenProvider);

  /// Something was typed that is no amount.
  bool _amountTouched = false;

  /// Everybody in the workspace sees a goal and where it is kept.
  bool _isPrivate = false;
  final _once = OnceKey();
  ({ApiFailure failure, bool isStuck})? _unsure;
  bool _busy = false;
  Object? _error;
  late final Json _before = _now();

  static const _fields = ['name', 'target', 'target_on', 'account_id'];

  /// The API keeps the currency once something was put in.
  bool get _isStarted => (widget.goal?.saved.amount ?? 0) > 0;

  @override
  void initState() {
    super.initState();
    _before;
  }

  @override
  void dispose() {
    _name.dispose();
    super.dispose();
  }

  Json _now() => {'name': _name.text.trim(), 'target': _target, 'target_on': _day, 'account_id': _account?.id};

  /// Something of [field] is changed: what was wrong there is said no more.
  void _change(String field, void Function() change) => setState(() {
    change();
    _error = withoutFields(_error, {field});
  });

  void _show(Object error) {
    setState(() => _error = error);
    if (error is ValidationFailure) toTheTop(context);
  }

  /// Somebody looked, and it is not there: it is added as something new.
  void _saveAsNew() {
    _once.forget();
    _save();
  }

  Future<void> _save() async {
    if (_busy) return;
    final goal = widget.goal;
    final day = _day;
    final missing = {
      if (_name.text.trim().isEmpty) 'name': context.t('goals.form.missing_name'),
      'target': ?amountProblem(context.strings, _target),
      if (day != null && day != goal?.day && day.compareTo(todayOnPhone(ref)) < 0)
        'target_on': context.t('goals.form.day_passed'),
      if (_isPrivate) 'account_id': context.t('goals.form.private_account'),
    };
    if (missing.isNotEmpty) return _show(localValidation(missing));
    final Json body = {
      for (final MapEntry(:key, :value) in _now().entries)
        // An account that is hidden from the member looks like none, and has to stay.
        if (goal == null ? value != null : value != _before[key]) key: value is Money ? value.toJson() : value,
    };
    if (body.isEmpty) return closePage(context, goal);

    setState(() {
      _busy = true;
      _error = null;
    });
    // The answer may come after the user left the form or the workspace.
    final messages = LateMessages(context);
    final container = ProviderScope.containerOf(context, listen: false);
    final owner = container.read(workOwnerProvider);
    bool isHere() => container.read(workOwnerProvider) == owner;
    final changes = ref.read(goalChangesProvider.notifier);
    try {
      final saved = goal == null ? await changes.create(body, once: _once) : await changes.save(goal.id, body);
      if (!isHere()) return;
      messages.say(messages.strings.t(goal == null ? 'goals.added' : 'common.saved'));
      if (mounted) closePage(context, saved);
    } on ApiFailure catch (failure) {
      if (!mounted || !isPageOpen(context)) {
        if (isHere() && failure is! UnauthenticatedFailure) {
          messages.say(
            leftGoalMessage(
              messages.strings,
              failure,
              lost: goal == null ? 'goals.unsure.new_left' : null,
              tried: WorkTried.save,
            ),
          );
        }
        return;
      }
      final isUnsure = goal == null && mayBeRecorded(failure);
      setState(() {
        _busy = false;
        // Said until it is known: what an earlier try added is there, whatever became of this one.
        if (isUnsure) _unsure = (failure: failure, isStuck: _once.isStuck(failure, ref.read(clockProvider)()));
      });
      isUnsure ? toTheTop(context) : _show(failure);
    }
  }

  Future<void> _pickDay() async {
    final today = todayOnPhone(ref);
    final picked = await pickDay(context, current: _day ?? today, first: today, last: lastWorkDay, today: today);
    if (picked != null && mounted) _change('target_on', () => _day = picked);
  }

  Future<void> _pickCurrency() async {
    final picked = await pickCurrency(context, current: _currency);
    if (picked == null || picked.code == _currency || !mounted) return;
    _change('target', () {
      _currency = picked.code;
      // The digits mean another amount now, and only a field that is there reads them again.
      _amountShown = true;
    });
  }

  Future<void> _pickAccount() async {
    final picked = await pickAccount(context, title: context.t('goals.form.account'), currentId: _account?.id);
    if (picked == null || !mounted) return;
    _change('account_id', () {
      _account = (id: picked.id, name: picked.name);
      _isPrivate = picked.isPrivate && picked.id != widget.goal?.account?.id;
    });
  }

  @override
  Widget build(BuildContext context) {
    // The field learns from it how many decimals a currency has.
    ref.watch(currenciesProvider);
    final isNew = widget.goal == null;
    return LeaveGuard(
      unsaved: _amountTouched || !mapEquals(_now(), _before),
      saving: _busy,
      child: AppPage(
        title: context.t(isNew ? 'goals.add' : 'goals.form.edit_title'),
        bottom: Column(
          mainAxisSize: MainAxisSize.min,
          crossAxisAlignment: CrossAxisAlignment.stretch,
          children: [
            WorkError(_error, fields: _fields, tried: WorkTried.save, codes: goalCodes),
            AppButton(
              key: const Key('goal-save'),
              label: context.t(isNew ? 'goals.form.add' : 'common.save'),
              loading: _busy,
              onPressed: _save,
            ),
          ],
        ),
        // In one piece: a list would forget what is typed in a field that is scrolled away.
        children: [Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: _content(context))],
      ),
    );
  }

  List<Widget> _content(BuildContext context) {
    final day = _day;
    return [
      if (_unsure case (:final failure, :final isStuck)) ...[
        UnsureNotice(
          failure,
          isStuck: isStuck,
          message: context.t(unsureGoalKey('goals.form.unsure', failure, isStuck: isStuck)),
          lookLabel: context.t('goals.form.unsure.look'),
          lookPermission: 'goals.view',
          onLook: () => openGoals(context),
          againLabel: context.t('goals.form.unsure.again'),
          onAgain: _busy ? null : _saveAsNew,
        ),
        const SectionGap(),
      ],
      AppTextField(
        key: const Key('goal-name'),
        controller: _name,
        label: context.t('goals.form.name'),
        hint: context.t('goals.form.name_hint'),
        error: partError(_error, 'name'),
        maxLength: 150,
        autofocus: widget.goal == null,
        textInputAction: TextInputAction.next,
        onChanged: (_) => _change('name', () {}),
      ),
      const SectionGap(),
      if (_amountShown)
        AmountField(
          key: const Key('goal-amount'),
          label: context.t('goals.form.target'),
          currency: _currency,
          initialAmount: _target?.amount,
          error: partError(_error, 'target'),
          help: _isStarted ? context.t('goals.form.currency_stays') : null,
          onCurrencyTap: _isStarted ? null : _pickCurrency,
          onChanged: (amount) => _change('target', () {
            _target = amount;
            _amountTouched = amount == null;
          }),
        )
      else
        AppListCard(
          children: [
            RecordRow(
              key: const Key('goal-amount-hidden'),
              title: context.t('goals.form.target'),
              lines: [Text(context.t('transactions.amount_show'), style: AppText.caption)],
              amount: MoneyText(_target!, sign: MoneySign.none),
              onTap: () => setState(() => _amountShown = true),
            ),
          ],
        ),
      const SectionGap(),
      AppListCard(
        children: [
          PickRow(
            key: const Key('goal-day'),
            title: context.t('goals.form.day'),
            value: day == null ? null : formatIsoDay(context.strings, day),
            none: context.t('goals.form.no_day'),
            clearLabel: context.t('goals.form.clear_day'),
            error: partError(_error, 'target_on'),
            onPick: _pickDay,
            onClear: () => _change('target_on', () => _day = null),
          ),
          if (ref.watch(canProvider('accounts.view')))
            PickRow(
              key: const Key('goal-account-row'),
              title: context.t('goals.form.account'),
              value: _account?.name,
              none: context.t('goals.form.no_account'),
              note: context.t('goals.form.account_hint'),
              clearLabel: context.t('goals.form.clear_account'),
              error: partError(_error, 'account_id') ?? (_isPrivate ? context.t('goals.form.private_account') : null),
              onPick: _pickAccount,
              onClear: () => _change('account_id', () {
                _account = null;
                _isPrivate = false;
              }),
            ),
        ],
      ),
    ];
  }
}
