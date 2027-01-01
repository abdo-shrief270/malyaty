import 'package:flutter/foundation.dart' show mapEquals;
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';

import '../../../app/app_strings.dart';
import '../../../core/api/json.dart';
import '../../../core/money/money_formatter.dart';
import '../../../core/privacy/balance_visibility.dart';
import '../../../core/session/session_providers.dart';
import '../../../core/widgets/widgets.dart';
import '../../accounts/accounts_feature.dart' show Account, accountsProvider, pickAccount;
import '../../contacts/contacts_feature.dart' show isAloneProvider;
import '../../currency/currency_feature.dart' show AmountField, currenciesProvider, pickCurrency, pickDay;
import '../../people_ledger/people_ledger_feature.dart' show MoreDetails;
import '../../projects/projects_feature.dart' show ChosenMark, FieldLabel, lastWorkDay;
import '../../transactions/transactions_feature.dart'
    show
        FieldProblem,
        FilterChips,
        FilterChoice,
        PickRow,
        RecordRow,
        baseCurrencyProvider,
        firstEntryDay,
        partError,
        todayOnPhone;
import '../domain/holding.dart';
import '../domain/reckoning.dart';
import 'holding_words.dart';
import 'holdings_list_screen.dart';
import 'holdings_providers.dart';
import 'number_field.dart';
import 'parts.dart';
import 'price_form_screen.dart';
import 'saving.dart';

/// Opens the form for something that is owned. Returns it once it is there. It needs `holdings.create`.
Future<Holding?> addHolding(BuildContext context, {HoldingType type = HoldingType.gold}) =>
    openOwned<Holding>(context, _HoldingForm(type: type));

/// Changes [holding]. It needs its `canUpdate`.
Future<Holding?> changeHolding(BuildContext context, Holding holding) =>
    openOwned<Holding>(context, _HoldingForm(type: holding.type, holding: holding));

/// Writes down something that is owned, or changes it: only the fields of its kind. What it is worth today follows what is
/// typed. Nothing moves in an account. A change sends only what is different.
class _HoldingForm extends ConsumerStatefulWidget {
  const _HoldingForm({required this.type, this.holding});

  final HoldingType type;

  /// Null for a new one.
  final Holding? holding;

  @override
  ConsumerState<_HoldingForm> createState() => _HoldingFormState();
}

class _HoldingFormState extends ConsumerState<_HoldingForm> with WritingState {
  late HoldingType _type = widget.type;
  late final _name = TextEditingController(text: widget.holding?.name);
  late final _grams = TextEditingController(text: widget.holding?.grams);
  late final _rate = TextEditingController(text: widget.holding?.rate);
  late int _karat = widget.holding?.karat ?? 21;
  late String _chosenCurrency = widget.holding?.currency ?? ref.read(baseCurrencyProvider);

  /// Only for something new: later it is an estimate of its own.
  Money? _worth;
  late Money? _paid = widget.holding?.paid;
  late Money? _each = (widget.holding?.payout?.isTyped ?? false) ? widget.holding!.payout!.amount : null;

  /// The amount fields that hold what is no amount.
  final _unreadable = <String>{};
  late String? _since = widget.holding?.since;
  late String? _until = widget.holding?.until;
  late PayoutFrequency? _frequency = widget.holding?.payout?.frequency;
  late ({String id, String name, String? currency, bool? isPrivate})? _account =
      switch (widget.holding?.payout?.account) {
        null => null,
        final account => (id: account.id, name: account.name, currency: null, isPrivate: null),
      };
  late bool _plan = switch (widget.holding?.payout?.status) {
    null => true,
    final status => status != PayoutStatus.notPlanned,
  };

  /// Null while nobody said so: what the type says counts.
  late bool? _forZakat = widget.holding?.isZakatable;
  late bool _private = widget.holding?.isPrivate ?? false;

  /// The amounts of something that exists stay hidden here too, until the person wants to change them.
  late bool _amountsShown = widget.holding == null || !ref.read(balanceHiddenProvider);
  bool _more = false;
  late final Json _before = _now();

  static const _fields = [
    'name', 'grams', 'karat', 'worth', 'purchase_amount', 'purchased_on', 'return_rate', //
    'payout_frequency', 'payout_amount', 'payout_account_id', 'matures_on', 'visibility',
  ];

  /// What is folded away while it is not asked for.
  static const _folded = ['purchased_on', 'visibility'];

  @override
  Map<String, String> get codes => holdingCodes;

  bool get _isNew => widget.holding == null;
  bool get _isGold => _type == HoldingType.gold;
  String get _currency => _isGold ? widget.holding?.currency ?? ref.read(baseCurrencyProvider) : _chosenCurrency;

  @override
  void initState() {
    super.initState();
    _before;
  }

  @override
  void dispose() {
    for (final field in [_name, _grams, _rate]) {
      field.dispose();
    }
    super.dispose();
  }

  bool get _mayHide => widget.holding?.canHide ?? true;

  /// In a workspace of one there is nobody to hide it from, so it is not asked.
  bool get _asksPrivate => _mayHide && (!ref.read(isAloneProvider) || (widget.holding?.isPrivate ?? false));

  /// What pays into a private account is as private as that.
  bool get _isPrivate =>
      _asksPrivate || !_mayHide || !_type.isSavings || _frequency == null ? _private : _account?.isPrivate ?? _private;

  bool get _canPlan => ref.read(canProvider('scheduled.create')) && ref.read(canProvider('transactions.create'));

  /// Something can be planned at all. Without the module the page of the holding says what to do.
  bool get _asksPlan =>
      _type.isSavings &&
      _frequency != null &&
      _canPlan &&
      (_account != null || widget.holding?.payout?.scheduledId != null);

  /// The fields of its type, as they are typed.
  Json _now() => {
    'name': _name.text.trim(),
    if (_isGold) ...{'grams': readGrams(_grams.text), 'karat': _karat},
    'purchase_amount': _paid,
    'purchased_on': _since,
    if (_type.isSavings) ...{
      'return_rate': readReturnRate(_rate.text),
      'payout_frequency': _frequency?.api,
      'payout_amount': _frequency == null ? null : _each,
      'payout_account_id': _frequency == null ? null : _account?.id,
      'matures_on': _until,
    },
    if (_forZakat != null) 'is_zakatable': _forZakat,
    if (_mayHide) 'visibility': _isPrivate ? 'private' : 'workspace',
  };

  Json _body() {
    final now = _now();
    Object? plain(Object? value) => value is Money ? value.toJson() : value;
    if (_isNew) {
      return {
        'type': _type.name,
        for (final MapEntry(:key, :value) in now.entries)
          if (value != null) key: plain(value),
        if (!_isGold && !_type.isSavings) 'worth': _worth!.toJson(),
        if (_asksPlan && _account != null) 'plan_payouts': _plan,
      };
    }
    final different = {
      for (final MapEntry(:key, :value) in now.entries)
        if (value != _before[key]) key: plain(value),
    };
    final payout = widget.holding!.payout;
    final wasPlanned = payout == null || payout.status != PayoutStatus.notPlanned;
    // Also when it could not be planned before, and what was missing for it is typed now.
    final isPossibleNow = _plan && payout?.status != PayoutStatus.planned && different.isNotEmpty;
    return {...different, if (_asksPlan && (_plan != wasPlanned || isPossibleNow)) 'plan_payouts': _plan};
  }

  Map<String, String> _wrong() {
    final strings = context.strings;
    final today = todayOnPhone(ref);
    final isSavings = _type.isSavings;
    String? amount(String field, Money? money, {String? missing}) =>
        moneyProblem(strings, money, isUnreadable: _unreadable.contains(field), missing: missing);
    String? account() {
      final account = _account;
      if (!isSavings || _frequency == null || account == null || account.currency == null) return null;
      if (account.currency != _currency) {
        final label = ref.read(moneyFormatterProvider).currencyLabel(_currency);
        return strings.t('worth.form.account_currency', {'currency': label});
      }
      if (account.isPrivate == _isPrivate) return null;
      return strings.t(_isPrivate ? 'worth.form.account_shared' : 'worth.form.account_private');
    }

    return {
      if (_name.text.trim().isEmpty) 'name': strings.t('worth.form.missing_name'),
      if (_isGold && readGrams(_grams.text) == null)
        'grams': strings.t(_grams.text.trim().isEmpty ? 'worth.form.missing_grams' : 'worth.form.wrong_grams'),
      // It may be worth nothing any more.
      if (_isNew && !_isGold && !isSavings && !(_worth?.amount == 0 && !_unreadable.contains('worth')))
        'worth': ?amount('worth', _worth, missing: strings.t('worth.form.missing_worth')),
      'purchase_amount': ?amount(
        'purchase_amount',
        _paid,
        missing: isSavings ? strings.t('worth.form.missing_put') : null,
      ),
      if (isSavings) ...{
        if (_rate.text.trim().isNotEmpty && readReturnRate(_rate.text) == null)
          'return_rate': strings.t('worth.form.wrong_rate'),
        if (_until == null && _frequency == PayoutFrequency.atEnd)
          'matures_on': strings.t('worth.form.missing_end')
        else if (_until != null && _isNew && _until!.compareTo(today) < 0)
          'matures_on': strings.t('worth.form.end_passed')
        else if (_until != null && _since != null && _until!.compareTo(_since!) <= 0)
          'matures_on': strings.t('worth.form.end_first'),
        if (_frequency != null) 'payout_amount': ?amount('payout_amount', _each),
        'payout_account_id': ?account(),
      },
    };
  }

  @override
  void refuse(Object why, {String at = 'save'}) {
    // Nothing that is wrong may be hidden.
    bool says(String field) => partError(why, field) != null;
    if (_folded.any(says) || (!_type.isSavings && says('purchase_amount'))) _more = true;
    if (says('purchase_amount') || says('payout_amount')) _amountsShown = true;
    super.refuse(why, at: at);
  }

  void _save() {
    final wrong = _wrong();
    if (wrong.isNotEmpty) return refuse(localValidation(wrong));
    final body = _body();
    final holding = widget.holding;
    if (holding != null && body.isEmpty) return closePage(context, holding);
    final changes = ref.read(holdingChangesProvider.notifier);
    send(
      () => holding == null ? changes.create(body, once: once) : changes.save(holding.id, body),
      done: (strings, _) => strings.t(_isNew ? 'worth.form.added' : 'common.saved'),
      then: (saved) => closePage(context, saved),
      lost: _isNew ? 'worth.unsure.left' : null,
    );
  }

  void _choose(HoldingType type) {
    if (type == _type) return;
    change(_fields.toSet(), () {
      final (currency, wasSavings) = (_currency, _type.isSavings);
      _type = type;
      // What was typed in a field that is gone cannot be corrected any more.
      _type.isSavings == wasSavings ? _unreadable.remove('worth') : _unreadable.clear();
      // The same digits mean another amount now: the fields that stay read them again.
      if (_currency != currency) _paid = _each = _worth = null;
    });
  }

  Future<void> _pickCurrency() async {
    final picked = await pickCurrency(context, current: _chosenCurrency);
    if (picked == null || picked.code == _chosenCurrency || !mounted) return;
    change(const {'worth', 'purchase_amount', 'payout_amount', 'payout_account_id'}, () {
      _chosenCurrency = picked.code;
      // The same digits mean another amount now. The fields that are there read them again, and the others lose them.
      _type.isSavings ? _worth = null : _each = null;
      if (_frequency == null) _each = null;
    });
  }

  Future<void> _pickDay(String field, String? current, void Function(String? day) set) async {
    final today = todayOnPhone(ref);
    final isEnd = field == 'matures_on';
    final picked = await pickDay(
      context,
      current: current ?? today,
      first: isEnd && _isNew ? today : firstEntryDay,
      last: isEnd ? lastWorkDay : today,
      today: today,
    );
    if (picked != null && mounted) change({field, 'matures_on'}, () => set(picked));
  }

  Future<void> _pickAccount() async {
    final picked = await pickAccount(context, title: context.t('worth.form.account'), currentId: _account?.id);
    if (picked != null && mounted) _take(picked);
  }

  /// What does not fit is said at once: the choice is in front.
  void _take(Account picked) {
    change(const {'payout_account_id'}, () {
      _account = (id: picked.id, name: picked.name, currency: picked.currency, isPrivate: picked.isPrivate);
    });
    if (_wrong()['payout_account_id'] case final problem?) {
      refuse(localValidation({'payout_account_id': problem}));
    }
  }

  Future<void> _pickFrequency() async {
    final picked = await showAppSheet<({PayoutFrequency? value})>(
      context,
      title: context.t('worth.form.frequency'),
      builder: (context) => AppListCard(
        children: [
          for (final choice in [...PayoutFrequency.values, null])
            AppListRow(
              key: ValueKey('frequency-${choice?.api ?? 'none'}'),
              title: context.t(choice == null ? 'worth.form.pays_nothing' : 'worth.frequencies.${choice.api}'),
              trailing: choice == _frequency ? const ChosenMark() : null,
              onTap: () => Navigator.of(context).pop((value: choice)),
            ),
        ],
      ),
    );
    if (picked == null || !mounted) return;
    change(const {'payout_frequency', 'payout_amount', 'payout_account_id', 'matures_on'}, () {
      _frequency = picked.value;
      if (_frequency == null) _each = null;
    });
  }

  @override
  Widget build(BuildContext context) {
    // The fields learn from it how many decimals a currency has.
    ref
      ..watch(currenciesProvider)
      ..watch(isAloneProvider);
    // Whether the account it pays into is private, for the one that was chosen before.
    if (_account case (:final id, name: _, currency: null, isPrivate: _) when ref.watch(canProvider('accounts.view'))) {
      final now = ref.watch(accountsProvider).value?.find(id);
      if (now != null) _account = (id: id, name: now.name, currency: now.currency, isPrivate: now.isPrivate);
    }
    return LeaveGuard(
      unsaved: _unreadable.isNotEmpty || _worth != null || !mapEquals(_now(), _before) || _isTyped,
      saving: busy != null,
      child: AppPage(
        title: context.t(_isNew ? 'worth.form.new_title' : 'worth.form.edit_title'),
        bottom: saveButton(
          key: const Key('holding-save'),
          label: context.t(_isNew ? 'worth.form.add' : 'common.save'),
          fields: _fields,
          onPressed: _save,
        ),
        // In one piece: a list would forget what is typed in a field that is scrolled away.
        children: [Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: _content(context))],
      ),
    );
  }

  /// Something is in a field that is read as nothing.
  bool get _isTyped =>
      (_isGold && _grams.text.trim() != (widget.holding?.grams ?? '') && readGrams(_grams.text) == null) ||
      (_type.isSavings && _rate.text.trim().isNotEmpty && readReturnRate(_rate.text) == null);

  List<Widget> _content(BuildContext context) {
    final group = HoldingGroup.of(_type);
    final isSavings = _type.isSavings;
    final seesZakat = ref.watch(canProvider('zakat.view'));
    return [
      if (_isNew)
        unsureNew('worth.unsure', lookPermission: 'holdings.view', onLook: () => openHoldings(context), onAgain: _save)
      else
        unsureChange('worth.form.unsure_change'),
      if (_isNew) ...[
        FieldLabel(context.t('worth.form.what')),
        FilterChips(
          label: context.t('worth.form.what'),
          children: [
            for (final choice in HoldingGroup.values)
              FilterChoice(
                key: ValueKey('group-${choice.name}'),
                label: context.t('worth.groups.${choice.name}'),
                selected: choice == group,
                onTap: () => choice == group ? null : _choose(choice.types.first),
              ),
          ],
        ),
        if (group.types.length > 1)
          FilterChips(
            label: context.t('worth.form.which'),
            children: [
              for (final type in group.types)
                FilterChoice(
                  key: ValueKey('type-${type.name}'),
                  label: context.t('worth.types.${type.name}'),
                  selected: type == _type,
                  onTap: () => _choose(type),
                ),
            ],
          ),
        const SectionGap(factor: 0.5),
      ],
      AppTextField(
        key: const Key('holding-name'),
        controller: _name,
        label: context.t('worth.form.name'),
        hint: context.t('worth.form.name_hint.${group.name}'),
        error: partError(error, 'name'),
        maxLength: 150,
        textInputAction: TextInputAction.next,
        onChanged: (_) => change(const {'name'}, () {}),
      ),
      if (_isGold) ...[
        const SectionGap(),
        NumberField(
          key: const Key('holding-grams'),
          controller: _grams,
          label: context.t('worth.form.grams'),
          error: partError(error, 'grams'),
          onChanged: () => change(const {'grams'}, () {}),
        ),
        const SectionGap(),
        FieldLabel(context.t('worth.form.karat')),
        FilterChips(
          label: context.t('worth.form.karat'),
          children: [
            for (final karat in goldKarats)
              FilterChoice(
                key: ValueKey('karat-$karat'),
                label: '$karat',
                selected: karat == _karat,
                onTap: () => change(const {'karat'}, () => _karat = karat),
              ),
          ],
        ),
        FieldProblem(partError(error, 'karat')),
      ],
      if (!_isGold && !isSavings && _isNew) ...[
        const SectionGap(),
        AmountField(
          key: const Key('holding-worth-typed'),
          label: context.t('worth.form.worth'),
          currency: _currency,
          initialAmount: _worth?.amount,
          help: context.t('worth.form.worth_hint'),
          error: partError(error, 'worth'),
          onCurrencyTap: _pickCurrency,
          onUnreadable: (unreadable) => _mark('worth', unreadable),
          onChanged: (amount) => change(const {'worth'}, () => _worth = amount),
        ),
      ],
      if (isSavings) ...[const SectionGap(), ..._savings(context)],
      const SectionGap(),
      _WorthToday(
        type: _type,
        holding: widget.holding,
        karat: _karat,
        grams: readGrams(_grams.text),
        typed: isSavings || widget.holding?.worth.basis == WorthBasis.purchase ? _paid : _worth,
        pays: isSavings ? _pays : null,
      ),
      const SectionGap(factor: 0.5),
      if (!isSavings || seesZakat || _asksPrivate) ...[
        MoreDetails(isOpen: _more, onTap: () => setState(() => _more = !_more)),
        // It stays there while it is folded: an amount is read again when the currency changes.
        Visibility(
          visible: _more,
          maintainState: true,
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.stretch,
            children: [
              if (!isSavings) ...[
                const SizedBox(height: AppSpacing.sm),
                _paidField(context, 'worth.form.paid', help: 'worth.form.if_remembered'),
                const SectionGap(),
                AppListCard(
                  children: [_dayRow(context, 'purchased_on', 'worth.form.day', _since, (day) => _since = day)],
                ),
              ],
              if (seesZakat || _asksPrivate) ...[
                const SizedBox(height: AppSpacing.md),
                AppListCard(
                  children: [
                    if (seesZakat)
                      AppSwitchRow(
                        key: const Key('holding-zakat'),
                        title: context.t('worth.form.zakat'),
                        value: _forZakat ?? (_isGold || isSavings),
                        onChanged: (counts) => setState(() => _forZakat = counts),
                      ),
                    if (_asksPrivate)
                      AppSwitchRow(
                        key: const Key('holding-private'),
                        title: context.t('worth.form.private'),
                        value: _private,
                        onChanged: (hidden) =>
                            change(const {'visibility', 'payout_account_id'}, () => _private = hidden),
                      ),
                  ],
                ),
                FieldProblem(partError(error, 'visibility')),
              ],
            ],
          ),
        ),
      ],
    ];
  }

  void _mark(String field, bool unreadable) => unreadable ? _unreadable.add(field) : _unreadable.remove(field);

  /// What it pays each time, by what is typed or worked out of it.
  ({Money? typed, Money? reckoned}) get _eachTime {
    final (put, rate, frequency) = (_paid, readReturnRate(_rate.text), _frequency);
    return (
      typed: _each,
      reckoned: put == null || rate == null || frequency == null
          ? null
          : payoutOf(put: put, rate: rate, frequency: frequency, first: _since, last: _until),
    );
  }

  String? get _pays => _frequency == null
      ? null
      : HoldingWords.of(context, ref).pays(_frequency!, _eachTime.typed ?? _eachTime.reckoned);

  Widget _paidField(BuildContext context, String label, {String? help}) => _amountsShown
      ? AmountField(
          key: const Key('holding-paid'),
          label: context.t(label),
          currency: _currency,
          initialAmount: _paid?.amount,
          help: help == null ? null : context.t(help),
          error: partError(error, 'purchase_amount'),
          onCurrencyTap: _isNew && _type.isSavings ? _pickCurrency : null,
          onUnreadable: (unreadable) => _mark('purchase_amount', unreadable),
          onChanged: (amount) => change(const {'purchase_amount'}, () => _paid = amount),
        )
      : _hidden(context, 'holding-paid-hidden', label, _paid);

  /// While balances are hidden the amount is not written in a field until somebody wants to change it.
  Widget _hidden(BuildContext context, String key, String label, Money? amount) => AppListCard(
    children: [
      RecordRow(
        key: Key(key),
        title: context.t(label),
        lines: [Text(context.t('transactions.amount_show'), style: AppText.caption)],
        amount: amount == null ? null : MoneyText(amount, sign: MoneySign.none),
        onTap: () => setState(() => _amountsShown = true),
      ),
    ],
  );

  Widget _dayRow(BuildContext context, String field, String label, String? day, void Function(String? day) set) =>
      PickRow(
        key: ValueKey('holding-$field'),
        title: context.t(label),
        value: day == null ? null : formatIsoDay(context.strings, day),
        none: context.t('worth.form.no_day'),
        clearLabel: context.t('worth.form.clear'),
        error: partError(error, field),
        onPick: () => _pickDay(field, day, set),
        onClear: () => change({field, 'matures_on'}, () => set(null)),
      );

  /// What was put in, for how long, and what it pays.
  List<Widget> _savings(BuildContext context) {
    final reckoned = _eachTime.reckoned;
    return [
      _paidField(context, 'worth.form.put', help: _isNew ? null : 'worth.form.currency_stays'),
      const SectionGap(),
      AppListCard(
        children: [
          _dayRow(context, 'purchased_on', 'worth.form.started', _since, (day) => _since = day),
          _dayRow(context, 'matures_on', 'worth.form.ends', _until, (day) => _until = day),
        ],
      ),
      const SectionGap(),
      NumberField(
        key: const Key('holding-rate'),
        controller: _rate,
        label: context.t('worth.form.rate'),
        help: context.t('worth.form.rate_hint'),
        error: partError(error, 'return_rate'),
        onChanged: () => change(const {'return_rate'}, () {}),
      ),
      const SectionGap(),
      AppListCard(
        children: [
          PickRow(
            key: const Key('holding-frequency'),
            title: context.t('worth.form.frequency'),
            value: _frequency == null ? null : context.t('worth.frequencies.${_frequency!.api}'),
            none: context.t('worth.form.pays_nothing'),
            error: partError(error, 'payout_frequency'),
            onPick: _pickFrequency,
          ),
          if (_frequency != null && ref.watch(canProvider('accounts.view')))
            PickRow(
              key: const Key('holding-account'),
              title: context.t('worth.form.account'),
              value: _account?.name,
              none: context.t('worth.form.no_account'),
              clearLabel: context.t('worth.form.clear'),
              error: partError(error, 'payout_account_id'),
              onPick: _pickAccount,
              onClear: () => change(const {'payout_account_id'}, () => _account = null),
            ),
          if (_asksPlan)
            AppSwitchRow(
              key: const Key('holding-plan'),
              title: context.t('worth.form.plan'),
              caption: context.t('worth.form.plan_hint'),
              value: _plan,
              onChanged: (plan) => setState(() => _plan = plan),
            ),
        ],
      ),
      if (_frequency != null) ...[
        const SectionGap(),
        if (_amountsShown || _each == null)
          AmountField(
            key: const Key('holding-each'),
            label: context.t('worth.form.each'),
            currency: _currency,
            initialAmount: _each?.amount,
            help: reckoned == null
                ? context.t('worth.form.each_hint')
                : context.t('worth.form.each_worked', {'amount': ref.watch(moneyFormatterProvider).format(reckoned)}),
            error: partError(error, 'payout_amount'),
            onUnreadable: (unreadable) => _mark('payout_amount', unreadable),
            onChanged: (amount) => change(const {'payout_amount'}, () => _each = amount),
          )
        else
          _hidden(context, 'holding-each-hidden', 'worth.form.each', _each),
      ],
    ];
  }
}

/// What it is worth today by what is typed, and why.
class _WorthToday extends ConsumerWidget {
  const _WorthToday({
    required this.type,
    required this.holding,
    required this.karat,
    required this.grams,
    required this.typed,
    required this.pays,
  });

  final HoldingType type;
  final Holding? holding;
  final int karat;
  final String? grams;
  final Money? typed;
  final String? pays;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final words = HoldingWords.of(context, ref);
    final isGold = type == HoldingType.gold;
    final prices = isGold ? ref.watch(metalPricesProvider) : null;
    final price = priceOf(prices?.value, Metal.gold, karat);
    final perGram = price?.perGram;
    final known = holding?.worth;
    final worth = isGold
        ? (grams == null || perGram == null ? null : goldWorth(grams!, perGram))
        : known == null || known.basis == WorthBasis.purchase
        ? typed
        : known.amount;
    final String? why;
    if (isGold) {
      why = perGram == null
          ? (prices!.hasValue
                ? context.t('worth.price.unknown_gold')
                : prices.hasError
                ? failureMessage(context.strings, prices.error!)
                : context.t('common.loading'))
          : grams == null
          ? context.t('worth.form.type_weight')
          : words.reckoned(grams!, karat, perGram, price!.day);
    } else if (known != null) {
      why = words.basis(type, known);
    } else {
      why = context.t(switch ((worth == null, type.isSavings)) {
        (true, true) => 'worth.form.type_put',
        (true, false) => 'worth.form.type_worth',
        (false, true) => 'worth.form.as_put',
        (false, false) => 'worth.form.as_estimated',
      });
    }
    return AppCard(
      key: const Key('worth-today'),
      child: Semantics(
        liveRegion: true,
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            Text(context.t('worth.form.today'), style: AppText.caption),
            if (worth != null) MoneyText(worth, style: AppText.pageTitle),
            Text(why, style: AppText.body.copyWith(color: AppColors.muted)),
            if (pays != null) Text(pays!, key: const Key('worth-pays'), style: AppText.body),
            if (isGold && perGram != null) ...[
              const SizedBox(height: AppSpacing.sm),
              Text(context.t(price!.isOwn ? 'worth.price.is_own' : 'worth.price.is_world'), style: AppText.caption),
            ],
            if (isGold && ref.watch(canProvider('holdings.manage')))
              AppButton(
                key: const Key('form-type-price'),
                label: context.t('worth.price.type'),
                kind: AppButtonKind.text,
                expand: false,
                onPressed: () => typeMetalPrice(context, karat: karat),
              ),
            if (!isGold && known?.basis == WorthBasis.estimate) ...[
              const SizedBox(height: AppSpacing.sm),
              Text(context.t('worth.form.estimate_apart'), style: AppText.caption),
            ],
          ],
        ),
      ),
    );
  }
}
