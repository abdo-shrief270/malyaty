import 'dart:async';
import 'dart:convert';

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
import '../../projects/projects_feature.dart'
    show ChosenMark, FieldLabel, WorkError, WorkTried, isolate, leftWorkMessage, workOwnerProvider;
import '../../transactions/transactions_feature.dart'
    show
        FilterChips,
        FilterChoice,
        Loading,
        OnceKey,
        OwnerGuard,
        PickRow,
        RecordRow,
        UnsureNotice,
        firstEntryDay,
        isLost,
        lastEntryDay,
        maxEntryAmount,
        mayBeRecorded,
        partError;
import '../data/forecast_api.dart';
import '../domain/days.dart';
import '../domain/scenario.dart';
import 'ahead_screen.dart';
import 'forecast_providers.dart';
import 'words.dart';

/// Opens the form for one change to try, or for [scenario]. Returns the id of what was saved, or null. [currency] is the
/// one of the workspace, [today] its day, and [months] how far it looks.
Future<String?> tryScenario(
  BuildContext context, {
  required Scenario? scenario,
  required String currency,
  required String today,
  required int months,
}) => Navigator.of(context).push(
  MaterialPageRoute<String>(
    builder: (_) => OwnerGuard(
      child: _ScenarioForm(scenario, currency: currency, today: today, months: months),
    ),
  ),
);

enum _Preset { purchase, monthly, repeating }

enum _Look { idle, waiting, failed }

/// One change to try: buy something, a new monthly cost, or something that repeats at another amount or not at all. What it
/// would do is shown while somebody types; keeping it is a second step, and nothing in it is recorded anywhere. What was
/// kept elsewhere with several changes has them as a list, and only its name can be changed here.
class _ScenarioForm extends ConsumerStatefulWidget {
  const _ScenarioForm(this.scenario, {required this.currency, required this.today, required this.months});

  final Scenario? scenario;
  final String currency;
  final String today;
  final int months;

  @override
  ConsumerState<_ScenarioForm> createState() => _ScenarioFormState();
}

class _ScenarioFormState extends ConsumerState<_ScenarioForm> {
  late final Scenario? _scenario = widget.scenario;
  late final Adjustment? _before = _scenario?.only;

  late _Preset _preset = switch (_before) {
    Monthly() => _Preset.monthly,
    ChangeItem() || LeaveOut() => _Preset.repeating,
    _ => _Preset.purchase,
  };
  late final _title = TextEditingController(
    text: switch (_before) {
      Purchase(:final title) || Monthly(:final title) => title,
      _ => null,
    },
  );
  late final _name = TextEditingController(text: _scenario?.name);

  /// What is typed, for each field there is: one for something new, and one for what repeats in each currency.
  late final _amounts = <(bool, String), Money>{
    (_preset == _Preset.repeating, _beforeAmount?.currency ?? ''): ?_beforeAmount,
  };

  /// Another amount was put in the field from outside.
  int _round = 0;

  /// An amount that was there already stays hidden while amounts are.
  late bool _amountShown = _beforeAmount == null || !ref.read(balanceHiddenProvider);
  late String _day = switch (_before) {
    Purchase(:final on) || Monthly(:final on) => on,
    _ => widget.today,
  };
  late String? _itemId = switch (_before) {
    ChangeItem(:final itemId) || LeaveOut(:final itemId) => itemId,
    _ => null,
  };

  /// Its title and amount, once it was chosen here.
  Repeating? _item;
  late bool _stops = _before is LeaveOut;
  late String _month = switch (_before) {
    ChangeItem(:final from) => from,
    _ => monthOf(widget.today),
  };

  /// Somebody chose the name; until then it follows what is typed.
  late bool _isNamed = _scenario != null;

  final _once = OnceKey();
  ({ApiFailure failure, bool isStuck})? _unsure;
  bool _touched = false;
  bool _busy = false;
  bool _isDeleting = false;
  Object? _error;

  // What it would do.
  Timer? _timer;
  int _looks = 0;
  String? _looksAt;
  _Look _look = _Look.idle;
  Outcome? _outcome;

  static const _fields = ['amount', 'day', 'item', 'name'];
  static const _maxName = 150;

  Money? get _beforeAmount => switch (_before) {
    Purchase(:final amount) || Monthly(:final amount) || ChangeItem(:final amount) => amount,
    _ => null,
  };

  /// Whether its changes are only read: there are several, this app does not know them, or the member may not change them.
  bool get _isList => _scenario != null && (_before == null || !_scenario.canUpdate);

  @override
  void initState() {
    super.initState();
    _preview();
  }

  @override
  void dispose() {
    _timer?.cancel();
    _title.dispose();
    _name.dispose();
    super.dispose();
  }

  // What is typed ---------------------------------------------------------------------------------------------------------

  String get _currency => _preset == _Preset.repeating
      ? _item?.amount.currency ??
            switch (_before) {
              ChangeItem(:final amount) => amount.currency,
              _ => widget.currency,
            }
      : switch ((_preset, _before)) {
          (_Preset.purchase, Purchase(:final amount)) || (_Preset.monthly, Monthly(:final amount)) => amount.currency,
          _ => widget.currency,
        };

  (bool, String) get _field => (_preset == _Preset.repeating, _currency);
  Money? get _amount => _amounts[_field];
  bool get _hasAmount => _preset != _Preset.repeating || !_stops;

  Map<String, String> get _problems {
    final strings = context.strings;
    final amount = _amount?.amount;
    return {
      if (_preset == _Preset.repeating && _itemId == null) 'item': strings.t('planning.form.missing_item'),
      if (_hasAmount)
        'amount': ?switch (amount) {
          null => strings.t('validation.required'),
          <= 0 => strings.t('transactions.error.amount'),
          > maxEntryAmount => strings.t('amount.too_large'),
          _ => null,
        },
      if (_preset == _Preset.purchase && _day.compareTo(widget.today) < 0) 'day': strings.t('planning.form.day_passed'),
    };
  }

  /// Null while something is missing.
  Adjustment? get _adjustment {
    final amount = _amount;
    final isReady =
        (_preset != _Preset.repeating || _itemId != null) &&
        (!_hasAmount || (amount != null && amount.amount > 0 && amount.amount <= maxEntryAmount)) &&
        (_preset != _Preset.purchase || _day.compareTo(widget.today) >= 0);
    if (!isReady) return null;
    final title = _title.text.trim().isEmpty ? null : _title.text.trim();
    return switch (_preset) {
      _Preset.purchase => Purchase(title: title, on: _day, amount: amount!),
      _Preset.monthly => Monthly(
        title: title,
        on: _day,
        amount: amount!,
        isIn: switch (_before) {
          Monthly(:final isIn) => isIn,
          _ => false,
        },
      ),
      _Preset.repeating => _stops ? LeaveOut(_itemId!) : ChangeItem(_itemId!, from: _month, amount: amount!),
    };
  }

  List<Json>? get _changes => _isList
      ? _scenario!.changes
      : switch (_adjustment) {
          final adjustment? => [adjustment.toJson()],
          _ => null,
        };

  String? get _itemTitle => _item?.title ?? _scenario?.items[_itemId];

  /// "Buy a phone for 15,000 in March". A name that is kept never has an amount that is only hidden now.
  String get _suggestion {
    final adjustment = _adjustment;
    if (adjustment == null) return '';
    final strings = context.strings;
    final format = MoneyFormatter(
      languageCode: strings.languageCode,
      hidden: false,
      exponents: ref.read(currencyExponentsProvider),
    );
    final words = AheadWords(strings, format, today: widget.today);
    String amountOf(Money amount) =>
        amount.currency == widget.currency ? format.parts(amount).number : format.format(amount);
    final title = _preset == _Preset.repeating ? _itemTitle : _title.text.trim();
    final named = title == null || title.isEmpty ? strings.t('planning.something') : title;
    final name = switch (adjustment) {
      Purchase(:final amount, :final on) => strings.t('planning.names.purchase', {
        'title': named,
        'amount': amountOf(amount),
        'month': words.month(monthOf(on)),
      }),
      Monthly(:final amount) => strings.t('planning.names.monthly', {'title': named, 'amount': amountOf(amount)}),
      ChangeItem(:final amount) => strings.t('planning.names.change_item', {
        'title': named,
        'amount': amountOf(amount),
      }),
      LeaveOut() => strings.t('planning.names.leave_out', {'title': named}),
    }.replaceAll(RegExp('[\u2066-\u2069]'), '');
    return name.characters.take(_maxName).toString();
  }

  /// Something of [fields] is changed: what was wrong there is said no more.
  void _change(Set<String> fields, void Function() change) {
    setState(() {
      change();
      _touched = true;
      _error = withoutFields(_error, fields);
      if (!_isNamed) _name.text = _suggestion;
    });
    _preview();
  }

  // What it would do ------------------------------------------------------------------------------------------------------

  /// Asks a moment after the last change what it would do. What an earlier question brings then says nothing.
  void _preview() {
    final changes = _changes;
    final now = changes == null ? null : jsonEncode(changes);
    if (now == _looksAt) return;
    _looksAt = now;
    _timer?.cancel();
    _looks++;
    void show() {
      _outcome = null;
      _look = changes == null ? _Look.idle : _Look.waiting;
    }

    mounted && _touched ? setState(show) : show();
    if (changes != null) _timer = Timer(const Duration(milliseconds: 400), () => unawaited(_ask(changes)));
  }

  Future<void> _ask(List<Json> changes) async {
    final look = ++_looks;
    if (_look != _Look.waiting) setState(() => _look = _Look.waiting);
    Outcome? outcome;
    try {
      outcome = (await ref.read(forecastApiProvider).preview(changes, widget.months)).outcome;
    } on ApiFailure {
      // The form says so, with a way to try again.
    }
    if (!mounted || look != _looks) return;
    setState(() {
      _outcome = outcome;
      _look = outcome == null ? _Look.failed : _Look.idle;
    });
  }

  // Keeping it ------------------------------------------------------------------------------------------------------------

  void _show(Object error) {
    setState(() {
      _error = error;
      // Nothing that is wrong may be hidden.
      if (partError(error, 'amount') != null) _amountShown = true;
    });
    if (error is ValidationFailure) _toTheTop();
  }

  void _toTheTop() {
    final scroll = PrimaryScrollController.maybeOf(context);
    if (scroll?.hasClients ?? false) {
      unawaited(scroll!.animateTo(0, duration: const Duration(milliseconds: 200), curve: Curves.easeOut));
    }
  }

  /// Somebody looked, and it is not there: it is saved as something new.
  void _saveAsNew() {
    _once.forget();
    unawaited(_save());
  }

  Future<void> _save() async {
    if (_busy) return;
    final problems = _isList ? const <String, String>{} : _problems;
    if (problems.isNotEmpty) return _show(localValidation(problems));
    final typed = _name.text.trim();
    final name = typed.isNotEmpty
        ? typed
        : _isList
        ? _scenario!.name
        : _suggestion;
    final before = _scenario;
    final changes = _isList ? null : _changes;
    final isSame = changes == null || (_before != null && jsonEncode(changes) == jsonEncode([_before.toJson()]));
    if (before != null && isSame && name == before.name) return closePage<String>(context, before.id);
    setState(() {
      _busy = true;
      _error = null;
    });
    // The answer may come after the user left the form or the workspace.
    final messages = LateMessages(context);
    final container = ProviderScope.containerOf(context, listen: false);
    final owner = container.read(workOwnerProvider);
    bool isHere() => container.read(workOwnerProvider) == owner;
    final writes = ref.read(scenarioChangesProvider.notifier);
    try {
      final saved = before == null
          ? await writes.create({'name': name, 'adjustments': changes}, once: _once)
          : await writes.save(before.id, {'name': name, if (!isSame) 'adjustments': changes});
      if (!isHere()) return;
      messages.say(messages.strings.t('planning.saved'));
      if (mounted) closePage<String>(context, saved.id);
    } on ApiFailure catch (failure) {
      final isUnsure = before == null && mayBeRecorded(failure);
      if (!mounted || !isPageOpen(context)) {
        if (isHere() && failure is! UnauthenticatedFailure) {
          messages.say(
            isUnsure
                ? messages.strings.t('planning.unsure.left')
                : leftWorkMessage(messages.strings, failure, tried: WorkTried.save),
          );
        }
        return;
      }
      setState(() {
        _busy = false;
        // Said until it is known: what an earlier try saved is there, whatever became of this one.
        if (isUnsure) _unsure = (failure: failure, isStuck: _once.isStuck(failure, ref.read(clockProvider)()));
      });
      isUnsure ? _toTheTop() : _show(failure);
    }
  }

  Future<void> _delete() async {
    final scenario = _scenario!;
    final isSure = await showAppConfirm(
      context,
      title: context.t('planning.delete.title', {'name': isolate(scenario.name)}),
      message: context.t('planning.delete.text'),
      confirmLabel: context.t('planning.delete.do'),
      danger: true,
    );
    if (!isSure || !mounted || _busy) return;
    setState(() {
      _busy = _isDeleting = true;
      _error = null;
    });
    final messages = LateMessages(context);
    final container = ProviderScope.containerOf(context, listen: false);
    final owner = container.read(workOwnerProvider);
    bool isHere() => container.read(workOwnerProvider) == owner;
    try {
      try {
        await ref.read(scenarioChangesProvider.notifier).delete(scenario.id);
      } on ApiFailure catch (failure) {
        if (!isLost(failure) || !isHere()) rethrow;
        // The answer was lost: the list knows whether it is gone.
        final list = scenariosLoaderProvider(widget.months);
        if (!await container.read(list.notifier).refresh()) rethrow;
        final left = container.read(list).value;
        if (left == null || left.owner != owner || left.value.value.any((one) => one.id == scenario.id)) rethrow;
      }
      if (mounted && isHere()) closePage<String>(context);
    } on ApiFailure catch (failure) {
      if (!mounted || !isPageOpen(context)) {
        if (isHere() && failure is! UnauthenticatedFailure) messages.say(leftWorkMessage(messages.strings, failure));
        return;
      }
      setState(() {
        _busy = _isDeleting = false;
        _error = failure;
      });
    }
  }

  // Choosing --------------------------------------------------------------------------------------------------------------

  Future<void> _pickDay() async {
    final first = _preset == _Preset.purchase ? widget.today : firstEntryDay;
    final picked = await pickDay(
      context,
      current: _day.compareTo(first) < 0 ? first : _day,
      first: first,
      last: lastEntryDay,
      today: widget.today,
    );
    if (picked != null && mounted) _change(const {'day'}, () => _day = picked);
  }

  Future<void> _pickItem() async {
    final picked = await showAppSheet<Repeating>(
      context,
      title: context.t('planning.form.item'),
      builder: (_) => OwnerGuard(isSheet: true, child: _ItemChoices(currentId: _itemId)),
    );
    if (picked == null || !mounted) return;
    _change(const {'item', 'amount'}, () {
      _item = picked;
      _itemId = picked.id;
      // The amount it has now is where somebody starts.
      _amounts[_field] = picked.amount;
      _amountShown = !ref.read(balanceHiddenProvider);
      _round++;
    });
  }

  Future<void> _pickMonth(AheadWords words) async {
    final now = monthOf(widget.today);
    final ahead = [for (var count = 0; count < 12; count++) addMonths(now, count)];
    final picked = await showAppSheet<String>(
      context,
      title: context.t('planning.form.from'),
      builder: (sheet) => OwnerGuard(
        isSheet: true,
        child: AppListCard(
          children: [
            for (final month in {if (!ahead.contains(_month)) _month, ...ahead})
              AppListRow(
                key: ValueKey('month-$month'),
                title: words.month(month),
                trailing: month == _month ? const ChosenMark() : null,
                onTap: () => Navigator.of(sheet).pop(month),
              ),
          ],
        ),
      ),
    );
    if (picked != null && mounted) _change(const {}, () => _month = picked);
  }

  // The page --------------------------------------------------------------------------------------------------------------

  @override
  Widget build(BuildContext context) {
    // The field learns from it how many decimals a currency has.
    ref.watch(currenciesProvider);
    final scenario = _scenario;
    final maySave = scenario == null ? ref.watch(canProvider('planning.create')) : scenario.canUpdate;
    final words = AheadWords.of(context.strings, ref, today: widget.today);
    return LeaveGuard(
      unsaved: _touched,
      saving: _busy,
      child: AppPage(
        title: context.t(scenario == null ? 'planning.form.title' : 'planning.form.change'),
        bottom: !maySave && _error == null
            ? null
            : Column(
                mainAxisSize: MainAxisSize.min,
                crossAxisAlignment: CrossAxisAlignment.stretch,
                children: [
                  WorkError(_error, fields: _fields, tried: _error == null || maySave ? WorkTried.save : WorkTried.act),
                  if (maySave)
                    AppButton(
                      key: const Key('scenario-save'),
                      label: context.t('planning.form.save'),
                      loading: _busy && !_isDeleting,
                      onPressed: _busy ? null : _save,
                    ),
                ],
              ),
        // In one piece: a list would forget what is typed in a field that is scrolled away.
        children: [
          Column(
            crossAxisAlignment: CrossAxisAlignment.stretch,
            children: [
              if (_unsure case (:final failure, :final isStuck)) ...[
                UnsureNotice(
                  failure,
                  isStuck: isStuck,
                  message: context.t(
                    isStuck
                        ? 'planning.unsure.stuck'
                        : failure.code == 'idempotency_in_progress'
                        ? 'planning.unsure.running'
                        : 'planning.unsure.lost',
                  ),
                  lookLabel: context.t('planning.unsure.look'),
                  lookPermission: 'planning.view',
                  onLook: () => unawaited(openAhead(context)),
                  againLabel: context.t('planning.unsure.again'),
                  onAgain: _busy ? null : _saveAsNew,
                ),
                const SectionGap(),
              ],
              Text(context.t('planning.text'), style: AppText.body.copyWith(color: AppColors.muted)),
              const SectionGap(),
              if (_isList) _ChangeList(scenario!, words: words) else ..._typed(context, words),
              const SectionGap(),
              _Preview(
                look: _look,
                lines: [if (_outcome case final outcome?) ...words.outcomeLines(outcome, size: _changes?.length ?? 0)],
                onRetry: () => unawaited(_ask(_changes!)),
              ),
              if (maySave) ...[
                const SectionGap(),
                AppTextField(
                  key: const Key('scenario-name'),
                  controller: _name,
                  label: context.t('planning.form.name'),
                  error: partError(_error, 'name'),
                  maxLength: _maxName,
                  textInputAction: TextInputAction.done,
                  onChanged: (_) => _change(const {'name'}, () => _isNamed = true),
                ),
              ],
              if (scenario != null && scenario.canDelete) ...[
                const SectionGap(),
                AppButton(
                  key: const Key('scenario-delete'),
                  label: context.t('planning.delete.do'),
                  icon: LucideIcons.trash2,
                  kind: AppButtonKind.danger,
                  loading: _isDeleting,
                  onPressed: _busy ? null : _delete,
                ),
              ],
            ],
          ),
        ],
      ),
    );
  }

  List<Widget> _typed(BuildContext context, AheadWords words) {
    final isRepeating = _preset == _Preset.repeating;
    final itemTitle = _itemTitle;
    return [
      FilterChips(
        label: context.t('planning.form.what'),
        children: [
          for (final preset in _Preset.values)
            if (preset != _Preset.repeating || isRepeating || ref.watch(canProvider('scheduled.view')))
              FilterChoice(
                key: ValueKey('preset-${preset.name}'),
                label: context.t('planning.presets.${preset.name}'),
                selected: preset == _preset,
                onTap: () => _change(_fields.toSet(), () => _preset = preset),
              ),
        ],
      ),
      const SectionGap(),
      if (isRepeating) ...[
        AppListCard(
          children: [
            PickRow(
              key: const Key('scenario-item'),
              title: context.t('planning.form.item'),
              value: _itemId == null
                  ? null
                  : itemTitle == null || itemTitle.isEmpty
                  ? context.t('planning.missing_item')
                  : itemTitle,
              none: context.t('planning.form.choose_item'),
              error: partError(_error, 'item'),
              onPick: ref.watch(canProvider('scheduled.view')) ? _pickItem : null,
            ),
          ],
        ),
        const SectionGap(),
        FieldLabel(context.t('planning.form.how')),
        FilterChips(
          label: context.t('planning.form.how'),
          children: [
            FilterChoice(
              key: const Key('item-changes'),
              label: context.t('planning.form.other_amount'),
              selected: !_stops,
              onTap: () => _change(const {'amount'}, () => _stops = false),
            ),
            FilterChoice(
              key: const Key('item-stops'),
              label: context.t('planning.form.stops'),
              selected: _stops,
              onTap: () => _change(const {'amount'}, () => _stops = true),
            ),
          ],
        ),
      ] else
        AppTextField(
          key: const Key('scenario-title'),
          controller: _title,
          label: context.t('planning.form.titles.${_preset.name}'),
          maxLength: 100,
          textInputAction: TextInputAction.next,
          onChanged: (_) => _change(const {}, () {}),
        ),
      if (_hasAmount) ...[
        const SectionGap(),
        if (_amountShown)
          AmountField(
            key: ValueKey('scenario-amount $_field $_round'),
            label: context.t(switch (_preset) {
              _Preset.purchase => 'planning.form.amount',
              _Preset.monthly => 'planning.form.each_month',
              _Preset.repeating => 'planning.form.new_amount',
            }),
            currency: _currency,
            initialAmount: _amount?.amount,
            error: partError(_error, 'amount'),
            onChanged: (amount) => _change(const {'amount'}, () {
              amount == null ? _amounts.remove(_field) : _amounts[_field] = amount;
            }),
          )
        else if (_amount case final amount?)
          AppListCard(
            children: [
              RecordRow(
                key: const Key('scenario-amount-hidden'),
                title: context.t('planning.form.new_amount'),
                lines: [Text(context.t('transactions.amount_show'), style: AppText.caption)],
                amount: MoneyText(amount, sign: MoneySign.none),
                onTap: () => setState(() => _amountShown = true),
              ),
            ],
          ),
      ],
      if (_hasAmount) ...[
        const SectionGap(),
        AppListCard(
          children: [
            if (isRepeating)
              PickRow(
                key: const Key('scenario-month'),
                title: context.t('planning.form.from'),
                value: words.month(_month),
                onPick: () => unawaited(_pickMonth(words)),
              )
            else
              PickRow(
                key: const Key('scenario-day'),
                title: context.t(_preset == _Preset.monthly ? 'planning.form.first_day' : 'planning.form.day'),
                value: _day == widget.today ? context.t('transactions.today') : formatIsoDay(context.strings, _day),
                error: partError(_error, 'day'),
                onPick: _pickDay,
              ),
          ],
        ),
      ],
    ];
  }
}

/// What a scenario changes, where it can only be read.
class _ChangeList extends StatelessWidget {
  const _ChangeList(this.scenario, {required this.words});

  final Scenario scenario;
  final AheadWords words;

  @override
  Widget build(BuildContext context) => AppCard(
    key: const Key('scenario-changes'),
    child: Column(
      crossAxisAlignment: CrossAxisAlignment.start,
      children: [
        for (final (index, adjustment) in scenario.adjustments.indexed)
          Padding(
            padding: EdgeInsetsDirectional.only(top: index == 0 ? 0 : AppSpacing.sm),
            child: Text(words.adjustmentText(adjustment, scenario.items), style: AppText.body),
          ),
      ],
    ),
  );
}

/// What it would do, said while somebody types.
class _Preview extends StatelessWidget {
  const _Preview({required this.look, required this.lines, required this.onRetry});

  final _Look look;
  final List<String> lines;
  final VoidCallback onRetry;

  @override
  Widget build(BuildContext context) {
    String sentence(String text) => text.isEmpty ? text : '${text[0].toUpperCase()}${text.substring(1)}';
    return Semantics(
      liveRegion: true,
      child: AppCard(
        key: const Key('scenario-preview'),
        child: switch (look) {
          _Look.failed => Column(
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [
              Text(context.t('planning.form.no_preview'), style: AppText.body.copyWith(color: AppColors.attention)),
              AppButton(
                label: context.t('common.try_again'),
                kind: AppButtonKind.text,
                expand: false,
                onPressed: onRetry,
              ),
            ],
          ),
          _ when lines.isNotEmpty => Column(
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [for (final line in lines) Text(sentence(line), style: AppText.body)],
          ),
          _ => Text(
            context.t(look == _Look.waiting ? 'planning.form.working' : 'planning.form.hint'),
            style: AppText.body.copyWith(color: AppColors.muted),
          ),
        },
      ),
    );
  }
}

/// What repeats, to choose one.
class _ItemChoices extends ConsumerWidget {
  const _ItemChoices({required this.currentId});

  final String? currentId;

  @override
  Widget build(BuildContext context, WidgetRef ref) => Loading<List<Repeating>>(
    value: ref.watch(repeatingProvider),
    onRetry: () => ref.invalidate(repeatingProvider),
    builder: (context, items) => items.isEmpty
        ? Text(
            context.t('planning.form.no_items'),
            key: const Key('no-items'),
            style: AppText.body.copyWith(color: AppColors.muted),
          )
        : AppListCard(
            children: [
              for (final item in items)
                RecordRow(
                  key: ValueKey('item-${item.id}'),
                  title: item.title,
                  amount: MoneyText(item.amount),
                  trailing: item.id == currentId ? const ChosenMark() : null,
                  onTap: () => Navigator.of(context).pop(item),
                ),
            ],
          ),
  );
}
