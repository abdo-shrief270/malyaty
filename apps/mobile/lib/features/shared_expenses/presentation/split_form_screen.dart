import 'dart:async';

import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';

import '../../../app/app_strings.dart';
import '../../../core/api/api_failure.dart';
import '../../../core/api/json.dart';
import '../../../core/money/money_formatter.dart';
import '../../../core/privacy/balance_visibility.dart';
import '../../../core/session/session_providers.dart';
import '../../../core/widgets/widgets.dart';
import '../../accounts/accounts_feature.dart' show accountsLoaderProvider, accountsProvider;
import '../../categories/categories_feature.dart' show CategoryIcon, CategoryKind, pickCategory;
import '../../contacts/contacts_feature.dart' show pickContact;
import '../../currency/currency_feature.dart' show AmountField, currenciesProvider;
import '../../people_ledger/people_ledger_feature.dart'
    show ErrorLine, FactRow, MoneyFrom, OthersSeeNotice, maySplitCostProvider, scrollToTop, unsureKey;
import '../../projects/projects_feature.dart' show isolate, workOwnerProvider;
import '../../transactions/transactions_feature.dart'
    show
        LoadError,
        OnceKey,
        OwnerGuard,
        PickRow,
        Transaction,
        UnsureNotice,
        isLost,
        lastAccountProvider,
        maxEntryAmount,
        mayBeRecorded,
        partError;
import '../data/splits_api.dart';
import '../domain/shared_expense.dart';
import '../domain/split_shares.dart';
import 'parts.dart';
import 'people_part.dart';
import 'split_screen.dart';
import 'splits_providers.dart';
import 'splits_screen.dart';

/// Opens the form for a cost that is paid now and shared, and then what came of it. It needs `shared_expenses.create`,
/// `dues.create`, `contacts.view`, `transactions.create` and `accounts.view`.
Future<void> splitCost(BuildContext context) => _split(context, const SplitFormScreen());

/// The same for the expense [entry], which is recorded already: nothing of it changes. It needs `shared_expenses.create`,
/// `dues.create` and `contacts.view`.
Future<void> splitEntry(BuildContext context, Transaction entry) => _split(context, SplitFormScreen(entry: entry));

Future<void> _split(BuildContext context, Widget form) async {
  final sees = ProviderScope.containerOf(context, listen: false).read(seesSplitsProvider);
  final split = await Navigator.of(context)
      .push(MaterialPageRoute<SharedExpense>(builder: (_) => OwnerGuard(child: form)));
  if (split != null && sees && context.mounted) await openSplit(context, split.id);
}

/// Opens the form that changes who pays what of [split].
Future<void> changeSplit(BuildContext context, SharedExpense split) =>
    Navigator.of(context)
        .push(MaterialPageRoute<SharedExpense>(builder: (_) => OwnerGuard(child: _ChangeSplit(split.id))));

/// Reads the split before its form opens: what is saved are all who share it, so somebody who was added meanwhile would
/// be taken out.
class _ChangeSplit extends ConsumerStatefulWidget {
  const _ChangeSplit(this.id);

  final String id;

  @override
  ConsumerState<_ChangeSplit> createState() => _ChangeSplitState();
}

class _ChangeSplitState extends ConsumerState<_ChangeSplit> {
  SharedExpense? _split;
  ApiFailure? _failure;

  @override
  void initState() {
    super.initState();
    unawaited(_load());
  }

  Future<void> _load() async {
    try {
      final split = await ref.read(splitsApiProvider).split(widget.id);
      if (mounted) setState(() => _split = split);
    } on ApiFailure catch (failure) {
      if (!mounted) return;
      setState(() => _failure = failure);
      // The page and the lists behind this one still have it.
      if (failure is NotFoundFailure) ref.read(splitsChangesProvider.notifier).gone(widget.id);
    }
  }

  void _again() {
    setState(() => _failure = null);
    unawaited(_load());
  }

  @override
  Widget build(BuildContext context) {
    if (_split case final split?) return SplitFormScreen(split: split);
    return AppPage(
      title: context.t('splits.form.edit_title'),
      children: [
        switch (_failure) {
          null => const LoadingBlocks(rows: 4),
          NotFoundFailure() => ErrorState(message: context.t('splits.gone')),
          final failure => LoadError(failure, onRetry: _again),
        },
      ],
    );
  }
}

/// Splits a cost: a new one, one that is recorded ([entry]), or changes who pays what of [split]; the amount and the
/// account stay then. What each pays is worked out here while it is typed, and the API's answer counts.
class SplitFormScreen extends ConsumerStatefulWidget {
  const SplitFormScreen({super.key, this.entry, this.split});

  final Transaction? entry;
  final SharedExpense? split;

  @override
  ConsumerState<SplitFormScreen> createState() => _SplitFormScreenState();
}

class _SplitFormScreenState extends ConsumerState<SplitFormScreen> with MoneyFrom {
  static const _longestTitle = 150;
  static const _fields = ['title', 'amount', 'account_id', 'occurred_on', 'category_id', 'shares', 'fx_typed'];

  late final SplitShares _shares = SplitShares(widget.split)..total = _fixed?.amount;
  late final TextEditingController _title = TextEditingController(text: _startTitle);
  late SplitCategory? _category = _startCategory;

  /// The amounts of what is recorded stay hidden here too, until the person wants to change them.
  late bool _partsShown = _fixed == null || !ref.read(balanceHiddenProvider);
  Money? _amount;
  bool _amountTouched = false;

  /// What is missing is said from the first try to save on.
  bool _checked = false;
  final _once = OnceKey();
  ({ApiFailure failure, bool isStuck})? _unsure;

  /// A change got no answer, and the split does not say that it was made.
  bool _isChangeUnsure = false;
  bool _busy = false;
  Object? _error;

  /// The expense is there already: how much, from where and when is not asked.
  bool get _isRecorded => widget.split != null || widget.entry != null;
  Money? get _fixed => widget.split?.total ?? widget.entry?.amount;
  String get _currency => _fixed?.currency ?? account?.currency ?? base;

  String get _startTitle {
    final title = widget.split?.title ?? widget.entry?.description ?? '';
    return title.characters.take(_longestTitle).toString();
  }

  SplitCategory? get _startCategory {
    final ofEntry = widget.entry?.lines.firstOrNull?.category;
    return widget.split?.category ??
        (ofEntry == null ? null : (id: ofEntry.id, name: ofEntry.name, icon: ofEntry.icon, color: ofEntry.color));
  }

  /// Changing only the title does not send the parts again.
  bool get _sharesMatter => widget.split == null || _shares.isChanged;
  bool get _isChanged =>
      _title.text != _startTitle ||
      _category?.id != _startCategory?.id ||
      _amountTouched ||
      _shares.isChanged ||
      fromTouched;

  @override
  void initState() {
    super.initState();
    if (!_isRecorded) chooseAccount();
  }

  @override
  void dispose() {
    _title.dispose();
    super.dispose();
  }

  // Saving -----------------------------------------------------------------------------------------------------------

  Map<String, String> _missing(BuildContext context) => {
    if (_title.text.trim().isEmpty) 'title': context.t('splits.form.missing.title'),
    if (!_isRecorded) ...{
      'amount': ?switch (_amount?.amount) {
        null => context.t('validation.required'),
        <= 0 => context.t('dues.amount_positive'),
        > maxEntryAmount => context.t('amount.too_large'),
        _ => null,
      },
      ...fromMissing(context),
    },
    if (_sharesMatter) ...{
      if (_shares.others.isEmpty) 'shares': context.t('splits.form.missing.people'),
      if (_shares.isOver) 'shares': context.t('splits.form.over.${_shares.method.name}'),
      for (final one in _shares.others)
        if (_shares.problemOf(one) case final problem?)
          _shares.fieldOf(one): context.t('splits.form.missing.${problem.name}'),
    },
  };

  Json get _categoryBody => _category?.id == _startCategory?.id ? const {} : {'category_id': _category?.id};
  Json get _sharesBody => {'split_method': _shares.method.name, 'shares': _shares.input(_currency)};

  Json get _changes => {
    if (_title.text.trim() != widget.split!.title) 'title': _title.text.trim(),
    ..._categoryBody,
    if (_shares.isChanged) ..._sharesBody,
  };

  Json get _body => {
    'title': _title.text.trim(),
    ..._categoryBody,
    ..._sharesBody,
    if (widget.entry case final entry?) 'transaction_id': entry.id else ...{'amount': _amount!.toJson(), ...fromBody},
  };

  /// What the API refused, at the field it is about.
  ApiFailure _atField(ApiFailure failure) {
    final paidBy = failure.code == 'due_has_payments'
        ? _shares.others.where((one) => one.contact!.id == failure.details['contact_id']).firstOrNull
        : null;
    if (paidBy != null) return localValidation({_shares.fieldOf(paidBy): context.t('dues.error.has_payments')});
    return switch (failure.code) {
      'exchange_rate_missing' when !_isRecorded => localValidation({'fx_typed': context.t('transactions.rate_needed')}),
      'amount_out_of_range' when !_isRecorded => localValidation({'amount': context.t('amount.too_large')}),
      _ => failure,
    };
  }

  void _show(Object error) {
    setState(() => _error = error);
    // What is wrong with the people is further down, and is seen from the button.
    if (error is ValidationFailure && !error.fields.keys.every((key) => key.startsWith('shares'))) {
      scrollToTop(context);
    }
  }

  /// Somebody looked, and it is not there: it is recorded as something new.
  void _saveAsNew() {
    _once.forget();
    unawaited(_save());
  }

  Future<SharedExpense> _send(SharedExpense? split, Json body) async {
    final changes = ref.read(splitsChangesProvider.notifier);
    if (split == null) return changes.create(body, once: _once);
    try {
      return await changes.save(split.id, body);
    } on ApiFailure catch (failure) {
      if (!isLost(failure) || !mounted) rethrow;
      final now = await ref.read(splitLoaderProvider(split.id).notifier).look();
      if (now == null || !_isAsAsked(now, body)) rethrow;
      return now;
    }
  }

  /// Whether [now] says what was asked for.
  bool _isAsAsked(SharedExpense now, Json asked) =>
      (!asked.containsKey('title') || asked['title'] == now.title) &&
      (!asked.containsKey('category_id') || asked['category_id'] == now.category?.id) &&
      (!asked.containsKey('shares') || _shares.isIn(now));

  Future<void> _save() async {
    if (_busy) return;
    final split = widget.split;
    _checked = true;
    final missing = _missing(context);
    if (missing.isNotEmpty) return _show(localValidation(missing));
    final body = split == null ? _body : _changes;
    if (body.isEmpty) return closePage(context);

    setState(() {
      _busy = true;
      _error = null;
      _isChangeUnsure = false;
    });
    // The answer may come after the user left the form or the workspace.
    final messages = LateMessages(context);
    final container = ProviderScope.containerOf(context, listen: false);
    final owner = container.read(workOwnerProvider);
    bool isHere() => container.read(workOwnerProvider) == owner;
    final last = ref.read(lastAccountProvider);
    final usedAccount = _isRecorded ? null : account!.id;
    try {
      final saved = await _send(split, body);
      if (!isHere()) return;
      if (usedAccount != null) last.remember(usedAccount);
      messages.say(messages.strings.t(split == null ? 'splits.done.added' : 'common.saved'));
      if (mounted) closePage(context, saved);
    } on ApiFailure catch (failure) {
      if (!mounted || !isPageOpen(context)) {
        if (isHere() && failure is! UnauthenticatedFailure) {
          messages.say(leftSplitMessage(messages.strings, failure, isNew: split == null));
        }
        return;
      }
      setState(() {
        _busy = false;
        if (split == null && mayBeRecorded(failure)) {
          _unsure = (failure: failure, isStuck: _once.isStuck(failure, ref.read(clockProvider)()));
        }
        _isChangeUnsure = split != null && isLost(failure);
        if (failure.code == 'exchange_rate_missing' && !_isRecorded) rateIsMissing();
      });
      if (_isChangeUnsure || (split == null && mayBeRecorded(failure))) return scrollToTop(context);
      // Somebody put the account away meanwhile.
      if (partError(failure, 'account_id') != null) ref.read(accountsLoaderProvider.notifier).balancesChanged();
      _show(_atField(failure));
    }
  }

  // What is asked ------------------------------------------------------------------------------------------------------

  Future<void> _pickCategory() async {
    final picked = await pickCategory(context, kind: CategoryKind.expense, currentId: _category?.id, allowNone: true);
    if (picked == null || !mounted) return;
    _change(field: 'category_id', () {
      _category = switch (picked.category) {
        null => null,
        final it => (id: it.id, name: it.name, icon: it.icon, color: it.color),
      };
    });
  }

  Future<void> _addPerson() async {
    final picked = await pickContact(context, moneyIn: true);
    final contact = picked?.contact;
    if (contact == null || !mounted) return;
    if (_shares.has(contact.id)) {
      LateMessages(context).say(context.t('splits.form.twice', {'name': isolate(contact.name)}));
      return;
    }
    _change(() => _shares.add(contact));
  }

  /// After a change of [field], of the people or their parts when it is left out, what was wrong there is said no more.
  void _change(void Function() change, {String field = 'shares'}) => setState(() {
    change();
    fromChanged({field});
  });

  @override
  void fromChanged(Set<String> fields) => _error = withoutFields(_error, fields);

  bool get _isAllowed {
    if (widget.split != null) return true;
    if (widget.entry != null) return ref.watch(maySplitEntryProvider);
    return ref.watch(maySplitCostProvider) != null;
  }

  @override
  Widget build(BuildContext context) {
    // The fields learn from it how many decimals a currency has.
    ref.watch(currenciesProvider);
    ref.listen(accountsProvider, (_, _) {
      if (!_isRecorded) setState(chooseAccount);
    });
    final split = widget.split;
    // Kept while the form is open: after a lost answer it says whether the change was made.
    if (split != null) ref.listen(splitProvider(split.id), (_, _) {});
    final title = context.t(split == null ? 'splits.add' : 'splits.form.edit_title');
    if (!_isAllowed) {
      return AppPage(
        title: title,
        children: [LoadError(const ForbiddenFailure(code: 'forbidden'), onRetry: () {})],
      );
    }
    _shares
      ..currency = _currency
      ..total = _fixed?.amount ?? _amount?.amount;
    final error = _error;
    final atField =
        error is ValidationFailure && error.fields.keys.any((key) => _fields.contains(key.split('.').first));
    final total = Money(_shares.total ?? 0, _currency);
    return LeaveGuard(
      unsaved: _isChanged,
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
                  : splitFailureMessage(context.strings, error),
            ),
            AppButton(
              key: const Key('split-save'),
              label: split != null
                  ? context.t('common.save')
                  : total.amount > 0
                  ? context.t('splits.form.save_amount', {'amount': ref.watch(moneyFormatterProvider).format(total)})
                  : context.t('splits.form.save'),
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
    final error = _error;
    final seesCategories = ref.watch(canProvider('categories.view'));
    return [
      if (_unsure case (:final failure, :final isStuck)) ...[
        UnsureNotice(
          failure,
          isStuck: isStuck,
          message: context.t(unsureKey('splits.unsure', failure, isStuck: isStuck)),
          lookLabel: context.t('splits.unsure.look'),
          lookPermission: 'shared_expenses.view',
          onLook: () => openSplits(context),
          againLabel: context.t('splits.unsure.again'),
          onAgain: _busy ? null : _saveAsNew,
        ),
        const SectionGap(),
      ],
      if (_isChangeUnsure) ...[
        AppCard(
          child: Semantics(
            liveRegion: true,
            child: Text(context.t('splits.unsure.change'), key: const Key('change-unsure'), style: AppText.body),
          ),
        ),
        const SectionGap(),
      ],
      AppTextField(
        key: const Key('split-title'),
        label: context.t('splits.form.title'),
        controller: _title,
        maxLength: _longestTitle,
        error: partError(error, 'title'),
        onChanged: (_) => _change(field: 'title', () {}),
      ),
      const SizedBox(height: AppSpacing.lg),
      if (_isRecorded)
        Text(
          _about(context),
          key: const Key('recorded'),
          style: AppText.body.copyWith(color: AppColors.muted),
        )
      else
        AmountField(
          key: const Key('split-amount'),
          label: context.t('splits.form.amount'),
          currency: _currency,
          error: partError(error, 'amount'),
          onChanged: (amount) => setState(() {
            _amount = amount;
            _amountTouched = true;
            // What the parts come to follows from it.
            fromChanged(const {'amount', 'shares'});
          }),
        ),
      if (!_isRecorded || seesCategories) ...[
        const SizedBox(height: AppSpacing.lg),
        AppListCard(
          children: [
            if (!_isRecorded) accountRow(context, label: context.t('splits.form.from'), error: error),
            if (seesCategories)
              PickRow(
                key: const Key('split-category'),
                leading: CategoryIcon(icon: _category?.icon, color: _category?.color),
                title: context.t('splits.form.category'),
                value: _category?.name,
                none: context.t('categories.pick_none'),
                error: partError(error, 'category_id'),
                onPick: _pickCategory,
              ),
            if (!_isRecorded) dayRow(context, error: error),
          ],
        ),
      ],
      if (_isPrivate) const OthersSeeNotice(),
      if (!_isRecorded) ratePart(context, error: error),
      const SectionGap(),
      SectionTitle(title: context.t('splits.form.people')),
      const SizedBox(height: AppSpacing.sm),
      PeoplePart(
        shares: _shares,
        currency: _currency,
        error: error is ValidationFailure ? error : null,
        checked: _checked && _sharesMatter,
        isBusy: _busy,
        partsShown: _partsShown,
        onShowParts: () => setState(() => _partsShown = true),
        onChange: _change,
        onAdd: _addPerson,
      ),
      const SectionGap(),
      AppListCard(
        key: const Key('split-summary'),
        children: [
          for (final (key, amount) in [('paid', _shares.total), ('own', _shares.ownPart), ('back', _shares.othersPart)])
            FactRow(
              key: ValueKey('figure-$key'),
              label: context.t('splits.$key'),
              strong: key == 'back',
              value: MoneyText(
                Money(amount ?? 0, _currency),
                sign: MoneySign.none,
                style: key == 'back' ? AppText.statFigure : AppText.rowAmount,
              ),
            ),
        ],
      ),
    ];
  }

  String _about(BuildContext context) {
    final (split, entry) = (widget.split, widget.entry);
    return context.t('splits.form.recorded', {
      'amount': ref.watch(moneyFormatterProvider).format(_fixed!),
      'account': isolate(split?.account.name ?? entry!.account.name),
      'date': formatIsoDay(context.strings, split?.day ?? entry!.day),
    });
  }

  bool get _isPrivate {
    if (widget.entry case final entry?) return entry.isPrivate;
    final split = widget.split;
    if (split == null) return account?.isPrivate ?? false;
    return ref.watch(accountsProvider).value?.find(split.account.id)?.isPrivate ?? false;
  }
}
