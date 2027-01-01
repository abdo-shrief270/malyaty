import 'dart:async';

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
import '../../categories/categories_feature.dart' show BudgetGroup, CategoryList, categoriesLoaderProvider;
import '../../currency/currency_feature.dart' show currenciesProvider;
import '../../projects/projects_feature.dart'
    show Loaded, WorkError, WorkRecordLoader, WorkTried, isolate, leftWorkMessage, onlyOf, workOwnerProvider;
import '../../transactions/transactions_feature.dart' show Loading, OwnerGuard, RoundIcon, maxEntryAmount;
import '../data/budgets_api.dart';
import '../domain/budget.dart';
import '../domain/plan_draft.dart';
import '../domain/plan_month.dart';
import 'alert_switches.dart';
import 'parts.dart';
import 'plan_rows.dart';
import 'plan_saving.dart';

/// Opens the page that sets up how the workspace plans, and the plan itself. Choosing a way takes `budgets.manage`; who
/// may only change envelopes (`budgets.update`) sees those, while they are the way.
Future<void> openBudgetSetup(BuildContext context) =>
    Navigator.of(context).push(MaterialPageRoute<void>(builder: (_) => const OwnerGuard(child: _Setup())));

/// What the page starts with.
typedef _Start = ({MonthPlan plan, CategoryList categories, Map<String, Money>? lastMonth});

/// Asked for anew every time the page opens, and not again while somebody types.
class _StartLoader extends WorkRecordLoader<_Start> {
  @override
  bool get isOfOneWorkspace => true;

  @override
  void listen() {}

  @override
  Future<_Start> fetch(bool Function() goOn) async {
    final api = ref.read(budgetsApiProvider);
    late final ({Json status, Json? envelopes}) plan;
    var categories = const CategoryList([]);
    Map<String, Money>? lastMonth;
    await Future.wait([
      api.planRaw().then((answer) async {
        plan = answer;
        lastMonth = await _lastMonth(api, before: asString(answer.status['month']));
      }),
      if (ref.read(canProvider('categories.view')))
        ref.read(categoriesLoaderProvider.future).then((loaded) => categories = loaded.value),
    ]);
    return (
      plan: MonthPlan.fromJson(plan.status, envelopes: plan.envelopes),
      categories: categories,
      lastMonth: lastMonth,
    );
  }

  /// Only a help beside the fields: without it they stand alone.
  Future<Map<String, Money>?> _lastMonth(BudgetsApi api, {required String before}) async {
    if (!ref.read(canProvider('reports.view'))) return null;
    final days = daysOf(addMonths(before, -1));
    try {
      return await api.spentByCategory(from: days.from, to: days.to);
    } on ApiFailure {
      return null;
    }
  }
}

final _startLoaderProvider = AsyncNotifierProvider.autoDispose<_StartLoader, Owned<Loaded<_Start>>>(_StartLoader.new);

final _startProvider = Provider.autoDispose<AsyncValue<Loaded<_Start>>>(
  (ref) => onlyOf(ref.watch(_startLoaderProvider), ref.watch(workOwnerProvider)),
);

class _Setup extends ConsumerWidget {
  const _Setup();

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final loaded = ref.watch(_startProvider);
    final canChoose = ref.watch(canProvider('budgets.manage'));
    final title = context.t(canChoose ? 'budgets.setup.title' : 'budgets.setup.title_envelopes');
    final start = loaded.value?.value;
    if (start != null && (canChoose || start.plan.mode == BudgetMode.envelopes)) {
      return _SetupForm(start: start, title: title);
    }
    return AppPage(
      title: title,
      children: [
        Loading<Loaded<_Start>>(
          value: loaded,
          onRetry: () => ref.invalidate(_startLoaderProvider),
          builder: (context, _) => const _Elsewhere(),
        ),
      ],
    );
  }
}

/// Only the envelopes are for who may not choose the way.
class _Elsewhere extends StatelessWidget {
  const _Elsewhere();

  @override
  Widget build(BuildContext context) =>
      NoticeCard(key: const Key('setup-elsewhere'), message: context.t('budgets.setup.elsewhere'));
}

class _SetupForm extends ConsumerStatefulWidget {
  const _SetupForm({required this.start, required this.title});

  final _Start start;
  final String title;

  @override
  ConsumerState<_SetupForm> createState() => _SetupFormState();
}

class _SetupFormState extends ConsumerState<_SetupForm> {
  late final _draft = PlanDraft(
    widget.start.plan,
    categories: widget.start.categories,
    lastMonth: widget.start.lastMonth,
  );

  /// Somebody tried to save it: from then on the fields say what is wrong with them.
  bool _checked = false;
  late bool _hidden = ref.read(balanceHiddenProvider);
  bool _busy = false;
  Object? _error;

  static final _place = RegExp(r'^(?:limits|envelopes)\.(\d+)(?:\.|$)');

  /// Where a field stands, by `<way>-<category>` or the name of a part of the income.
  final _places = <String, GlobalKey>{};
  GlobalKey _placeOf(String name) => _places.putIfAbsent(name, GlobalKey.new);
  String _rowName(String category) => '${_draft.way.name}-$category';

  bool get _isWrong => _draft.isParts ? _draft.wantedTargets == null : _problems.isNotEmpty || _draft.isEmpty;

  /// After a change of what [isIt] says of the fields of the API, what was wrong there is said no more.
  void _forget(bool Function(String field) isIt) {
    switch (_error) {
      case FormatException() when !_isWrong:
        _error = null;
      case ValidationFailure(:final fields, :final message, :final details):
        final left = {
          for (final MapEntry(:key, :value) in fields.entries)
            if (!isIt(key)) key: value,
        };
        if (left.length < fields.length) {
          _error = left.isEmpty ? null : ValidationFailure(message: message, details: details, fields: left);
        }
      case _:
    }
  }

  String? _categoryAt(String field) => switch (int.tryParse(_place.firstMatch(field)?[1] ?? '')) {
    final at? when at < _draft.sent.length => _draft.sent[at],
    _ => null,
  };

  void _changed(PlanRow row) => setState(() => _forget((field) => _categoryAt(field) == row.category.id));

  void _choose(BudgetMode way) => setState(() {
    _draft.way = way;
    _checked = false;
    _error = null;
  });

  String? _problem(PlanRow row) => switch (_draft.problemOf(row, largest: maxEntryAmount)) {
    null => null,
    RowProblem.unreadable => context.t('amount.number'),
    RowProblem.missingOrZero => context.t('budgets.setup.missing_or_zero'),
    RowProblem.missingOrOut => context.t('budgets.setup.missing_or_out'),
    RowProblem.zero => context.t('transactions.error.amount'),
    RowProblem.tooLarge => context.t('amount.too_large'),
  };

  Map<String, String> get _problems => {for (final row in _draft.rows) row.category.id: ?_problem(row)};

  /// What the API said about the rows: it names them by their place in what was sent.
  Map<String, String> get _refused => {
    if (_error case ValidationFailure(:final fields))
      for (final MapEntry(:key, :value) in fields.entries) ?_categoryAt(key): ?value.firstOrNull,
  };

  void _fail(Object error) {
    setState(() => _error = error);
    // The first field that is wrong may be out of sight.
    final wrong = _draft.isParts ? _wrongPart : _wrongRow;
    if (wrong == null) return;
    WidgetsBinding.instance.addPostFrameCallback((_) {
      if (_places[wrong]?.currentContext case final shown? when mounted) {
        unawaited(Scrollable.ensureVisible(shown, duration: const Duration(milliseconds: 200), curve: Curves.easeOut));
      }
    });
  }

  String? get _wrongRow {
    final wrong = {..._refused.keys, ..._problems.keys};
    final row = _draft.rows.where((row) => wrong.contains(row.category.id)).firstOrNull;
    return row == null ? null : _rowName(row.category.id);
  }

  String? get _wrongPart {
    final group = BudgetGroup.values.where((group) => _problemOfPart(group) != null).firstOrNull;
    return group?.name ?? (_draft.wantedTargets == null ? 'sum' : null);
  }

  String? _problemOfPart(BudgetGroup group) => _checked && _draft.percents[group] == null
      ? context.t('budgets.setup.whole')
      : fieldError(_error, 'targets.${group.name}');

  Future<void> _save() async {
    if (_busy) return;
    setState(() {
      _checked = true;
      _error = null;
    });
    if (_draft.isParts ? _draft.wantedTargets == null : _problems.isNotEmpty) {
      return _fail(FormatException(context.t('budgets.setup.check')));
    }
    if (_draft.isEmpty) return _fail(FormatException(context.t('budgets.setup.nothing')));
    // What is planned now is put away: that is asked first.
    if (_draft.mode != BudgetMode.none && _draft.mode != _draft.way) {
      final confirmed = await showAppConfirm(
        context,
        title: context.t('budgets.setup.change_title'),
        message: context.t('budgets.setup.change_text', {'way': context.t('budgets.ways.${_draft.way.api}.title')}),
        confirmLabel: context.t('budgets.setup.change'),
      );
      if (!confirmed || !mounted || _busy) return;
    }
    setState(() => _busy = true);
    // The answer may come after the user left the form or the workspace.
    final messages = LateMessages(context);
    final container = ProviderScope.containerOf(context, listen: false);
    final owner = container.read(workOwnerProvider);
    bool isHere() => container.read(workOwnerProvider) == owner;
    try {
      final back = await savePlan(container, _draft, isHere: isHere);
      if (!isHere()) return;
      final strings = messages.strings;
      messages.say(
        back.isEmpty
            ? strings.t('budgets.setup.saved')
            : strings.t('budgets.setup.saved_back', {
                'names': back.map(isolate).join(strings.t('common.list_separator')),
              }),
      );
      if (mounted) closePage<void>(context);
    } on ApiFailure catch (failure) {
      if (!mounted || !isPageOpen(context)) {
        if (isHere() && failure is! UnauthenticatedFailure) {
          messages.say(
            _draft.isHalf
                ? messages.strings.t('budgets.setup.half')
                : leftWorkMessage(messages.strings, failure, tried: WorkTried.save, codes: budgetCodes),
          );
        }
        return;
      }
      setState(() => _busy = false);
      _fail(failure);
    }
  }

  @override
  Widget build(BuildContext context) {
    // The fields learn from it how many decimals a currency has.
    ref.watch(currenciesProvider);
    final canChoose = ref.watch(canProvider('budgets.manage'));
    // Somebody chose another way meanwhile.
    if (!canChoose && _draft.mode != BudgetMode.envelopes) {
      return AppPage(title: widget.title, children: const [_Elsewhere()]);
    }
    return LeaveGuard(
      unsaved: _draft.isDirty,
      saving: _busy,
      child: AppPage(
        title: widget.title,
        bottom: Column(
          mainAxisSize: MainAxisSize.min,
          crossAxisAlignment: CrossAxisAlignment.stretch,
          children: [
            if (_draft.way == BudgetMode.envelopes) _ToShare(_draft),
            if (_draft.isHalf && _error != null)
              Padding(
                padding: const EdgeInsetsDirectional.only(bottom: AppSpacing.sm),
                child: Text(
                  context.t('budgets.setup.half'),
                  key: const Key('setup-half'),
                  style: AppText.status.copyWith(color: AppColors.attention),
                ),
              ),
            switch (_error) {
              FormatException(:final message) => FormProblem(message),
              final error => WorkError(
                error,
                fields: const ['limits', 'envelopes'],
                tried: WorkTried.save,
                codes: budgetCodes,
              ),
            },
            AppButton(
              key: const Key('plan-save'),
              label: context.t('budgets.setup.save'),
              loading: _busy,
              onPressed: _save,
            ),
          ],
        ),
        // In one piece: a list would forget what is typed in a field that is scrolled away.
        children: [
          Column(
            crossAxisAlignment: CrossAxisAlignment.stretch,
            children: [
              if (canChoose) ...[
                for (final way in BudgetMode.ways) ...[
                  _WayCard(way: way, isChosen: _draft.way == way, onChosen: _busy ? null : () => _choose(way)),
                  const SizedBox(height: AppSpacing.md),
                ],
                const SizedBox(height: AppSpacing.sm),
              ],
              if (_draft.isParts)
                _targets(context)
              else
                PlanRows(
                  draft: _draft,
                  errors: {..._refused, if (_checked) ..._problems},
                  isHidden: _hidden,
                  onShow: () => setState(() => _hidden = false),
                  placeOf: (category) => _placeOf(_rowName(category)),
                  onChanged: _changed,
                ),
              if (!_draft.isParts) const SectionGap(),
              if (_draft.isLimits)
                AlertSwitches(
                  near: _draft.near,
                  used: _draft.used,
                  carry: _draft.carry,
                  onNear: (on) => setState(() => _draft.near = on),
                  onUsed: (on) => setState(() => _draft.used = on),
                  onCarry: (on) => setState(() => _draft.carry = on),
                )
              else if (!_draft.isParts) ...[
                AppListCard(
                  children: [
                    AppSwitchRow(
                      key: const Key('envelope-stays'),
                      title: context.t('budgets.setup.stays'),
                      value: _draft.stays ?? false,
                      onChanged: (on) => setState(() => _draft.stays = on),
                    ),
                  ],
                ),
                if (_draft.stays == null)
                  Padding(
                    padding: const EdgeInsetsDirectional.only(top: AppSpacing.sm),
                    child: Text(context.t('budgets.alerts.mixed'), style: AppText.caption),
                  ),
              ],
            ],
          ),
        ],
      ),
    );
  }

  Widget _targets(BuildContext context) {
    final percents = _draft.percents;
    final sum = _draft.percentSum;
    final (isFine, words) = switch (null) {
      _ when percents.containsValue(null) => (false, context.t('budgets.setup.whole')),
      _ when sum == 100 => (true, context.t('budgets.setup.sum_ok')),
      _ => (
        false,
        context.t(sum < 100 ? 'budgets.setup.sum_less' : 'budgets.setup.sum_more', {
          'sum': sum,
          'part': (100 - sum).abs(),
        }),
      ),
    };
    return Column(
      key: const Key('plan-parts'),
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        SectionTitle(title: context.t('budgets.setup.targets')),
        Text(context.t('budgets.setup.targets_text'), style: AppText.caption),
        for (final group in BudgetGroup.values) ...[
          SizedBox(key: _placeOf(group.name), height: AppSpacing.lg),
          _TargetField(
            key: Key('target-${group.name}'),
            label: context.t('budgets.setup.percent_of', {'name': context.t('budgets.groups.${group.name}')}),
            initial: _draft.targets[group]!,
            help: switch (percents[group]) {
              final percent? when _draft.income.amount > 0 => context.t('budgets.setup.worth', {
                'amount': ref.watch(moneyFormatterProvider).format(percentPart(_draft.income, percent)),
              }),
              _ => null,
            },
            error: _problemOfPart(group),
            onChanged: (text) => setState(() {
              _draft.targets[group] = text;
              // Whether they fit is a question of all of them.
              _forget((field) => field.split('.').first == 'targets');
            }),
          ),
        ],
        SizedBox(key: _placeOf('sum'), height: AppSpacing.lg),
        Semantics(
          liveRegion: true,
          child: Text(
            words,
            key: const Key('percent-sum'),
            style: AppText.button.copyWith(color: isFine ? AppColors.positive : AppColors.attention),
          ),
        ),
      ],
    );
  }
}

/// A percent, with a text of its own that outlives the other fields.
class _TargetField extends StatefulWidget {
  const _TargetField({
    super.key,
    required this.label,
    required this.initial,
    required this.help,
    required this.error,
    required this.onChanged,
  });

  final String label;
  final String initial;
  final String? help;
  final String? error;
  final ValueChanged<String> onChanged;

  @override
  State<_TargetField> createState() => _TargetFieldState();
}

class _TargetFieldState extends State<_TargetField> {
  late final _text = TextEditingController(text: widget.initial);

  @override
  void dispose() {
    _text.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) => AppTextField(
    label: widget.label,
    controller: _text,
    help: widget.help,
    error: widget.error,
    keyboardType: TextInputType.number,
    onChanged: widget.onChanged,
  );
}

/// One of the three ways to plan.
class _WayCard extends StatelessWidget {
  const _WayCard({required this.way, required this.isChosen, required this.onChosen});

  final BudgetMode way;
  final bool isChosen;
  final VoidCallback? onChosen;

  static const _icons = {
    BudgetMode.limits: LucideIcons.gauge,
    BudgetMode.envelopes: LucideIcons.mailOpen,
    BudgetMode.parts: LucideIcons.chartPie,
  };

  @override
  Widget build(BuildContext context) => MergeSemantics(
    child: Semantics(
      inMutuallyExclusiveGroup: true,
      checked: isChosen,
      child: Material(
        color: isChosen ? AppColors.primarySoft : AppColors.surface,
        shape: RoundedRectangleBorder(
          borderRadius: BorderRadius.circular(AppRadius.card),
          side: BorderSide(color: isChosen ? AppColors.primary : Colors.transparent, width: 2),
        ),
        clipBehavior: Clip.antiAlias,
        child: OnSurface(
          child: InkWell(
            key: Key('way-${way.name}'),
            onTap: onChosen,
            child: Padding(
              padding: const EdgeInsetsDirectional.all(AppSpacing.cardPadding),
              child: Row(
                crossAxisAlignment: CrossAxisAlignment.start,
                spacing: AppSpacing.md,
                children: [
                  RoundIcon(_icons[way]!),
                  Expanded(
                    child: Column(
                      crossAxisAlignment: CrossAxisAlignment.start,
                      spacing: 6,
                      children: [
                        Text(context.t('budgets.ways.${way.api}.title'), style: AppText.rowTitle),
                        Text(
                          context.t('budgets.ways.${way.api}.text'),
                          style: AppText.caption.copyWith(color: isChosen ? AppColors.ink : AppColors.muted),
                        ),
                      ],
                    ),
                  ),
                ],
              ),
            ),
          ),
        ),
      ),
    ),
  );
}

/// What is still to share out. It stays in sight while the envelopes are filled.
class _ToShare extends ConsumerWidget {
  const _ToShare(this.draft);

  final PlanDraft draft;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final format = ref.watch(moneyFormatterProvider).format;
    final left = draft.toShare;
    final before = draft.fromBefore;
    final received = context.t('budgets.setup.received', {'amount': format(draft.income)});
    final came = context.t(before.isNegative ? 'budgets.envelopes.from_before_less' : 'budgets.envelopes.from_before', {
      'amount': format(positive(before)),
    });
    return Padding(
      padding: const EdgeInsetsDirectional.only(bottom: AppSpacing.md),
      child: Semantics(
        liveRegion: true,
        child: MergeSemantics(
          child: Column(
            key: const Key('to-share'),
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [
              Wrap(
                spacing: AppSpacing.sm,
                crossAxisAlignment: WrapCrossAlignment.center,
                children: [
                  Text(
                    context.t(left.isNegative ? 'budgets.envelopes.too_much' : 'budgets.envelopes.to_share'),
                    style: AppText.body,
                  ),
                  MoneyText(
                    positive(left),
                    style: left.isNegative ? AppText.rowAmount.copyWith(color: AppColors.attention) : AppText.rowAmount,
                  ),
                ],
              ),
              Text(before.amount == 0 ? received : '$received. $came', style: AppText.caption),
            ],
          ),
        ),
      ),
    );
  }
}
