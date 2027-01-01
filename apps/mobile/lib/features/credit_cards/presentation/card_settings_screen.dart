import 'dart:async';

import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';

import '../../../app/app_strings.dart';
import '../../../core/api/api_failure.dart';
import '../../../core/widgets/widgets.dart';
import '../../currency/currency_feature.dart' show AmountField, currenciesProvider;
import '../../projects/projects_feature.dart' show ChosenMark, Loaded, WorkTried, workOwnerProvider;
import '../../scheduled/scheduled_feature.dart' show NumberField, PartLabel, PercentField;
import '../../transactions/transactions_feature.dart'
    show Loading, OfflineNotice, OwnerGuard, PickRow, Segments, maxEntryAmount, mayBeRecorded, partError;
import '../data/credit_cards_api.dart';
import '../domain/card.dart';
import '../domain/settings_draft.dart';
import 'cards_providers.dart';
import 'parts.dart';

/// Opens the form for what the bank agreed on about the card [id]. It needs `can.update` of a card that is not archived.
Future<void> changeCardSettings(BuildContext context, String id) =>
    Navigator.of(context).push(MaterialPageRoute<void>(builder: (_) => OwnerGuard(child: _SettingsPage(id))));

/// Asks for the card first: saving replaces everything, so the form never starts with an old answer.
class _SettingsPage extends ConsumerStatefulWidget {
  const _SettingsPage(this.id);

  final String id;

  @override
  ConsumerState<_SettingsPage> createState() => _SettingsPageState();
}

class _SettingsPageState extends ConsumerState<_SettingsPage> {
  /// What the form opened with. What is typed stays while the card loads again.
  CreditCard? _card;

  @override
  void initState() {
    super.initState();
    // What the page of an archived card may have asked for before.
    unawaited(Future.microtask(() => mounted ? ref.invalidate(cardLoaderProvider(widget.id)) : null));
  }

  @override
  Widget build(BuildContext context) {
    final loaded = ref.watch(cardProvider(widget.id));
    final now = loaded.value;
    _card ??= now == null || now.stale || !now.value.takesSettings ? null : now.value;
    if (_card case final card?) return _SettingsForm(card);
    void retry() => ref.invalidate(cardLoaderProvider(widget.id));
    return AppPage(
      title: context.t('cards.settings.title'),
      children: [
        if (loaded.error is NotFoundFailure)
          EmptyState(message: context.t('cards.gone'))
        else
          Loading<Loaded<CreditCard>>(
            value: loaded,
            onRetry: retry,
            builder: (context, now) => now.stale
                ? OfflineNotice(onRetry: retry)
                : NoticeCard(message: context.t(now.value.isArchived ? 'cards.archived' : 'cards.no_change')),
          ),
      ],
    );
  }
}

class _SettingsForm extends ConsumerStatefulWidget {
  const _SettingsForm(this.card);

  final CreditCard card;

  @override
  ConsumerState<_SettingsForm> createState() => _SettingsFormState();
}

class _SettingsFormState extends ConsumerState<_SettingsForm> {
  CreditCard get _card => widget.card;

  late final _draft = SettingsDraft(_card.currency, _card.settings);
  late final _statementDay = TextEditingController(text: '${_draft.statementDay ?? ''}');
  late final _dueDay = TextEditingController(text: '${_draft.dueDay ?? ''}');
  late final _least = TextEditingController(text: _draft.least);
  late final _interest = TextEditingController(text: _draft.interest);
  late final _cashFee = TextEditingController(text: _draft.cashFee);
  late final _rewardRate = TextEditingController(text: _draft.rewardRate);

  /// Optional amounts with something in them that is none.
  final _unreadable = <String>{};
  bool _touched = false;
  bool _busy = false;

  /// Nobody knows whether a try was saved. It is said until it is known, whatever became of a later one.
  bool _unsure = false;
  Object? _error;

  /// In the order they stand on the screen.
  static const _fields = [
    'limit',
    'statement_day',
    'due_day',
    'min_payment_percent',
    'monthly_interest_rate',
    'late_fee',
    'annual_fee',
    'annual_fee_month',
    'cash_advance_fee_percent',
    'reward_type',
    'reward_rate',
  ];
  final _places = {for (final name in _fields) name: GlobalKey()};

  @override
  void dispose() {
    for (final controller in [_statementDay, _dueDay, _least, _interest, _cashFee, _rewardRate]) {
      controller.dispose();
    }
    super.dispose();
  }

  void _change(Set<String> fields, VoidCallback change) => setState(() {
    change();
    _touched = true;
    _error = withoutFields(_error, fields);
  });

  Map<String, String> _problems() {
    String? day(int? day) => day != null && day >= 1 && day <= 31 ? null : context.t('cards.settings.missing.day');
    String? cost(String name, Money? amount) => _unreadable.contains(name)
        ? context.t('amount.number')
        : (amount?.amount ?? 0) > maxEntryAmount
        ? context.t('amount.too_large')
        : null;
    String? percent(CardPercent field, String text) => field.read(text) != null
        ? null
        : context.t(field == CardPercent.least ? 'cards.settings.missing.least' : 'cards.settings.missing.percent', {
            'count': field.decimals,
          });
    return {
      'limit': ?amountProblem(context.strings, _draft.limit),
      'statement_day': ?day(_draft.statementDay),
      'due_day': ?day(_draft.dueDay),
      'min_payment_percent': ?percent(CardPercent.least, _draft.least),
      'monthly_interest_rate': ?percent(CardPercent.interest, _draft.interest),
      'late_fee': ?cost('late_fee', _draft.lateFee),
      'annual_fee': ?cost('annual_fee', _draft.annualFee),
      if (_draft.hasAnnualFee && _draft.annualMonth == null)
        'annual_fee_month': context.t('cards.settings.missing.month'),
      'cash_advance_fee_percent': ?percent(CardPercent.cashFee, _draft.cashFee),
      if (_draft.reward != RewardType.none) 'reward_rate': ?percent(CardPercent.rewardRate, _draft.rewardRate),
    };
  }

  void _show(Object error) {
    setState(() => _error = error);
    if (error is! ValidationFailure) return;
    // The first field with a message may be out of sight.
    WidgetsBinding.instance.addPostFrameCallback((_) {
      if (!mounted) return;
      final name = _fields.where((name) => partError(_error, name) != null).firstOrNull;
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
  }

  Future<void> _save() async {
    if (_busy) return;
    final problems = _problems();
    if (problems.isNotEmpty) return _show(localValidation(problems));
    setState(() {
      _busy = true;
      _error = null;
    });
    // The answer may come after the user left the form or the workspace.
    final messages = LateMessages(context);
    final container = ProviderScope.containerOf(context, listen: false);
    final owner = container.read(workOwnerProvider);
    bool isHere() => container.read(workOwnerProvider) == owner;
    final changes = ref.read(cardChangesProvider.notifier);
    final api = ref.read(creditCardsApiProvider);
    void done() {
      if (!isHere()) return;
      messages.say(messages.strings.t('cards.settings.done'));
      if (mounted) closePage<void>(context);
    }

    try {
      await changes.save(_card.id, _draft.toJson());
      done();
    } on ApiFailure catch (failure) {
      if (!isHere() || failure is UnauthenticatedFailure) return;
      if (mayBeRecorded(failure) && await _isThere(api)) return done();
      if (!isHere()) return;
      if (!mounted || !isPageOpen(context)) {
        return messages.say(leftCardMessage(messages.strings, failure, tried: WorkTried.save));
      }
      setState(() {
        _busy = false;
        _unsure = _unsure || mayBeRecorded(failure);
      });
      _show(failure);
    }
  }

  /// Looks whether what was sent is saved, after an answer that did not come.
  Future<bool> _isThere(CreditCardsApi api) async {
    try {
      return _draft.isSavedAs((await api.card(_card.id)).settings);
    } on ApiFailure {
      return false;
    }
  }

  Future<void> _pickMonth() async {
    final picked = await showAppSheet<int>(
      context,
      title: context.t('cards.settings.annual_month'),
      builder: (context) => OwnerGuard(
        isSheet: true,
        child: AppListCard(
          children: [
            for (var month = 1; month <= 12; month++)
              AppListRow(
                key: ValueKey('month-$month'),
                title: context.t('month.$month'),
                trailing: month == _draft.annualMonth ? const ChosenMark() : null,
                onTap: () => Navigator.of(context).pop(month),
              ),
          ],
        ),
      ),
    );
    if (picked != null && mounted) _change(const {'annual_fee_month'}, () => _draft.annualMonth = picked);
  }

  @override
  Widget build(BuildContext context) {
    // The fields learn from it how many decimals a currency has.
    ref.watch(currenciesProvider);
    final error = _error;
    final isLost = error is ApiFailure && mayBeRecorded(error);
    return LeaveGuard(
      unsaved: _touched,
      saving: _busy,
      child: AppPage(
        title: context.t('cards.settings.title'),
        bottom: Column(
          mainAxisSize: MainAxisSize.min,
          crossAxisAlignment: CrossAxisAlignment.stretch,
          children: [
            if (_unsure && !isLost)
              Padding(
                padding: const EdgeInsetsDirectional.only(bottom: AppSpacing.sm),
                child: Text(
                  context.t('projects.unsure.change'),
                  key: const Key('settings-unsure'),
                  style: AppText.body.copyWith(color: AppColors.attention),
                ),
              ),
            CardError(error, fields: _fields, tried: WorkTried.save),
            AppButton(
              key: const Key('settings-save'),
              label: context.t('common.save'),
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

  Widget _at(String name, Widget child) => Padding(
    key: _places[name],
    padding: const EdgeInsetsDirectional.only(bottom: AppSpacing.lg),
    child: child,
  );

  Widget _percent(String name, TextEditingController text, String label, String? hint, ValueChanged<String> set) => _at(
    name,
    PercentField(
      key: ValueKey('settings-$name'),
      controller: text,
      label: context.t(label),
      help: hint == null ? null : context.t(hint),
      error: partError(_error, name),
      onChanged: (text) => _change({name}, () => set(text)),
    ),
  );

  Widget _day(String name, TextEditingController text, String label, String hint, ValueChanged<int?> set) => _at(
    name,
    NumberField(
      key: ValueKey('settings-$name'),
      controller: text,
      label: context.t(label),
      help: context.t(hint),
      digits: 2,
      error: partError(_error, name),
      onChanged: (day) => _change({name}, () => set(day)),
    ),
  );

  Widget _amount(String name, String label, Money? initial, ValueChanged<Money?> set, {bool isCost = true}) => _at(
    name,
    AmountField(
      key: ValueKey('settings-$name'),
      label: context.t(label),
      currency: _card.currency,
      initialAmount: initial?.amount,
      error: partError(_error, name),
      onUnreadable: isCost ? (isUnreadable) => isUnreadable ? _unreadable.add(name) : _unreadable.remove(name) : null,
      onChanged: (amount) => _change({name}, () => set(amount)),
    ),
  );

  List<Widget> _content(BuildContext context) {
    final reward = _draft.reward;
    return [
      Text(_card.name, style: AppText.body.copyWith(color: AppColors.muted)),
      const SectionGap(),
      if (_card.settings == null)
        Text(context.t('cards.settings.first'), style: AppText.body.copyWith(color: AppColors.muted))
      else
        NoticeCard(key: const Key('settings-from-now'), message: context.t('cards.settings.from_now')),
      const SectionGap(),
      SectionTitle(title: context.t('cards.settings.agreed')),
      const SizedBox(height: AppSpacing.sm),
      _amount('limit', 'cards.settings.limit', _draft.limit, (limit) => _draft.limit = limit, isCost: false),
      _day(
        'statement_day',
        _statementDay,
        'cards.settings.statement_day',
        'cards.settings.day_hint',
        (day) => _draft.statementDay = day,
      ),
      _day('due_day', _dueDay, 'cards.settings.due_day', 'cards.settings.due_hint', (day) => _draft.dueDay = day),
      _percent(
        'min_payment_percent',
        _least,
        'cards.settings.least',
        'cards.settings.least_hint',
        (text) => _draft.least = text,
      ),
      const SectionGap(),
      SectionTitle(title: context.t('cards.settings.costs')),
      Text(context.t('cards.settings.costs_text'), style: AppText.caption),
      const SizedBox(height: AppSpacing.sm),
      _percent(
        'monthly_interest_rate',
        _interest,
        'cards.settings.interest',
        'cards.settings.interest_hint',
        (text) => _draft.interest = text,
      ),
      _amount('late_fee', 'cards.settings.late_fee', _draft.lateFee, (fee) => _draft.lateFee = fee),
      _amount('annual_fee', 'cards.settings.annual_fee', _draft.annualFee, (fee) => _draft.annualFee = fee),
      if (_draft.hasAnnualFee)
        _at(
          'annual_fee_month',
          AppListCard(
            children: [
              PickRow(
                key: const Key('settings-annual_fee_month'),
                title: context.t('cards.settings.annual_month'),
                value: _draft.annualMonth == null ? null : context.t('month.${_draft.annualMonth}'),
                none: context.t('cards.settings.choose_month'),
                error: partError(_error, 'annual_fee_month'),
                onPick: _pickMonth,
              ),
            ],
          ),
        ),
      _percent(
        'cash_advance_fee_percent',
        _cashFee,
        'cards.settings.cash_fee',
        'cards.settings.cash_hint',
        (text) => _draft.cashFee = text,
      ),
      const SectionGap(),
      SectionTitle(title: context.t('cards.settings.back')),
      const SizedBox(height: AppSpacing.sm),
      _at(
        'reward_type',
        Column(
          crossAxisAlignment: CrossAxisAlignment.stretch,
          children: [
            PartLabel(context.t('cards.settings.reward')),
            Segments<RewardType>(
              selected: reward,
              choices: {
                for (final type in RewardType.values)
                  type: (key: 'reward-${type.name}', label: context.t('cards.settings.rewards.${type.name}')),
              },
              onChanged: (type) => _change(const {'reward_type', 'reward_rate'}, () => _draft.reward = type),
            ),
          ],
        ),
      ),
      if (reward != RewardType.none)
        _percent(
          'reward_rate',
          _rewardRate,
          'cards.settings.rate.${reward.name}',
          'cards.settings.rate_hint.${reward.name}',
          (text) => _draft.rewardRate = text,
        ),
    ];
  }
}
