import 'dart:async';

import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';

import '../../../app/app_strings.dart';
import '../../../core/api/api_failure.dart';
import '../../../core/api/json.dart';
import '../../../core/money/money_formatter.dart';
import '../../../core/session/session_providers.dart';
import '../../../core/widgets/widgets.dart';
import '../../accounts/accounts_feature.dart' show accountsLoaderProvider, accountsProvider;
import '../../contacts/contacts_feature.dart' show ContactSummary, pickContact;
import '../../currency/currency_feature.dart' show AmountField, currenciesProvider, pickCurrency, pickDay;
import '../../projects/projects_feature.dart' show isolate, workOwnerProvider;
import '../../transactions/transactions_feature.dart'
    show
        LoadError,
        OnceKey,
        OwnerGuard,
        PickRow,
        Segments,
        UnsureNotice,
        lastAccountProvider,
        maxEntryAmount,
        mayBeRecorded,
        partError,
        todayOnPhone;
import '../domain/people.dart';
import 'money_from.dart';
import 'parts.dart';
import 'people_providers.dart';
import 'people_screen.dart';
import 'words.dart';

/// Opens the form for money that was lent or borrowed. With [person] it is about them. It needs `people_ledger.create`,
/// `dues.create` and `contacts.view`. Returns the loan once it is recorded, or null.
Future<Loan?> lendMoney(BuildContext context, {ContactSummary? person, LoanDirection direction = LoanDirection.lent}) =>
    Navigator.of(context).push(
      MaterialPageRoute<Loan>(
        builder: (_) => OwnerGuard(
          child: LendScreen(person: person, direction: direction),
        ),
      ),
    );

/// Money lent or borrowed: with whom, how much, and the account it moved in. An old loan moves nothing, so it has none.
/// What will happen stands under it and follows what is typed.
class LendScreen extends ConsumerStatefulWidget {
  const LendScreen({super.key, this.person, this.direction = LoanDirection.lent});

  final ContactSummary? person;
  final LoanDirection direction;

  @override
  ConsumerState<LendScreen> createState() => _LendScreenState();
}

class _LendScreenState extends ConsumerState<LendScreen> with MoneyFrom {
  late LoanDirection _direction = widget.direction;
  late ContactSummary? _person = widget.person;
  Money? _amount;
  bool _touched = false;

  /// Only written down: no balance changes.
  late bool _isOld = !_canRecord;

  /// Of an old loan. The others are in the currency of their account.
  late String _oldCurrency = base;
  String? _dueOn;
  final _note = TextEditingController();
  final _once = OnceKey();
  ({ApiFailure failure, bool isStuck})? _unsure;
  bool _more = false;
  bool _busy = false;
  Object? _error;

  static const _firstDueDay = '1900-01-01';
  static const _lastDueDay = '2200-12-31';
  static const _fields = ['contact_id', 'amount', 'account_id', 'occurred_on', 'due_on', 'notes', 'fx_typed'];

  /// Whoever may not record in an account can still write down who owes what.
  bool get _canRecord => ref.read(canProvider('transactions.create')) && ref.read(canProvider('accounts.view'));
  String get _currency => _isOld ? _oldCurrency : account?.currency ?? base;
  bool get _isLent => _direction == LoanDirection.lent;

  @override
  void initState() {
    super.initState();
    if (_canRecord) chooseAccount();
  }

  @override
  void dispose() {
    _note.dispose();
    super.dispose();
  }

  /// Something of [field] is changed: what was wrong there is said no more.
  void _change(String? field, void Function() change) => setState(() {
    change();
    _touched = true;
    if (field != null) fromChanged({field});
  });

  @override
  void fromChanged(Set<String> fields) => _error = withoutFields(_error, fields);

  void _show(Object error) {
    setState(() {
      _error = error;
      // Nothing that is wrong may be folded away.
      if (partError(error, 'notes') != null) _more = true;
    });
    if (error is ValidationFailure) scrollToTop(context);
  }

  /// What the API refused, at the field it is about.
  ApiFailure _atField(ApiFailure failure) => switch (failure.code) {
    'exchange_rate_missing' => localValidation({'fx_typed': context.t('transactions.rate_needed')}),
    'amount_out_of_range' => localValidation({'amount': context.t('amount.too_large')}),
    _ => failure,
  };

  /// Somebody looked, and it is not there: it is recorded as something new.
  void _saveAsNew() {
    _once.forget();
    unawaited(_save());
  }

  Future<void> _save() async {
    if (_busy) return;
    final (person, amount) = (_person, _amount);
    final missing = {
      if (person == null) 'contact_id': context.t('people.form.missing.contact'),
      'amount': ?switch (amount?.amount) {
        null => context.t('validation.required'),
        <= 0 => context.t('dues.amount_positive'),
        > maxEntryAmount => context.t('amount.too_large'),
        _ => null,
      },
      if (!_isOld) ...fromMissing(context),
    };
    if (missing.isNotEmpty) return _show(localValidation(missing));

    final note = _note.text.trim();
    final Json body = {
      'direction': _direction.name,
      'contact_id': person!.id,
      'amount': amount!.toJson(),
      'due_on': ?_dueOn,
      if (note.isNotEmpty) 'notes': note,
      if (!_isOld) ...fromBody,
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
    final last = ref.read(lastAccountProvider);
    final usedAccount = _isOld ? null : account!.id;
    try {
      final loan = await ref.read(loansChangesProvider.notifier).create(body, once: _once);
      if (!isHere()) return;
      if (usedAccount != null) last.remember(usedAccount);
      messages.say(
        messages.strings.t('people.lend.done.${loan.direction.name}', {'name': isolate(loan.due.contact.name)}),
      );
      if (mounted) closePage(context, loan);
    } on ApiFailure catch (failure) {
      if (!mounted || !isPageOpen(context)) {
        if (isHere() && failure is! UnauthenticatedFailure) messages.say(leftLoanMessage(messages.strings, failure));
        return;
      }
      setState(() {
        _busy = false;
        // Said until it is known: what an earlier try recorded is there, whatever became of this one.
        if (mayBeRecorded(failure)) {
          _unsure = (failure: failure, isStuck: _once.isStuck(failure, ref.read(clockProvider)()));
        }
        if (failure.code == 'exchange_rate_missing') rateIsMissing();
      });
      if (mayBeRecorded(failure)) return scrollToTop(context);
      // Somebody put the account away meanwhile.
      if (partError(failure, 'account_id') != null) ref.read(accountsLoaderProvider.notifier).balancesChanged();
      _show(_atField(failure));
    }
  }

  Future<void> _pickPerson() async {
    final picked = await pickContact(context, current: _person, moneyIn: !_isLent);
    if (picked?.contact case final contact? when mounted) _change('contact_id', () => _person = contact);
  }

  Future<void> _pickCurrency() async {
    final picked = await pickCurrency(context, current: _oldCurrency);
    if (picked != null && mounted) _change('amount', () => _oldCurrency = picked.code);
  }

  Future<void> _pickDueDay() async {
    final today = todayOnPhone(ref);
    final picked = await pickDay(
      context,
      current: _dueOn ?? today,
      first: _firstDueDay,
      last: _lastDueDay,
      today: today,
    );
    if (picked != null && mounted) _change('due_on', () => _dueOn = picked);
  }

  @override
  Widget build(BuildContext context) {
    // The field learns from it how many decimals a currency has.
    ref.watch(currenciesProvider);
    ref.listen(accountsProvider, (_, _) {
      if (_canRecord) setState(chooseAccount);
    });
    final title = context.t('people.lend.title');
    if (!ref.watch(mayLendProvider)) {
      return AppPage(
        title: title,
        children: [LoadError(const ForbiddenFailure(code: 'forbidden'), onRetry: () {})],
      );
    }
    final error = _error;
    final atField =
        error is ValidationFailure && error.fields.keys.any((key) => _fields.contains(key.split('.').first));
    return LeaveGuard(
      unsaved: _touched || fromTouched,
      saving: _busy,
      child: AppPage(
        title: title,
        bottom: Column(
          mainAxisSize: MainAxisSize.min,
          crossAxisAlignment: CrossAxisAlignment.stretch,
          children: [
            ErrorLine(
              error == null
                  ? null
                  : atField
                  ? context.t('error.validation')
                  : peopleFailureMessage(context.strings, error),
            ),
            AppButton(
              key: const Key('loan-save'),
              label: context.t('people.lend.save'),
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
    final way = _direction.name;
    return [
      if (_unsure case (:final failure, :final isStuck)) ...[
        UnsureNotice(
          failure,
          isStuck: isStuck,
          message: context.t(unsureKey('people.lend.unsure', failure, isStuck: isStuck)),
          lookLabel: context.t('people.lend.unsure.look'),
          lookPermission: 'people_ledger.view',
          onLook: () => openPeople(context),
          againLabel: context.t('people.lend.unsure.again'),
          onAgain: _busy ? null : _saveAsNew,
        ),
        const SectionGap(),
      ],
      Semantics(
        label: context.t('people.lend.way'),
        container: true,
        explicitChildNodes: true,
        child: Segments<LoanDirection>(
          choices: {
            for (final direction in LoanDirection.values)
              direction: (key: 'way-${direction.name}', label: context.t('people.lend.ways.${direction.name}')),
          },
          selected: _direction,
          onChanged: (direction) => _change(null, () => _direction = direction),
        ),
      ),
      const SectionGap(),
      AmountField(
        key: const Key('loan-amount'),
        label: context.t('people.lend.amount'),
        currency: _currency,
        error: partError(_error, 'amount'),
        onCurrencyTap: _isOld ? _pickCurrency : null,
        onChanged: (amount) => _change('amount', () => _amount = amount),
      ),
      const SectionGap(),
      AppListCard(
        children: [
          PickRow(
            key: const Key('loan-person'),
            leading: _person == null ? null : InitialsAvatar(name: _person!.name),
            title: context.t('people.lend.who.$way'),
            value: _person?.name,
            none: context.t('dues.contact_pick'),
            error: partError(_error, 'contact_id'),
            onPick: _pickPerson,
          ),
          if (!_isOld) accountRow(context, label: context.t('people.lend.account.$way'), error: _error),
          if (_canRecord)
            AppSwitchRow(
              key: const Key('loan-old'),
              title: context.t('people.lend.old'),
              caption: context.t('people.lend.old_hint'),
              value: _isOld,
              onChanged: (isOld) => _change('account_id', () {
                _isOld = isOld;
                if (isOld && account != null) _oldCurrency = account!.currency;
              }),
            ),
          if (!_isOld) dayRow(context, error: _error),
          PickRow(
            key: const Key('loan-due'),
            title: context.t('people.lend.due'),
            value: _dueOn == null ? null : formatIsoDay(context.strings, _dueOn!),
            none: context.t('dues.day_none'),
            error: partError(_error, 'due_on'),
            clearLabel: context.t('dues.day_clear'),
            onClear: () => _change('due_on', () => _dueOn = null),
            onPick: _pickDueDay,
          ),
        ],
      ),
      if (!_canRecord)
        Padding(
          padding: const EdgeInsetsDirectional.only(top: AppSpacing.sm, start: AppSpacing.xs),
          child: Text(context.t('people.lend.only_old'), key: const Key('only-old'), style: AppText.caption),
        ),
      if (!_isOld && (account?.isPrivate ?? false)) const OthersSeeNotice(),
      if (!_isOld) ratePart(context, error: _error),
      const SizedBox(height: AppSpacing.sm),
      MoreDetails(key: const Key('loan-more'), isOpen: _more, onTap: () => setState(() => _more = !_more)),
      if (_more)
        AppTextField(
          key: const Key('loan-note'),
          label: context.t('people.lend.note'),
          controller: _note,
          maxLength: 2000,
          error: partError(_error, 'notes'),
          onChanged: (_) => _change('notes', () {}),
        ),
      const SectionGap(),
      AppCard(
        key: const Key('happens'),
        child: Semantics(
          liveRegion: true,
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.stretch,
            spacing: AppSpacing.sm,
            children: [
              Text(context.t('people.lend.happens.title'), style: AppText.sectionTitle),
              for (final line in _happens(context)) Text(line, style: AppText.body),
            ],
          ),
        ),
      ),
    ];
  }

  /// What follows from what is typed so far.
  List<String> _happens(BuildContext context) {
    final words = 'people.lend.happens.${_direction.name}';
    final amount = (_amount?.amount ?? 0) > 0 ? _amount : null;
    final text = amount == null ? null : ref.watch(moneyFormatterProvider).format(amount);
    final person = _person;
    return [
      if (_isOld)
        context.t('people.lend.happens.old')
      else if (text == null)
        context.t('people.lend.happens.start')
      else if (account != null)
        context.t('$words.account', {'account': isolate(account!.name), 'amount': text}),
      if (text != null)
        context.t(person == null ? '$words.owed_unnamed' : '$words.owed', {
          if (person != null) 'name': isolate(person.name),
          'amount': text,
        }),
      context.t('$words.apart'),
    ];
  }
}
