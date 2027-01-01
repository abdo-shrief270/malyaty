import 'package:flutter/foundation.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:lucide_icons_flutter/lucide_icons.dart';
import 'package:material_ui/material_ui.dart';

import '../../../app/app_strings.dart';
import '../../../core/api/api_failure.dart';
import '../../../core/api/json.dart';
import '../../../core/privacy/balance_visibility.dart';
import '../../../core/widgets/widgets.dart';
import '../../cost_centers/cost_centers_feature.dart' show pickCostCenter;
import '../../currency/currency_feature.dart' show AmountField, currenciesProvider, pickDay;
import '../../projects/projects_feature.dart'
    show
        FieldLabel,
        WorkError,
        WorkTried,
        firstWorkDay,
        isolate,
        lastWorkDay,
        leftWorkMessage,
        pickProject,
        workOwnerProvider;
import '../../transactions/transactions_feature.dart'
    show FilterChips, FilterChoice, Named, OwnerGuard, PickRow, RecordRow, isLost, partError, todayOnPhone;
import '../data/budgets_api.dart';
import '../domain/budget.dart';
import '../domain/plan_draft.dart';
import '../domain/plan_month.dart';
import 'alert_switches.dart';
import 'budgets_providers.dart';
import 'parts.dart';

/// Opens the form for a limit of what [scope] says, in the [currency] of the workspace. Gives the new limit. It needs
/// `budgets.create`. [now] is the month that runs in the workspace: a limit for every month begins with it.
Future<Budget?> addScopeLimit(
  BuildContext context,
  LimitScope scope, {
  required String currency,
  required String now,
}) => _open(context, _LimitForm(scope: scope, currency: currency, month: now));

/// Changes [budget] of what is called [name], or deletes it. [month] is the one it was opened from.
Future<Budget?> changeScopeLimit(
  BuildContext context,
  LimitScope scope,
  Budget budget, {
  required String month,
  required String name,
}) => _open(
  context,
  _LimitForm(scope: scope, currency: budget.amount.currency, budget: budget, month: month, name: name),
);

Future<Budget?> _open(BuildContext context, _LimitForm form) =>
    Navigator.of(context).push(MaterialPageRoute<Budget>(builder: (_) => OwnerGuard(child: form)));

class _LimitForm extends ConsumerStatefulWidget {
  const _LimitForm({required this.scope, required this.currency, required this.month, this.budget, this.name = ''});

  final LimitScope scope;
  final String currency;
  final Budget? budget;

  /// The one it was opened from, and for a new limit the one that runs.
  final String month;
  final String name;

  @override
  ConsumerState<_LimitForm> createState() => _LimitFormState();
}

class _LimitFormState extends ConsumerState<_LimitForm> {
  /// The limit as the phone knows it: a try that got no answer brings a newer one.
  late Budget? _budget = widget.budget;
  Named? _for;
  late BudgetPeriod _period = widget.budget?.period ?? BudgetPeriod.monthly;
  late Money? _amount = widget.budget?.amount;
  late String? _from = _isTotal ? widget.budget?.startsOn : null;
  late String? _to = _isTotal ? widget.budget?.endsOn : null;
  late bool _near = (widget.budget?.thresholds ?? defaultThresholds).contains(80);
  late bool _used = (widget.budget?.thresholds ?? defaultThresholds).contains(100);
  late bool _carry = widget.budget?.rollover ?? false;
  late final Object _before = _typed;
  bool _unreadable = false;

  /// A saved amount stays hidden while amounts are.
  late bool _amountShown = widget.budget == null || !ref.read(balanceHiddenProvider);
  bool _unsure = false;

  /// `save` or `delete`.
  String? _busy;
  Object? _error;

  static const _fields = ['scope_id', 'amount', 'starts_on', 'ends_on'];
  static const _days = {'starts_on', 'ends_on'};

  bool get _isTotal => _period == BudgetPeriod.total;
  Object get _typed => (_for, _period, _amount, _from, _to, _near, _used, _carry);

  @override
  void initState() {
    super.initState();
    _before;
  }

  /// Something of the [fields] is changed: what was wrong there is said no more.
  void _change(Set<String> fields, void Function() change) => setState(() {
    change();
    _error = withoutFields(_error, fields);
  });

  void _show(Object error) {
    setState(() {
      _error = error;
      if (partError(error, 'amount') != null) _amountShown = true;
    });
    if (error is ValidationFailure) toTheTop(context);
  }

  Json get _new => {
    'scope_type': widget.scope.api,
    'scope_id': _for!.id,
    'period': _period.name,
    'amount': _amount!.toJson(),
    'rollover': !_isTotal && _carry,
    'alert_thresholds': thresholdsWith(const [], near: _near, used: _used),
    if (_isTotal) ...{'starts_on': _from, 'ends_on': _to},
  };

  /// What is typed that [budget] does not have.
  Json _changes(Budget budget) {
    final thresholds = thresholdsWith(budget.thresholds, near: _near, used: _used);
    return {
      if (_amount != budget.amount) 'amount': _amount!.toJson(),
      if (!sameThresholds(thresholds, [...budget.thresholds]..sort())) 'alert_thresholds': thresholds,
      if (_isTotal && _from != budget.startsOn) 'starts_on': _from,
      if (_isTotal && _to != budget.endsOn) 'ends_on': _to,
      if (!_isTotal && _carry != budget.rollover) 'rollover': _carry,
    };
  }

  /// After a try that got no answer: two limits for one thing never share a day, so one that is just like this is this
  /// one.
  Future<Budget?> _findSaved(BudgetsApi api, Json wanted) async {
    try {
      return (await api.limits())
          .where(
            (budget) =>
                budget.scope == widget.scope.api &&
                budget.scopeId == wanted['scope_id'] &&
                budget.period.name == wanted['period'] &&
                mapEquals(budget.amount.toJson(), asJson(wanted['amount'])) &&
                (budget.isTotal
                    ? budget.startsOn == wanted['starts_on'] && budget.endsOn == wanted['ends_on']
                    : monthOf(budget.startsOn) == widget.month),
          )
          .firstOrNull;
    } on ApiFailure {
      return null;
    }
  }

  /// The limit as the API has it now. [known] is false when it gave no answer, and then nobody knows whether it is there.
  Future<({bool known, Budget? budget})> _latest(ProviderContainer container) async {
    final plan = await planNow(container, widget.month);
    final budget = plan
        ?.limitsFor(widget.scope)
        .map((item) => item.budget)
        .where((one) => one.id == _budget!.id)
        .firstOrNull;
    return (known: plan != null, budget: budget);
  }

  Map<String, String> _missing() {
    final day = context.t('budgets.projects.pick_day');
    return {
      if (_budget == null && _for == null) 'scope_id': context.t('budgets.${widget.scope.words}.missing'),
      'amount': ?(_unreadable ? context.t('amount.number') : amountProblem(context.strings, _amount)),
      if (_isTotal) ...{
        if (_from == null) 'starts_on': day,
        if (_to == null)
          'ends_on': day
        else if (_from != null && _to!.compareTo(_from!) < 0)
          'ends_on': context.t('budgets.projects.days_order'),
      },
    };
  }

  Future<void> _save() async {
    if (_busy != null) return;
    final missing = _missing();
    if (missing.isNotEmpty) return _show(localValidation(missing));
    final budget = _budget;
    final changes = budget == null ? null : _changes(budget);
    if (changes != null && changes.isEmpty) return closePage(context, budget);
    final wanted = changes ?? _new;
    setState(() {
      _busy = 'save';
      _error = null;
      _unsure = false;
    });
    // The answer may come after the user left the form or the workspace.
    final messages = LateMessages(context);
    final container = ProviderScope.containerOf(context, listen: false);
    final owner = container.read(workOwnerProvider);
    final writes = ref.read(budgetChangesProvider.notifier);
    bool isHere() => container.read(workOwnerProvider) == owner;
    void done(Budget saved) {
      if (!isHere()) return;
      messages.say(messages.strings.t(budget == null ? 'budgets.${widget.scope.words}.added' : 'common.saved'));
      if (mounted) closePage(context, saved);
    }

    try {
      done(budget == null ? await writes.add(wanted) : await writes.change(budget.id, wanted));
    } on ApiFailure catch (failure) {
      if (budget == null && isLost(failure) && isHere()) {
        final saved = await _findSaved(container.read(budgetsApiProvider), wanted);
        if (saved != null) return done(saved);
      }
      if (budget != null && isBehind(failure) && mounted) {
        final (:known, budget: latest) = await _latest(container);
        if (known && latest != null && mounted) {
          if (isLost(failure) && _changes(latest).isEmpty) return done(latest);
          _budget = latest;
        }
      }
      if (!mounted || !isPageOpen(context)) {
        if (isHere() && failure is! UnauthenticatedFailure) {
          messages.say(leftWorkMessage(messages.strings, failure, tried: WorkTried.save, codes: budgetCodes));
        }
        return;
      }
      setState(() {
        _busy = null;
        _unsure = isLost(failure);
      });
      if (!_unsure) _show(failure);
    }
  }

  Future<void> _delete() async {
    final budget = _budget!;
    final confirmed = await showAppConfirm(
      context,
      title: context.t('budgets.projects.remove_title'),
      message: context.t('budgets.projects.remove_text'),
      confirmLabel: context.t('budgets.projects.remove'),
      danger: true,
    );
    if (!confirmed || !mounted || _busy != null) return;
    setState(() {
      _busy = 'delete';
      _error = null;
      _unsure = false;
    });
    final messages = LateMessages(context);
    final container = ProviderScope.containerOf(context, listen: false);
    final owner = container.read(workOwnerProvider);
    bool isHere() => container.read(workOwnerProvider) == owner;
    void done() {
      if (!isHere()) return;
      messages.say(messages.strings.t('budgets.projects.removed'));
      if (mounted) closePage<Budget>(context);
    }

    try {
      await ref.read(budgetChangesProvider.notifier).delete(budget.id);
      done();
    } on ApiFailure catch (failure) {
      if (isLost(failure) && mounted) {
        final (:known, budget: latest) = await _latest(container);
        if (known && latest == null) return done();
      }
      if (!mounted || !isPageOpen(context)) {
        if (isHere() && failure is! UnauthenticatedFailure) {
          messages.say(leftWorkMessage(messages.strings, failure, codes: budgetCodes));
        }
        return;
      }
      setState(() => _busy = null);
      _show(failure);
    }
  }

  Future<void> _pick() async {
    final Named? picked;
    switch (widget.scope) {
      case LimitScope.project:
        final project = await pickProject(context, currentId: _for?.id);
        picked = project == null ? null : (id: project.id, name: project.name);
      case LimitScope.costCenter:
        final costCenter = await pickCostCenter(context, currentId: _for?.id);
        picked = costCenter == null ? null : (id: costCenter.id, name: costCenter.name);
    }
    if (picked != null && mounted) _change(const {'scope_id'}, () => _for = picked);
  }

  Future<void> _pickDay({required bool isFirst}) async {
    final today = todayOnPhone(ref);
    final picked = await pickDay(
      context,
      current: (isFirst ? _from : _to) ?? _from ?? today,
      first: firstWorkDay,
      last: lastWorkDay,
      today: today,
    );
    // What is wrong with one may be where the other is.
    if (picked != null && mounted) _change(_days, () => isFirst ? _from = picked : _to = picked);
  }

  @override
  Widget build(BuildContext context) {
    // The field learns from it how many decimals a currency has.
    ref.watch(currenciesProvider);
    final budget = _budget;
    final mayChange = budget?.canUpdate ?? true;
    return LeaveGuard(
      unsaved: _unreadable || _typed != _before,
      saving: _busy != null,
      child: AppPage(
        title: budget == null
            ? context.t('budgets.${widget.scope.words}.add_title')
            : context.t('budgets.projects.edit_title', {'name': isolate(widget.name)}),
        bottom: Column(
          mainAxisSize: MainAxisSize.min,
          crossAxisAlignment: CrossAxisAlignment.stretch,
          children: [
            if (_unsure)
              UnsureLine(context.t(budget == null ? 'budgets.projects.unsure_new' : 'budgets.unsure'))
            else
              WorkError(_error, fields: _fields, tried: WorkTried.save, codes: budgetCodes),
            if (mayChange)
              AppButton(
                key: Key('${widget.scope.key}-save'),
                label: context.t(budget == null ? 'budgets.projects.add' : 'common.save'),
                loading: _busy == 'save',
                onPressed: _busy == null ? _save : null,
              ),
          ],
        ),
        // In one piece: a list would forget what is typed in a field that is scrolled away.
        children: [
          Column(
            crossAxisAlignment: CrossAxisAlignment.stretch,
            children: [
              if (mayChange) ..._form(context),
              if (budget?.canDelete ?? false) ...[
                const SectionGap(factor: 1.5),
                AppButton(
                  key: Key('${widget.scope.key}-delete'),
                  label: context.t('budgets.projects.remove'),
                  kind: AppButtonKind.danger,
                  icon: LucideIcons.trash2,
                  loading: _busy == 'delete',
                  onPressed: _busy == null ? _delete : null,
                ),
              ],
            ],
          ),
        ],
      ),
    );
  }

  List<Widget> _form(BuildContext context) {
    final budget = _budget;
    String? day(String? day) => day == null ? null : formatIsoDay(context.strings, day);
    return [
      if (budget != null && !_isTotal) ...[
        Text(context.t('budgets.projects.from_now'), style: AppText.body.copyWith(color: AppColors.muted)),
        const SectionGap(),
      ],
      if (budget == null) ...[
        AppListCard(
          children: [
            PickRow(
              key: Key('limit-${widget.scope.api}'),
              title: context.t('budgets.${widget.scope.words}.one'),
              value: _for?.name,
              none: context.t('budgets.${widget.scope.words}.pick'),
              error: partError(_error, 'scope_id'),
              onPick: _pick,
            ),
          ],
        ),
        const SectionGap(),
        FieldLabel(context.t('budgets.projects.period')),
        FilterChips(
          label: context.t('budgets.projects.period'),
          children: [
            for (final period in BudgetPeriod.values)
              FilterChoice(
                key: Key('limit-${period.name}'),
                label: context.t('budgets.projects.periods.${period.name}'),
                selected: _period == period,
                onTap: () => _change(_days, () => _period = period),
              ),
          ],
        ),
        const SectionGap(),
      ],
      if (_amountShown)
        AmountField(
          key: const Key('limit-amount'),
          label: context.t(_isTotal ? 'budgets.projects.amount_total' : 'budgets.projects.amount'),
          currency: widget.currency,
          initialAmount: _amount?.amount,
          error: partError(_error, 'amount'),
          onUnreadable: (unreadable) => _unreadable = unreadable,
          onChanged: (amount) => _change(const {'amount'}, () => _amount = amount),
        )
      else
        AppListCard(
          children: [
            RecordRow(
              key: const Key('limit-amount-hidden'),
              title: context.t(_isTotal ? 'budgets.projects.amount_total' : 'budgets.projects.amount'),
              lines: [Text(context.t('transactions.amount_show'), style: AppText.caption)],
              amount: MoneyText(_amount!, sign: MoneySign.none),
              onTap: () => setState(() => _amountShown = true),
            ),
          ],
        ),
      if (_isTotal) ...[
        const SectionGap(),
        AppListCard(
          children: [
            PickRow(
              key: const Key('limit-from'),
              title: context.t('budgets.projects.from'),
              value: day(_from),
              none: context.t('budgets.projects.pick_day'),
              error: partError(_error, 'starts_on'),
              onPick: () => _pickDay(isFirst: true),
            ),
            PickRow(
              key: const Key('limit-to'),
              title: context.t('budgets.projects.to'),
              value: day(_to),
              none: context.t('budgets.projects.pick_day'),
              error: partError(_error, 'ends_on'),
              onPick: () => _pickDay(isFirst: false),
            ),
          ],
        ),
      ],
      const SectionGap(),
      AlertSwitches(
        near: _near,
        used: _used,
        carry: _carry,
        onNear: (on) => setState(() => _near = on),
        onUsed: (on) => setState(() => _used = on),
        onCarry: _isTotal ? null : (on) => setState(() => _carry = on),
      ),
    ];
  }
}
