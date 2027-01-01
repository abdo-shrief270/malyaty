import 'dart:async';
import 'dart:convert';

import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:lucide_icons_flutter/lucide_icons.dart';
import 'package:material_ui/material_ui.dart';

import '../../../app/app_strings.dart';
import '../../../app/workspace/choice_screen.dart' show currencyName;
import '../../../core/api/api_failure.dart';
import '../../../core/privacy/balance_visibility.dart';
import '../../../core/session/session_providers.dart';
import '../../../core/widgets/widgets.dart';
import '../../accounts/accounts_feature.dart' show Account, AccountIcon, AccountType, accountsProvider, pickAccount;
import '../../categories/categories_feature.dart' show CategoryIcon, pickCategory;
import '../../contacts/contacts_feature.dart' show isAloneProvider, pickContact;
import '../../currency/currency_feature.dart' show AmountField, currenciesProvider, pickDay;
import '../../transactions/transactions_feature.dart'
    show
        FieldProblem,
        OnceKey,
        OwnerGuard,
        PickRow,
        UnsureNotice,
        baseCurrencyProvider,
        dayName,
        isLost,
        lastAccountProvider,
        lastEntryDay,
        maxEntryAmount,
        mayBeRecorded,
        todayOnPhone;
import '../data/scheduled_api.dart';
import '../domain/scheduled_draft.dart';
import '../domain/scheduled_item.dart';
import 'parts.dart';
import 'plan_fields.dart';
import 'plan_parts.dart';
import 'plan_preview.dart';
import 'scheduled_item_screen.dart';
import 'scheduled_providers.dart';
import 'scheduled_screen.dart';

/// Opens the form for something that repeats, and then what was added. It needs `scheduled.create` and
/// `transactions.create`.
Future<void> addScheduled(BuildContext context) async {
  final added = await Navigator.of(context)
      .push(MaterialPageRoute<ScheduledItem>(builder: (_) => const OwnerGuard(child: _ScheduledForm())));
  if (added != null && context.mounted) await openScheduledItem(context, added.id);
}

/// What is bought in instalments on one credit card: [accountId] is the one of the card, [firstDay] the day the first
/// payment comes unless another is chosen. [title] stands over the form, and [done] is said once it is added.
typedef CardPlan = ({String accountId, String? firstDay, String title, String done});

/// Opens the form for instalments on a credit card, which asks neither what it is nor for the account. Needs the same as
/// [addScheduled].
Future<void> addCardInstalments(BuildContext context, CardPlan card) => Navigator.of(context).push(
  MaterialPageRoute<ScheduledItem>(
    builder: (_) => OwnerGuard(child: _ScheduledForm(card: card)),
  ),
);

/// Opens the form for [item], as far as its `can.update` allows it.
Future<void> editScheduled(BuildContext context, ScheduledItem item) => Navigator.of(context).push(
  MaterialPageRoute<ScheduledItem>(
    builder: (_) => OwnerGuard(child: _ScheduledForm(item: item)),
  ),
);

/// How long the typing pauses before the API is asked for the next days.
const _typingPause = Duration(milliseconds: 350);

class _ScheduledForm extends ConsumerStatefulWidget {
  const _ScheduledForm({this.item, this.card});

  /// Null for a new one.
  final ScheduledItem? item;

  /// Only instalments on this card.
  final CardPlan? card;

  @override
  ConsumerState<_ScheduledForm> createState() => _ScheduledFormState();
}

class _ScheduledFormState extends ConsumerState<_ScheduledForm> {
  /// The newest version of what is changed.
  late ScheduledItem? _item = widget.item;
  late final ScheduledDraft _draft = switch ((_item, widget.card)) {
    (final item?, _) => ScheduledDraft.of(item),
    (_, final card?) => ScheduledDraft(
      kind: ScheduledKind.installment,
      accountId: card.accountId,
      isOnCard: true,
      // The bank takes the payments on a card by itself.
      mode: PostingMode.auto,
      day: card.firstDay ?? todayOnPhone(ref),
    ),
    _ => ScheduledDraft(day: todayOnPhone(ref)),
  };

  /// What it was filled with: only what is different from it was entered here.
  late ScheduledDraft _filled = _draft.copy();
  late final _title = TextEditingController(text: _draft.title);
  late final _interval = TextEditingController(text: '${_draft.interval}');
  late final _times = TextEditingController(text: _draft.times?.toString());

  /// The category of each way the money goes, for whoever looks at another kind and comes back.
  final _categories = <FlowDirection, ScheduledCategory?>{};

  /// The rhythm is written with a number and a unit.
  late bool _isOther = !_isUsual;
  late bool _amountShown = _item == null || !ref.read(balanceHiddenProvider);

  /// Something was typed as an amount, also when it is none yet.
  bool _amountTouched = false;

  /// The fields that may stay empty and hold something that is no amount.
  final _unreadable = <String>{};

  /// The name that was filled in for a kind or a purchase. It goes with what it came from, unless somebody changed it.
  String _suggested = '';

  /// The currency of the amounts on the screen.
  late String _shownCurrency = _currency;

  /// How often the form was filled again with a newer version.
  int _round = 0;

  /// The account that was chosen has another currency, so the amount has to be written again.
  bool _emptied = false;
  late bool _more = _hasMore;
  final _once = OnceKey();
  ({ApiFailure failure, bool isStuck})? _unsure;

  /// Nobody knows whether the change was saved.
  bool _unsureChange = false;
  bool _busy = false;
  Object? _error;

  SchedulePreview? _preview;
  String _previewOf = '';
  int _previews = 0;
  Timer? _previewLater;

  /// What the form has a place for, from the top down. A message about anything else stands over the button.
  List<String> get _fields => [
    'kind',
    'title',
    if (!_kind.isInParts) 'amount',
    'account_id',
    'category_id',
    if (!_isFixed) ...[
      if (_kind.isInParts) ...planFields,
      'schedule.interval',
      'schedule.frequency',
      'schedule.starts_on',
      if (_kind == ScheduledKind.cardInstallment) 'fee',
    ],
    'posting_mode',
    ..._foldedFields,
  ];

  /// Those under "more details".
  List<String> get _foldedFields => [
    if (!_kind.isInParts) ...const ['schedule.ends_on', 'schedule.total_occurrences'],
    'contact_id',
  ];

  /// What it is for the API.
  ScheduledKind get _kind => _draft.kindFor(_item);

  /// Only its name and the like can be changed.
  bool get _isFixed => ScheduledDraft.isFixed(_item);

  bool get _isUsual => usualRhythms.contains((frequency: _draft.frequency, interval: _draft.interval));
  bool get _hasMore => (!_kind.isInParts && _draft.end != ScheduleEnd.never) || _draft.contact != null;
  FlowDirection get _direction => _draft.direction;
  String get _today => todayOnPhone(ref);

  Account? get _account => ref.read(accountsProvider).value?.find(_draft.accountId);

  String get _currency {
    if (_account case final account?) return account.currency;
    final item = _item;
    return item != null && item.account.id == _draft.accountId ? item.amount.currency : ref.read(baseCurrencyProvider);
  }

  @override
  void initState() {
    super.initState();
    _chooseAccount();
    _askForDays();
  }

  @override
  void dispose() {
    _previewLater?.cancel();
    for (final controller in [_title, _interval, _times]) {
      controller.dispose();
    }
    super.dispose();
  }

  /// The account that was used last, as a new transaction chooses it.
  void _chooseAccount() {
    final accounts = ref.read(accountsProvider).value;
    if (_item == null && _draft.accountId == null && accounts != null) {
      _draft.accountId = _filled.accountId = ref.read(lastAccountProvider).choose(accounts.inUse)?.id;
    }
    _checkAccount();
  }

  /// Another account can be a credit card, and have another currency, in which everything is another amount.
  void _checkAccount() {
    _draft.isOnCard = widget.card != null || _account?.type == AccountType.creditCard;
    final currency = _currency;
    if (currency == _shownCurrency) return;
    _shownCurrency = currency;
    final plan = _draft.plan;
    final had = _draft.amount != null || plan.principal != null;
    final own = _item?.amount.currency == currency ? ScheduledDraft.of(_item!) : null;
    _draft.amount = own?.amount;
    plan
      ..principal = own?.plan.principal
      ..fee = own?.plan.fee
      ..price = null;
    _unreadable.clear();
    _emptied = had && own == null;
    if (_emptied) _amountShown = true;
  }

  /// The amount is another one in the currency of the new account, and nobody wrote it yet.
  bool get _asksAgain =>
      _emptied && (_kind == ScheduledKind.loan ? _draft.plan.principal == null : _draft.amount == null);

  // The next days ------------------------------------------------------------------------------------------------

  /// Why there are no payments with these terms, as the API says it.
  String? _refusal;

  /// Asks for the days of what is chosen now, or for every payment of a plan, once it can be one. While a number is typed
  /// only after a [pause].
  void _askForDays({Duration? pause}) {
    final wrong = _draft.problems(_item, today: _today, most: maxEntryAmount).keys;
    const others = {'title', 'account_id'};
    final inParts = _kind.isInParts;
    final isAsked = !_isFixed && !wrong.any((name) => inParts ? !others.contains(name) : name.startsWith('schedule'));
    final request = isAsked ? _draft.previewJson(_item) : null;
    // Of something that stays as it is, only what is still to come is shown.
    final rest = !inParts && _draft.keepsDays(_item) ? _item!.schedule : null;
    final asked = request == null ? '' : '${jsonEncode(request)} ${rest?.continuesOn} ${rest?.lastOn}';
    if (asked == _previewOf) return;
    _previewOf = asked;
    _previewLater?.cancel();
    final ask = ++_previews;
    _refusal = null;
    if (request == null) {
      _preview = null;
      return;
    }
    Future<void> load() async {
      SchedulePreview? preview;
      String? refusal;
      try {
        preview = await ref.read(scheduledApiProvider).preview(request);
      } on ApiFailure catch (failure) {
        // It only helps: without an answer the form is just as good. That there are no such payments is worth a word.
        if (inParts && failure is ValidationFailure) refusal = failure.fields.values.firstOrNull?.firstOrNull;
      }
      if (!mounted || ask != _previews) return;
      setState(() {
        _refusal = refusal;
        _preview = rest == null ? preview : preview?.restOf(rest);
      });
    }

    pause == null ? unawaited(load()) : _previewLater = Timer(pause, load);
  }

  /// Every payment of the plan. Of one whose whole is known, the last takes what the others leave over.
  PlanPreview? get _payments {
    final payments = _preview?.plan;
    final item = _item;
    final plan = item?.plan;
    return payments == null ||
            plan == null ||
            plan.loan != null ||
            _draft.amount != item!.amount ||
            _draft.plan.count != plan.count
        ? payments
        : payments.ofWhole(plan.total.amount, plan.count);
  }

  /// Something of [fields] was changed: what was wrong there is said no more. The days can be others then.
  void _choose(Set<String> fields, VoidCallback change, {Duration? pause}) => setState(() {
    change();
    _error = _withoutFields(_error, fields);
    _askForDays(pause: pause);
  });

  static bool _isOf(String key, String name) => key == name || key.startsWith('$name.');

  static Object? _withoutFields(Object? error, Set<String> names) {
    if (error is! ValidationFailure || error.fields.isEmpty) return error;
    final left = {
      for (final MapEntry(:key, :value) in error.fields.entries)
        if (!names.any((name) => _isOf(key, name))) key: value,
    };
    return left.isEmpty ? null : ValidationFailure(message: error.message, details: error.details, fields: left);
  }

  // Saving -------------------------------------------------------------------------------------------------------

  Map<String, String> _missing() => {
    for (final MapEntry(key: name, value: problem)
        in _draft.problems(_item, today: _today, most: maxEntryAmount).entries)
      name: switch ((name, problem)) {
        ('title', _) => context.t('scheduled.form.missing.title'),
        ('account_id', _) => context.t('transactions.pick_account'),
        ('schedule.total_occurrences', _) => context.t('scheduled.form.missing.times', {
          'most': _kind.isInParts ? maxPayments : maxTimes,
        }),
        ('loan.annual_rate', _) => context.t('scheduled.plan.missing.rate'),
        ('paid_before', _) => context.t('scheduled.plan.missing.before'),
        ('turn', _) => context.t('scheduled.plan.missing.turn'),
        ('purchase_id', _) => context.t('scheduled.plan.missing.purchase'),
        (_, DraftProblem.notWhole) => context.t('scheduled.form.missing.interval', {'most': maxInterval}),
        (_, DraftProblem.past) => context.t('scheduled.form.missing.past'),
        (_, DraftProblem.beforeStart) => context.t('scheduled.form.missing.ends_before'),
        (_, DraftProblem.tooLow) => context.t('transactions.error.amount'),
        (_, DraftProblem.tooHigh) => context.t('amount.too_large'),
        _ => context.t('validation.required'),
      },
    // The terms stay as they are, and with them the currency.
    if (_isFixed && _currency != _item!.amount.currency)
      'account_id': context.t('scheduled.plan.missing.currency', {
        'currency': currencyName(context.strings, _item!.amount.currency),
      }),
    for (final name in _unreadable) name: context.t('amount.number'),
  };

  /// The message for a field, also one about a part of it.
  String? _wrong(String name) {
    final error = _error;
    if (error is! ValidationFailure) return null;
    final key = error.fields.keys.where((key) => _isOf(key, name)).firstOrNull;
    return key == null ? null : error.first(key);
  }

  void _show(Object error) {
    setState(() {
      _error = error;
      // Nothing that is wrong may be folded away.
      if (_foldedFields.any((name) => _wrong(name) != null)) _more = true;
      if (planAmounts.any((name) => _wrong(name) != null)) _amountShown = true;
    });
    if (error is ValidationFailure) _scrollToWrong();
  }

  final _places = <String, GlobalKey>{};

  /// [child] is where the message for [name] stands.
  Widget _at(String name, Widget child) => KeyedSubtree(key: _places.putIfAbsent(name, GlobalKey.new), child: child);

  /// The first field with a message may be out of sight.
  void _scrollToWrong() => WidgetsBinding.instance.addPostFrameCallback((_) {
    if (!mounted) return;
    final name = _fields.where((name) => _wrong(name) != null).firstOrNull;
    if (_places[name]?.currentContext case final shown?) {
      unawaited(
        Scrollable.ensureVisible(
          shown,
          alignment: 0.1,
          duration: const Duration(milliseconds: 200),
          curve: Curves.easeOut,
        ),
      );
    }
  });

  void _scrollUp() {
    final scroll = PrimaryScrollController.maybeOf(context);
    if (scroll?.hasClients ?? false) {
      unawaited(scroll!.animateTo(0, duration: const Duration(milliseconds: 200), curve: Curves.easeOut));
    }
  }

  /// Takes over what somebody else changed in the meantime. What was entered here stays.
  void _follow(ScheduledItem now) {
    final filled = ScheduledDraft.of(now);
    _draft.follow(_filled, filled);
    _filled = filled;
    _item = now;
    void write(TextEditingController field, String text) {
      if (field.text.trim() != text) field.text = text;
    }

    write(_title, _draft.title);
    write(_interval, '${_draft.interval ?? ''}');
    write(_times, '${_draft.times ?? ''}');
    _isOther = _isOther || !_isUsual;
    _more = _more || _hasMore;
    // The fields of a plan are filled again.
    _round++;
    _askForDays();
  }

  Future<ScheduledItem> _change(ScheduledItem item) async {
    final changes = _draft.changesOf(item);
    if (changes.isEmpty) return item;
    try {
      return await ref.read(scheduledChangesProvider.notifier).update(item.id, changes);
    } on ApiFailure catch (failure) {
      if (!mounted || !(failure is ConflictFailure || isLost(failure))) rethrow;
      final now = await itemNow(ref, item.id);
      if (now != null && mounted) {
        setState(() => _follow(now));
        // It was saved after all.
        if (isLost(failure) && _draft.changesOf(now).isEmpty) return now;
      }
      rethrow;
    }
  }

  /// Somebody looked, and it is not there: it is added as something new.
  void _saveAsNew() {
    _once.forget();
    unawaited(_save());
  }

  Future<void> _save() async {
    final missing = _missing();
    if (missing.isNotEmpty) return _show(localValidation(missing));
    setState(() {
      _busy = true;
      _error = null;
    });
    // The answer may come after the user left the form or the workspace.
    final messages = LateMessages(context);
    final container = ProviderScope.containerOf(context, listen: false);
    final owner = container.read(scheduledOwnerProvider);
    bool isHere() => container.read(scheduledOwnerProvider) == owner;
    final last = ref.read(lastAccountProvider);
    final now = ref.read(clockProvider);
    final item = _item;
    try {
      final saved = item == null
          ? await ref.read(scheduledChangesProvider.notifier).create(_draft.toJson(null), once: _once)
          : await _change(item);
      if (!isHere()) return;
      if (item == null) last.remember(saved.account.id);
      messages.say(widget.card?.done ?? messages.strings.t(item == null ? 'scheduled.added' : 'common.saved'));
      if (mounted) closePage(context, saved);
    } on ApiFailure catch (failure) {
      if (mounted && isPageOpen(context)) {
        setState(() => _busy = false);
        if (item == null && mayBeRecorded(failure)) {
          final isStuck = _once.isStuck(failure, now());
          setState(() => _unsure = (failure: failure, isStuck: isStuck));
          return _scrollUp();
        }
        // A refusal later does not tell what became of the change before it.
        setState(() => _unsureChange = _unsureChange || (item != null && isLost(failure)));
        _show(failure);
      } else if (isHere() && failure is! UnauthenticatedFailure) {
        messages.say(
          mayBeRecorded(failure)
              ? messages.strings.t('leave.maybe_saved')
              : messages.strings.t('leave.not_saved', {'reason': scheduledFailureMessage(messages.strings, failure)}),
        );
      }
    }
  }

  // Choices ------------------------------------------------------------------------------------------------------

  /// Fills in a name, as long as nobody wrote one.
  void _suggest(String name) {
    if (_title.text.trim() != _suggested) return;
    _title.text = _draft.title = _suggested = name;
  }

  /// [change] can turn the way the money goes. Categories are for money in or money out, and each way keeps its own.
  void _turn(VoidCallback change) {
    final before = _direction;
    change();
    final now = _direction;
    if (now == before) return;
    _categories[before] = _draft.category;
    _draft.category = _categories[now];
  }

  void _chooseKind(ScheduledKind kind) {
    if (kind == _draft.kind) return;
    _choose({..._fields}, () {
      _turn(() => _draft.kind = kind);
      _suggest(switch (kind) {
        ScheduledKind.salary || ScheduledKind.gameya => context.t('scheduled.kinds.${kind.api}'),
        _ => '',
      });
      _unreadable.clear();
      _draft.plan.purchase = null;
      if (kind.isEstimate) _amountShown = true;
    });
  }

  /// A change of the fields of a plan.
  void _changePlan(Set<String> fields, VoidCallback change, {bool isTyped = false}) =>
      _choose(fields, pause: isTyped ? _typingPause : null, () {
        final purchase = _draft.plan.purchase?.id;
        _turn(change);
        final now = _draft.plan.purchase;
        if (now != null && now.id != purchase) {
          _suggest(now.title.characters.take(maxTitle).toString());
        }
        if (fields.any(planAmounts.contains)) _amountTouched = true;
        // When it is asked again its field is empty.
        if (!_asksFee) _unreadable.remove('fee');
      });

  Future<void> _pickAccount() async {
    final picked = await pickAccount(
      context,
      title: context.t('scheduled.form.account.${_direction.name}'),
      currentId: _draft.accountId,
    );
    if (picked == null || !mounted) return;
    _choose({'account_id', 'purchase_id', ...planAmounts}, () {
      // Its purchases are on one card.
      if (picked.id != _draft.accountId) _draft.plan.purchase = null;
      _draft.accountId = picked.id;
      _checkAccount();
    });
  }

  Future<void> _pickCategory() async {
    final picked = await pickCategory(
      context,
      kind: _direction.categoryKind,
      currentId: _draft.category?.id,
      allowNone: true,
    );
    if (picked == null || !mounted) return;
    final category = picked.category;
    _choose(
      const {'category_id'},
      () => _draft.category = category == null
          ? null
          : (id: category.id, name: category.name, icon: category.icon, color: category.color),
    );
  }

  Future<void> _pickContact() async {
    final picked = await pickContact(context, current: _draft.contact, allowNone: true, moneyIn: _direction.isIncoming);
    if (picked != null && mounted) _choose(const {'contact_id'}, () => _draft.contact = picked.contact);
  }

  Future<void> _pickRhythm() async {
    final now = _isOther ? null : (frequency: _draft.frequency, interval: _draft.interval ?? 1);
    final picked = await _pickOne<Rhythm?>(context.t('scheduled.form.often'), now == null ? null : (value: now), {
      for (final rhythm in usualRhythms) rhythm: rhythmWords(context.strings, rhythm),
      null: context.t('scheduled.usual.other'),
    });
    if (picked == null || !mounted) return;
    _choose(const {'schedule.interval', 'schedule.frequency'}, () {
      _isOther = picked.value == null;
      if (picked.value case final rhythm?) {
        _draft.frequency = rhythm.frequency;
        _draft.interval = rhythm.interval;
        _interval.text = '${rhythm.interval}';
      }
    });
  }

  Future<void> _pickUnit() async {
    final picked = await _pickOne<Frequency>(
      context.t('scheduled.form.unit'),
      (value: _draft.frequency),
      {
        for (final unit in Frequency.values)
          // A quarter is three months to most people.
          if (unit != Frequency.quarterly || _item?.schedule.rhythm.frequency == unit)
            unit: context.t('scheduled.units.${unit.name}'),
      },
    );
    if (picked != null && mounted) _choose(const {'schedule.frequency'}, () => _draft.frequency = picked.value);
  }

  Future<void> _pickEnd() async {
    final picked = await _pickOne<ScheduleEnd>(
      context.t('scheduled.form.ends'),
      (value: _draft.end),
      {for (final end in ScheduleEnd.values) end: context.t('scheduled.ends.${end.name}')},
    );
    if (picked == null || !mounted) return;
    _choose(const {'schedule.ends_on', 'schedule.total_occurrences'}, () => _draft.end = picked.value);
  }

  /// One of [choices] from a sheet. Null when it was closed without a choice.
  Future<({T value})?> _pickOne<T>(String title, ({T value})? now, Map<T, String> choices) => showAppSheet<({T value})>(
    context,
    title: title,
    builder: (sheet) => OwnerGuard(
      isSheet: true,
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          for (final (index, MapEntry(key: value, value: label)) in choices.entries.indexed)
            ChoiceRow(
              key: ValueKey('choice-$index'),
              title: label,
              selected: now == null ? value == null : value == now.value,
              onTap: () => Navigator.of(sheet).pop((value: value)),
            ),
        ],
      ),
    ),
  );

  Future<void> _pickFirstDay() async {
    final today = _today;
    final day = _draft.day;
    final picked = await pickDay(
      context,
      current: day == null || day.compareTo(today) < 0 ? today : day,
      first: today,
      last: lastEntryDay,
      today: today,
    );
    if (picked != null && mounted) _choose(const {'schedule.starts_on', 'schedule.ends_on'}, () => _draft.day = picked);
  }

  Future<void> _pickLastDay() async {
    final today = _today;
    final start = _draft.startsOn(_item) ?? today;
    final picked = await pickDay(
      context,
      current: _draft.endsOn ?? (start.compareTo(today) < 0 ? today : start),
      first: start,
      last: lastEntryDay,
      today: today,
    );
    if (picked != null && mounted) _choose(const {'schedule.ends_on'}, () => _draft.endsOn = picked);
  }

  // The form -----------------------------------------------------------------------------------------------------

  @override
  Widget build(BuildContext context) {
    // The field learns from it how many decimals a currency has.
    ref.watch(currenciesProvider);
    ref.watch(accountsProvider);
    ref.listen(
      accountsProvider,
      (_, _) => setState(() {
        _chooseAccount();
        _askForDays();
      }),
    );
    // What is changed stays loaded: after a lost answer it tells whether the change was saved.
    if (_item case final item?) ref.listen(scheduledItemProvider(item.id), (_, _) {});
    return LeaveGuard(
      unsaved: _amountTouched || !_draft.isLike(_filled),
      saving: _busy,
      child: AppPage(
        title:
            widget.card?.title ?? context.t(_item == null ? 'scheduled.form.add_title' : 'scheduled.form.edit_title'),
        bottom: Column(
          mainAxisSize: MainAxisSize.min,
          crossAxisAlignment: CrossAxisAlignment.stretch,
          children: [
            if (_unsureChange)
              Padding(
                padding: const EdgeInsetsDirectional.only(bottom: AppSpacing.md),
                child: Semantics(
                  liveRegion: true,
                  child: Text(
                    context.t('scheduled.unsure.change'),
                    key: const Key('form-error'),
                    style: AppText.body.copyWith(color: AppColors.danger),
                  ),
                ),
              )
            else
              ScheduledError(_overButton),
            AppButton(
              key: const Key('scheduled-save'),
              label: context.t(_item == null ? 'scheduled.form.add' : 'common.save'),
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

  /// What stands over the button. The field that says why may be out of sight, and some have no place of their own.
  Object? get _overButton {
    final error = _error;
    if (error is! ValidationFailure || error.fields.isEmpty) return error;
    final names = _fields;
    final odd = error.fields.keys.where((key) => !names.any((name) => _isOf(key, name))).firstOrNull;
    return ConflictFailure(
      code: 'validation',
      message: odd == null ? context.t('error.validation') : error.first(odd) ?? context.t('error.validation'),
    );
  }

  List<Widget> _content(BuildContext context) {
    final item = _item;
    final inParts = _kind.isInParts;
    return [
      if (_unsure case (:final failure, :final isStuck)) ...[
        UnsureNotice(
          failure,
          isStuck: isStuck,
          message: context.t(
            isStuck
                ? 'scheduled.unsure.stuck'
                : failure.code == 'idempotency_in_progress'
                ? 'scheduled.unsure.running'
                : 'scheduled.unsure.lost',
          ),
          lookLabel: context.t('scheduled.unsure.look'),
          lookPermission: 'scheduled.view',
          onLook: () => openScheduled(context),
          againLabel: context.t('scheduled.unsure.again'),
          onAgain: _busy ? null : _saveAsNew,
        ),
        const SectionGap(),
      ],
      if (item != null) ...[
        Text(context.t('scheduled.form.edit_text'), style: AppText.body.copyWith(color: AppColors.muted)),
        const SectionGap(),
      ],
      // What is paid in parts stays what it is.
      if (widget.card == null && item?.plan == null) ...[
        PartLabel(context.t('scheduled.form.kind')),
        for (final kind in ScheduledKind.choices)
          // Money in never becomes money out, and what simply repeats does not become a plan.
          if (item == null || (kind.direction == item.direction && !kind.isInParts))
            ChoiceRow(
              key: ValueKey('kind-${kind.api}'),
              title: context.t('scheduled.kinds.${kind.api}'),
              selected: kind == _draft.kind,
              onTap: () => _chooseKind(kind),
            ),
        _at('kind', FieldProblem(_wrong('kind'))),
        const SizedBox(height: AppSpacing.sm),
      ],
      _at(
        'title',
        AppTextField(
          key: const Key('scheduled-title'),
          controller: _title,
          label: context.t('scheduled.form.title'),
          hint: context.t(switch (_kind) {
            ScheduledKind.loan || ScheduledKind.gameya => 'scheduled.form.title_hint.${_kind.api}',
            _ when inParts => 'scheduled.form.title_hint.parts',
            _ => 'scheduled.form.title_hint.${_direction.name}',
          }),
          error: _wrong('title'),
          maxLength: maxTitle,
          textInputAction: TextInputAction.next,
          onChanged: (text) => _choose(const {'title'}, () => _draft.title = text),
        ),
      ),
      const SectionGap(),
      if (!inParts) ...[_at('amount', _amount(context)), const SectionGap()],
      ..._accountPart(context),
      if (item != null && _isFixed) ...[
        NoticeCard(key: const Key('terms-fixed'), icon: LucideIcons.lock, message: context.t('scheduled.plan.fixed')),
        const SizedBox(height: AppSpacing.md),
        FactsCard(key: const Key('plan-terms'), children: planTerms(context, ref, item)),
        const SectionGap(),
      ] else ...[
        if (inParts) ...[
          if (_asksAgain) ...[
            NoticeCard(key: const Key('asks-again'), message: context.t('scheduled.form.currency_changed')),
            const SizedBox(height: AppSpacing.md),
          ],
          _plan(),
          const SectionGap(),
        ],
        ..._when(context),
        const SectionGap(),
        if (_asksFee && _amountShown) ...[
          _at(
            'fee',
            AmountField(
              key: ValueKey('scheduled-fee $_currency $_round'),
              label: context.t('scheduled.plan.fee'),
              currency: _currency,
              initialAmount: _draft.plan.fee?.amount,
              help: context.t('scheduled.plan.fee_hint'),
              error: _wrong('fee'),
              onUnreadable: (isUnreadable) => _setUnreadable('fee', isUnreadable),
              onChanged: (fee) => _changePlan(const {'fee'}, isTyped: true, () => _draft.plan.fee = fee),
            ),
          ),
          const SectionGap(),
        ],
        if (inParts) ...[
          PlanPayments(
            payments: _payments,
            refusal: _refusal,
            kind: _kind,
            isLent: _draft.plan.isLent,
            price: _draft.takesPurchase(item) || !_kind.isInstalments ? null : _draft.plan.price,
          ),
          const SectionGap(),
        ],
      ],
      // One that changes is always asked for.
      if (!_draft.kind.isEstimate) ...[
        PartLabel(context.t('scheduled.form.mode')),
        for (final mode in PostingMode.values)
          ChoiceRow(
            key: ValueKey('mode-${mode.api}'),
            title: context.t('scheduled.modes.${mode.api}.title'),
            hint: context.t('scheduled.modes.${mode.api}.hint'),
            selected: mode == _draft.mode,
            onTap: () => _choose(const {'posting_mode'}, () => _draft.mode = mode),
          ),
        _at('posting_mode', FieldProblem(_wrong('posting_mode'))),
      ],
      if (!inParts || _asksForContact) ...[
        Align(
          alignment: AlignmentDirectional.centerStart,
          child: AppButton(
            key: const Key('scheduled-more'),
            label: context.t(_more ? 'transactions.less' : 'transactions.more'),
            kind: AppButtonKind.text,
            icon: _more ? LucideIcons.chevronUp : LucideIcons.chevronDown,
            expand: false,
            onPressed: () => setState(() => _more = !_more),
          ),
        ),
        if (_more) ..._folded(context),
      ],
    ];
  }

  /// What somebody pays or gets each time.
  Widget _amount(BuildContext context) {
    final isEstimate = _draft.kind.isEstimate;
    return _amountShown
        ? AmountField(
            key: ValueKey('scheduled-amount $_currency'),
            label: context.t(isEstimate ? 'scheduled.form.estimate' : 'scheduled.form.amount'),
            currency: _currency,
            initialAmount: _draft.amount?.amount,
            help: _asksAgain
                ? context.t('scheduled.form.currency_changed')
                : isEstimate
                ? context.t('scheduled.form.estimate_hint')
                : null,
            error: _wrong('amount'),
            onChanged: (amount) => _choose(const {'amount'}, () {
              _draft.amount = amount;
              _amountTouched = true;
            }),
          )
        : HiddenAmount(
            key: const Key('scheduled-amount-hidden'),
            title: context.t('scheduled.form.amount'),
            amount: _draft.amount,
            onShow: () => setState(() => _amountShown = true),
          );
  }

  /// The bank takes its fee with the first payment.
  bool get _asksFee => _kind == ScheduledKind.cardInstallment && _draft.plan.paidBefore == 0;

  void _setUnreadable(String name, bool isUnreadable) =>
      isUnreadable ? _unreadable.add(name) : _unreadable.remove(name);

  Widget _plan() => PlanFields(
    key: ValueKey('plan $_round'),
    draft: _draft,
    item: _item,
    currency: _currency,
    isMonthly: !_isOther && _draft.frequency == Frequency.monthly && _draft.interval == 1,
    amountsShown: _amountShown,
    onShowAmounts: () => setState(() => _amountShown = true),
    wrong: _wrong,
    place: _at,
    onChanged: _changePlan,
    onUnreadable: _setUnreadable,
  );

  /// The account with what it means for who sees it, and the category.
  List<Widget> _accountPart(BuildContext context) {
    final account = _account;
    final accounts = ref.read(accountsProvider).value;
    final item = _item;
    final rows = [
      if (widget.card == null)
        PickRow(
          key: const Key('scheduled-account'),
          leading: account == null ? null : AccountIcon(account.type),
          title: context.t('scheduled.form.account.${_direction.name}'),
          value: account?.name ?? (item?.account.id == _draft.accountId ? item?.account.name : null),
          none: context.t(
            accounts != null && accounts.inUse.isEmpty ? 'transactions.first_account' : 'transactions.pick_account',
          ),
          error: _wrong('account_id'),
          onPick: _pickAccount,
        ),
      if (ref.watch(canProvider('categories.view')) && !_draft.kind.hasOwnCategories)
        PickRow(
          key: const Key('scheduled-category'),
          leading: CategoryIcon(icon: _draft.category?.icon, color: _draft.category?.color),
          title: context.t('scheduled.form.category'),
          value: _draft.category?.name,
          none: context.t('categories.pick_none'),
          error: _wrong('category_id'),
          onPick: _pickCategory,
        ),
    ];
    return [
      if (rows.isNotEmpty) _at('account_id', _at('category_id', AppListCard(children: rows))),
      if (account != null)
        // What was private so far.
        if (!account.isPrivate && (item?.isPrivate ?? false))
          _notice('scheduled-becomes-shared', LucideIcons.users, 'scheduled.form.becomes_shared')
        else if (account.isPrivate && !ref.watch(isAloneProvider))
          _notice('scheduled-private', LucideIcons.lock, 'scheduled.form.private'),
      if (rows.isNotEmpty) const SectionGap(),
    ];
  }

  bool get _asksForContact => ref.watch(canProvider('contacts.view')) || _draft.contact != null;

  Widget _notice(String key, IconData icon, String message) => Padding(
    padding: const EdgeInsetsDirectional.only(top: AppSpacing.md),
    child: NoticeCard(key: Key(key), icon: icon, message: context.t(message)),
  );

  /// How often, from which day, and the next days that makes.
  List<Widget> _when(BuildContext context) {
    final item = _item;
    final day = _draft.day;
    final preview = _preview;
    final inParts = _kind.isInParts;
    final often = PickRow(
      key: const Key('scheduled-often'),
      title: context.t('scheduled.form.often'),
      value: _isOther
          ? context.t('scheduled.usual.other')
          : rhythmWords(context.strings, (frequency: _draft.frequency, interval: _draft.interval ?? 1)),
      error: _isOther ? null : _wrong('schedule.interval'),
      onPick: _pickRhythm,
    );
    return [
      PartLabel(context.t('scheduled.form.when')),
      if (_isOther) ...[
        AppListCard(children: [often]),
        const SizedBox(height: AppSpacing.md),
        _at(
          'schedule.interval',
          NumberField(
            key: const Key('scheduled-every'),
            controller: _interval,
            label: context.t('scheduled.form.every'),
            error: _wrong('schedule.interval'),
            digits: 3,
            onChanged: (number) =>
                _choose(const {'schedule.interval'}, pause: _typingPause, () => _draft.interval = number),
          ),
        ),
        const SizedBox(height: AppSpacing.md),
      ],
      _at(
        'schedule.starts_on',
        _at(
          'schedule.frequency',
          AppListCard(
            children: [
              if (_isOther)
                PickRow(
                  key: const Key('scheduled-unit'),
                  title: context.t('scheduled.form.unit'),
                  value: context.t('scheduled.units.${_draft.frequency.name}'),
                  error: _wrong('schedule.frequency'),
                  onPick: _pickUnit,
                )
              else if (widget.card == null)
                often,
              PickRow(
                key: const Key('scheduled-day'),
                title: context.t(
                  inParts
                      ? (_draft.plan.paidBefore > 0 ? 'scheduled.plan.next_payment' : 'scheduled.plan.first_payment')
                      : item == null
                      ? 'scheduled.form.first_day'
                      : 'scheduled.form.next_day',
                ),
                value: day == null ? null : dayName(context, day, _today),
                none: context.t('scheduled.form.pick_day'),
                note: item != null
                    ? null
                    : context.t(widget.card == null ? 'scheduled.form.first_day_hint' : 'scheduled.plan.card_day_hint'),
                error: _wrong('schedule.starts_on'),
                onPick: _pickFirstDay,
              ),
            ],
          ),
        ),
      ),
      // Every payment of a plan stands under the form.
      if (preview != null && !inParts)
        Padding(
          padding: const EdgeInsetsDirectional.only(top: AppSpacing.sm, start: AppSpacing.xs),
          child: Semantics(
            liveRegion: true,
            child: Text(
              key: const Key('scheduled-preview'),
              preview.days.isEmpty
                  ? context.t('scheduled.form.no_days')
                  : [
                      '${context.t('scheduled.form.days')} ${preview.days.take(3).map((day) => formatIsoDay(context.strings, day)).join(context.t('common.list_separator'))}',
                      if (preview case SchedulePreview(:final count?, :final lastOn?))
                        context.t('scheduled.form.until', {
                          'count': count,
                          'date': formatIsoDay(context.strings, lastOn),
                        }),
                    ].join('\n'),
              style: AppText.caption,
            ),
          ),
        ),
    ];
  }

  /// What most plans do not need.
  List<Widget> _folded(BuildContext context) => [
    const SizedBox(height: AppSpacing.sm),
    if (!_kind.isInParts) ...[
      _at(
        'schedule.ends_on',
        AppListCard(
          children: [
            PickRow(
              key: const Key('scheduled-end'),
              title: context.t('scheduled.form.ends'),
              value: context.t('scheduled.ends.${_draft.end.name}'),
              onPick: _pickEnd,
            ),
            if (_draft.end == ScheduleEnd.on)
              PickRow(
                key: const Key('scheduled-last-day'),
                title: context.t('scheduled.form.last_day'),
                value: _draft.endsOn == null ? null : formatIsoDay(context.strings, _draft.endsOn!),
                none: context.t('scheduled.form.pick_day'),
                error: _wrong('schedule.ends_on'),
                onPick: _pickLastDay,
              ),
          ],
        ),
      ),
      if (_draft.end == ScheduleEnd.after) ...[
        const SizedBox(height: AppSpacing.md),
        _at(
          'schedule.total_occurrences',
          NumberField(
            key: const Key('scheduled-times'),
            controller: _times,
            label: context.t('scheduled.form.times'),
            help: _item == null
                ? null
                : context.t('scheduled.form.times_from', {
                    'date': formatIsoDay(context.strings, _draft.startsOn(_item) ?? _today),
                  }),
            error: _wrong('schedule.total_occurrences'),
            digits: 4,
            onChanged: (number) =>
                _choose(const {'schedule.total_occurrences'}, pause: _typingPause, () => _draft.times = number),
          ),
        ),
      ],
      const SizedBox(height: AppSpacing.md),
    ],
    if (_asksForContact)
      _at(
        'contact_id',
        AppListCard(
          children: [
            PickRow(
              key: const Key('scheduled-contact'),
              title: context.t('scheduled.form.contact'),
              value: _draft.contact?.name,
              none: context.t('contacts.pick_none'),
              error: _wrong('contact_id'),
              onPick: ref.watch(canProvider('contacts.view')) ? _pickContact : null,
            ),
          ],
        ),
      ),
  ];
}
