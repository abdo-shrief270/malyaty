import 'dart:async';
import 'dart:convert';

import 'package:flutter/services.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:lucide_icons_flutter/lucide_icons.dart';
import 'package:material_ui/material_ui.dart';

import '../../../app/app_strings.dart';
import '../../../core/api/api_failure.dart';
import '../../../core/privacy/balance_visibility.dart';
import '../../../core/session/session_providers.dart';
import '../../../core/text/digits.dart';
import '../../../core/widgets/widgets.dart';
import '../../accounts/accounts_feature.dart' show Account, AccountIcon, accountsProvider, pickAccount;
import '../../categories/categories_feature.dart' show CategoryIcon, pickCategory;
import '../../contacts/contacts_feature.dart' show isAloneProvider, pickContact;
import '../../currency/currency_feature.dart' show AmountField, currenciesProvider, pickDay;
import '../../transactions/transactions_feature.dart'
    show
        FieldProblem,
        OnceKey,
        OwnerGuard,
        PickRow,
        RecordRow,
        UnsureNotice,
        baseCurrencyProvider,
        dayName,
        isLost,
        lastAccountProvider,
        lastEntryDay,
        maxEntryAmount,
        mayBeRecorded,
        partError,
        todayOnPhone;
import '../data/scheduled_api.dart';
import '../domain/scheduled_draft.dart';
import '../domain/scheduled_item.dart';
import 'parts.dart';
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

/// Opens the form for [item], as far as its `can.update` allows it.
Future<void> editScheduled(BuildContext context, ScheduledItem item) => Navigator.of(context).push(
  MaterialPageRoute<ScheduledItem>(
    builder: (_) => OwnerGuard(child: _ScheduledForm(item: item)),
  ),
);

/// How long the typing pauses before the API is asked for the next days.
const _typingPause = Duration(milliseconds: 350);

class _ScheduledForm extends ConsumerStatefulWidget {
  const _ScheduledForm({this.item});

  /// Null for a new one.
  final ScheduledItem? item;

  @override
  ConsumerState<_ScheduledForm> createState() => _ScheduledFormState();
}

class _ScheduledFormState extends ConsumerState<_ScheduledForm> {
  /// The newest version of what is changed.
  late ScheduledItem? _item = widget.item;
  late final ScheduledDraft _draft = _item == null ? ScheduledDraft(day: todayOnPhone(ref)) : ScheduledDraft.of(_item!);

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

  static const _fields = [
    'kind', 'title', 'amount', 'account_id', 'category_id', 'contact_id', 'posting_mode', 'schedule', //
  ];

  /// Those under "more details".
  static const _foldedFields = ['schedule.ends_on', 'schedule.total_occurrences', 'contact_id'];

  bool get _isUsual => usualRhythms.contains((frequency: _draft.frequency, interval: _draft.interval));
  bool get _hasMore => _draft.end != ScheduleEnd.never || _draft.contact != null;
  FlowDirection get _direction => _draft.kind.direction;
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
    if (_item != null || _draft.accountId != null || accounts == null) return;
    final before = _currency;
    _draft.accountId = _filled.accountId = ref.read(lastAccountProvider).choose(accounts.inUse)?.id;
    _checkCurrency(before);
  }

  /// It is another amount in another currency.
  void _checkCurrency(String before) {
    final currency = _currency;
    if (currency == before) return;
    final had = _draft.amount != null;
    _draft.amount = _item?.amount.currency == currency ? _item!.amount : null;
    _emptied = had && _draft.amount == null;
    if (_emptied) _amountShown = true;
  }

  // The next days ------------------------------------------------------------------------------------------------

  /// Asks for the days of what is chosen now, once it can be a plan. While a number is typed only after a [pause].
  void _askForDays({Duration? pause}) {
    final wrong = _draft.problems(_item, today: _today, most: maxEntryAmount).keys;
    final body = wrong.any((name) => name.startsWith('schedule')) ? '' : jsonEncode(_draft.scheduleJson(_item));
    // Of a plan that stays, only what is still to come is shown.
    final plan = _draft.keepsDays(_item) ? _item!.schedule : null;
    final asked = body.isEmpty ? '' : '$body ${plan?.continuesOn} ${plan?.lastOn}';
    if (asked == _previewOf) return;
    _previewOf = asked;
    _previewLater?.cancel();
    final ask = ++_previews;
    if (body.isEmpty) {
      _preview = null;
      return;
    }
    Future<void> load() async {
      SchedulePreview? preview;
      try {
        preview = await ref.read(scheduledApiProvider).preview(_draft.scheduleJson(_item));
      } on ApiFailure {
        // It only helps: without an answer the form is just as good.
      }
      if (!mounted || ask != _previews) return;
      setState(() => _preview = plan == null ? preview : preview?.restOf(plan));
    }

    pause == null ? unawaited(load()) : _previewLater = Timer(pause, load);
  }

  /// Something was chosen. [ofSchedule] when the days can be others.
  void _choose(VoidCallback change, {bool ofSchedule = false, Duration? pause}) => setState(() {
    change();
    if (ofSchedule) _askForDays(pause: pause);
  });

  // Saving -------------------------------------------------------------------------------------------------------

  Map<String, String> _missing() => {
    for (final MapEntry(key: name, value: problem)
        in _draft.problems(_item, today: _today, most: maxEntryAmount).entries)
      name: switch ((name, problem)) {
        ('title', _) => context.t('scheduled.form.missing.title'),
        ('account_id', _) => context.t('transactions.pick_account'),
        ('schedule.total_occurrences', _) => context.t('scheduled.form.missing.times', {'most': maxTimes}),
        (_, DraftProblem.notWhole) => context.t('scheduled.form.missing.interval', {'most': maxInterval}),
        (_, DraftProblem.past) => context.t('scheduled.form.missing.past'),
        (_, DraftProblem.beforeStart) => context.t('scheduled.form.missing.ends_before'),
        (_, DraftProblem.tooLow) => context.t('transactions.error.amount'),
        (_, DraftProblem.tooHigh) => context.t('amount.too_large'),
        _ => context.t('validation.required'),
      },
  };

  /// The message for a field, also one inside the schedule.
  String? _wrong(String name) => switch (_error) {
    final ValidationFailure error when error.fields.containsKey(name) => error.first(name),
    _ when name.contains('.') => null,
    final error => partError(error, name),
  };

  void _show(Object error) {
    setState(() {
      _error = error;
      // Nothing that is wrong may be folded away.
      if (_foldedFields.any((name) => _wrong(name) != null)) {
        _more = true;
      }
      if (_wrong('amount') != null) _amountShown = true;
    });
    if (error is ValidationFailure) _scrollTo(error);
  }

  final _whenKey = GlobalKey();
  final _foldedKey = GlobalKey();

  /// The first field with a message may be out of sight.
  void _scrollTo(ValidationFailure error) {
    final names = error.fields.keys;
    final part = names.every(_foldedFields.contains)
        ? _foldedKey
        : names.every((name) => name.startsWith('schedule') || _foldedFields.contains(name))
        ? _whenKey
        : null;
    WidgetsBinding.instance.addPostFrameCallback((_) {
      if (!mounted) return;
      if (part?.currentContext case final shown?) {
        unawaited(Scrollable.ensureVisible(shown, duration: const Duration(milliseconds: 200), curve: Curves.easeOut));
      } else {
        _scrollUp();
      }
    });
  }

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
      _unsureChange = false;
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
      messages.say(messages.strings.t(item == null ? 'scheduled.added' : 'common.saved'));
      if (mounted) closePage(context, saved);
    } on ApiFailure catch (failure) {
      if (mounted && isPageOpen(context)) {
        setState(() => _busy = false);
        if (item == null && mayBeRecorded(failure)) {
          final isStuck = _once.isStuck(failure, now());
          setState(() => _unsure = (failure: failure, isStuck: isStuck));
          return _scrollUp();
        }
        setState(() => _unsureChange = item != null && isLost(failure));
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

  void _chooseKind(ScheduledKind kind) => _choose(() {
    if (kind.direction != _direction) {
      // Categories are for money in or money out.
      _categories[_direction] = _draft.category;
      _draft.category = _categories[kind.direction];
    }
    final salary = context.t('scheduled.kinds.salary');
    if (kind == ScheduledKind.salary && _title.text.trim().isEmpty) {
      _title.text = _draft.title = salary;
    } else if (_draft.kind == ScheduledKind.salary && _item == null && _title.text == salary) {
      _title.text = _draft.title = '';
    }
    _draft.kind = kind;
    if (kind.isEstimate) _amountShown = true;
  });

  Future<void> _pickAccount() async {
    final picked = await pickAccount(
      context,
      title: context.t('scheduled.form.account.${_direction.name}'),
      currentId: _draft.accountId,
    );
    if (picked == null || !mounted) return;
    _choose(() {
      final before = _currency;
      _draft.accountId = picked.id;
      _checkCurrency(before);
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
      () => _draft.category = category == null
          ? null
          : (id: category.id, name: category.name, icon: category.icon, color: category.color),
    );
  }

  Future<void> _pickContact() async {
    final picked = await pickContact(context, current: _draft.contact, allowNone: true, moneyIn: _direction.isIncoming);
    if (picked != null && mounted) _choose(() => _draft.contact = picked.contact);
  }

  Future<void> _pickRhythm() async {
    final now = _isOther ? null : (frequency: _draft.frequency, interval: _draft.interval ?? 1);
    final picked = await _pickOne<Rhythm?>(context.t('scheduled.form.often'), now == null ? null : (value: now), {
      for (final rhythm in usualRhythms) rhythm: rhythmWords(context.strings, rhythm),
      null: context.t('scheduled.usual.other'),
    });
    if (picked == null || !mounted) return;
    _choose(ofSchedule: true, () {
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
    if (picked != null && mounted) _choose(ofSchedule: true, () => _draft.frequency = picked.value);
  }

  Future<void> _pickEnd() async {
    final picked = await _pickOne<ScheduleEnd>(
      context.t('scheduled.form.ends'),
      (value: _draft.end),
      {for (final end in ScheduleEnd.values) end: context.t('scheduled.ends.${end.name}')},
    );
    if (picked != null && mounted) _choose(ofSchedule: true, () => _draft.end = picked.value);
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
    if (picked != null && mounted) _choose(ofSchedule: true, () => _draft.day = picked);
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
    if (picked != null && mounted) _choose(ofSchedule: true, () => _draft.endsOn = picked);
  }

  // The form -----------------------------------------------------------------------------------------------------

  @override
  Widget build(BuildContext context) {
    // The field learns from it how many decimals a currency has.
    ref.watch(currenciesProvider);
    ref.watch(accountsProvider);
    ref.listen(accountsProvider, (_, _) => setState(_chooseAccount));
    // What is changed stays loaded: after a lost answer it tells whether the change was saved.
    if (_item case final item?) ref.listen(scheduledItemProvider(item.id), (_, _) {});
    final atField = _error is ValidationFailure && _fields.any((name) => partError(_error, name) != null);
    return LeaveGuard(
      unsaved: _amountTouched || !_draft.isLike(_filled),
      saving: _busy,
      child: AppPage(
        title: context.t(_item == null ? 'scheduled.form.add_title' : 'scheduled.form.edit_title'),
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
              // The field that says why may be out of sight.
              ScheduledError(atField ? _checkFields : _error),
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

  Object get _checkFields => ConflictFailure(code: 'validation', message: context.t('error.validation'));

  List<Widget> _content(BuildContext context) {
    final account = _account;
    final accounts = ref.read(accountsProvider).value;
    final item = _item;
    final isEstimate = _draft.kind.isEstimate;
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
      PartLabel(context.t('scheduled.form.kind')),
      for (final kind in ScheduledKind.simple)
        // Money in never becomes money out.
        if (item == null || kind.direction == item.direction)
          ChoiceRow(
            key: ValueKey('kind-${kind.api}'),
            title: context.t('scheduled.kinds.${kind.api}'),
            selected: kind == _draft.kind,
            onTap: () => _chooseKind(kind),
          ),
      FieldProblem(_wrong('kind')),
      const SizedBox(height: AppSpacing.sm),
      AppTextField(
        key: const Key('scheduled-title'),
        controller: _title,
        label: context.t('scheduled.form.title'),
        hint: context.t('scheduled.form.title_hint.${_direction.name}'),
        error: _wrong('title'),
        maxLength: maxTitle,
        textInputAction: TextInputAction.next,
        onChanged: (text) => _choose(() => _draft.title = text),
      ),
      const SectionGap(),
      if (_amountShown)
        AmountField(
          key: ValueKey('scheduled-amount $_currency'),
          label: context.t(isEstimate ? 'scheduled.form.estimate' : 'scheduled.form.amount'),
          currency: _currency,
          initialAmount: _draft.amount?.amount,
          help: _emptied && _draft.amount == null
              ? context.t('scheduled.form.currency_changed')
              : isEstimate
              ? context.t('scheduled.form.estimate_hint')
              : null,
          error: _wrong('amount'),
          onChanged: (amount) => _choose(() {
            _draft.amount = amount;
            _amountTouched = true;
          }),
        )
      else
        AppListCard(
          children: [
            RecordRow(
              key: const Key('scheduled-amount-hidden'),
              title: context.t('scheduled.form.amount'),
              lines: [Text(context.t('transactions.amount_show'), style: AppText.caption)],
              amount: _draft.amount == null ? null : MoneyText(_draft.amount!, sign: MoneySign.none),
              onTap: () => setState(() => _amountShown = true),
            ),
          ],
        ),
      const SectionGap(),
      AppListCard(
        children: [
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
          if (ref.watch(canProvider('categories.view')))
            PickRow(
              key: const Key('scheduled-category'),
              leading: CategoryIcon(icon: _draft.category?.icon, color: _draft.category?.color),
              title: context.t('scheduled.form.category'),
              value: _draft.category?.name,
              none: context.t('categories.pick_none'),
              error: _wrong('category_id'),
              onPick: _pickCategory,
            ),
        ],
      ),
      if (account != null)
        // What was private so far.
        if (!account.isPrivate && (item?.isPrivate ?? false))
          _notice('scheduled-becomes-shared', LucideIcons.users, 'scheduled.form.becomes_shared')
        else if (account.isPrivate && !ref.watch(isAloneProvider))
          _notice('scheduled-private', LucideIcons.lock, 'scheduled.form.private'),
      const SectionGap(),
      Column(key: _whenKey, crossAxisAlignment: CrossAxisAlignment.stretch, children: _when(context)),
      const SectionGap(),
      // One that changes is always asked for.
      if (!isEstimate) ...[
        PartLabel(context.t('scheduled.form.mode')),
        for (final mode in PostingMode.values)
          ChoiceRow(
            key: ValueKey('mode-${mode.api}'),
            title: context.t('scheduled.modes.${mode.api}.title'),
            hint: context.t('scheduled.modes.${mode.api}.hint'),
            selected: mode == _draft.mode,
            onTap: () => _choose(() => _draft.mode = mode),
          ),
        FieldProblem(_wrong('posting_mode')),
      ],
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
      if (_more) Column(key: _foldedKey, crossAxisAlignment: CrossAxisAlignment.stretch, children: _folded(context)),
    ];
  }

  Widget _notice(String key, IconData icon, String message) => Padding(
    padding: const EdgeInsetsDirectional.only(top: AppSpacing.md),
    child: NoticeCard(key: Key(key), icon: icon, message: context.t(message)),
  );

  /// How often, from which day, and the next days that makes.
  List<Widget> _when(BuildContext context) {
    final item = _item;
    final day = _draft.day;
    final preview = _preview;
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
        _number(
          key: const Key('scheduled-every'),
          controller: _interval,
          label: 'scheduled.form.every',
          error: _wrong('schedule.interval'),
          digits: 3,
          onChanged: (number) => _draft.interval = number,
        ),
        const SizedBox(height: AppSpacing.md),
      ],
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
          else
            often,
          PickRow(
            key: const Key('scheduled-day'),
            title: context.t(item == null ? 'scheduled.form.first_day' : 'scheduled.form.next_day'),
            value: day == null ? null : dayName(context, day, _today),
            none: context.t('scheduled.form.pick_day'),
            note: item == null ? context.t('scheduled.form.first_day_hint') : null,
            error: _wrong('schedule.starts_on'),
            onPick: _pickFirstDay,
          ),
        ],
      ),
      if (preview != null)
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

  Widget _number({
    required Key key,
    required TextEditingController controller,
    required String label,
    required String? error,
    required int digits,
    required ValueChanged<int?> onChanged,
    String? help,
  }) => AppTextField(
    key: key,
    controller: controller,
    label: context.t(label),
    help: help,
    error: error,
    keyboardType: TextInputType.number,
    inputFormatters: [const CodeDigitsFormatter(), LengthLimitingTextInputFormatter(digits)],
    onChanged: (text) => _choose(ofSchedule: true, pause: _typingPause, () => onChanged(int.tryParse(text))),
  );

  /// What most plans do not need.
  List<Widget> _folded(BuildContext context) => [
    const SizedBox(height: AppSpacing.sm),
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
    if (_draft.end == ScheduleEnd.after)
      Padding(
        padding: const EdgeInsetsDirectional.only(top: AppSpacing.md),
        child: _number(
          key: const Key('scheduled-times'),
          controller: _times,
          label: 'scheduled.form.times',
          help: _item == null
              ? null
              : context.t('scheduled.form.times_from', {
                  'date': formatIsoDay(context.strings, _draft.startsOn(_item) ?? _today),
                }),
          error: _wrong('schedule.total_occurrences'),
          digits: 4,
          onChanged: (number) => _draft.times = number,
        ),
      ),
    if (ref.watch(canProvider('contacts.view')) || _draft.contact != null) ...[
      const SizedBox(height: AppSpacing.md),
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
    ],
  ];
}
