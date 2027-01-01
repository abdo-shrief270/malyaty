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
import '../../accounts/accounts_feature.dart' show Account, AccountIcon, accountsProvider, pickAccount;
import '../../categories/categories_feature.dart' show Category, CategoryIcon, CategoryKind, pickCategory;
import '../../contacts/contacts_feature.dart' show PrivatePaymentNotice;
import '../../currency/currency_feature.dart' show AmountField, currenciesProvider, pickDay;
import '../../projects/projects_feature.dart' show workOwnerProvider;
import '../../transactions/transactions_feature.dart'
    show
        EyeAction,
        OnceKey,
        OwnerGuard,
        PickRow,
        RatePart,
        RecordRow,
        TransactionStatus,
        TypedRate,
        UnitPrice,
        UnsureNotice,
        baseCurrencyProvider,
        dayName,
        firstEntryDay,
        isLost,
        lastAccountProvider,
        lastEntryDay,
        maxEntryAmount,
        mayBeRecorded,
        partError,
        todayOnPhone;
import '../domain/invoice.dart';
import 'invoicing_providers.dart';
import 'parts.dart';

/// Opens the form for what the client paid of [invoice], as far as its `can.pay` allows one. True once it is recorded.
Future<bool> payInvoice(BuildContext context, FullInvoice invoice) async =>
    await Navigator.of(context).push(MaterialPageRoute<bool>(builder: (_) => OwnerGuard(child: _PayForm(invoice)))) ??
    false;

class _PayForm extends ConsumerStatefulWidget {
  const _PayForm(this.opened);

  final FullInvoice opened;

  @override
  ConsumerState<_PayForm> createState() => _PayFormState();
}

class _PayFormState extends ConsumerState<_PayForm> {
  late FullInvoice _invoice = widget.opened;

  /// All that is left, until somebody types another amount. From then on, and once it was sent, it stays as it is.
  late Money? _amount = _invoice.left;
  bool _amountTouched = false;

  /// Hidden amounts stay hidden here too, until the person wants to change it.
  late bool _amountShown = !ref.read(balanceHiddenProvider);
  Account? _account;

  /// What reached an account of another currency.
  Money? _paid;

  /// Null for today of the workspace.
  String? _day;
  Category? _category;
  TypedRate? _rate;
  String? _rateProblem;

  /// The API knows no rate for the day.
  bool _needsRate = false;
  final _once = OnceKey();
  ({ApiFailure failure, bool isStuck})? _unsure;
  bool _touched = false;
  bool _more = false;
  bool _busy = false;
  Object? _error;
  Key _amountKey = const ValueKey('pay-amount');

  static const _fields = ['amount', 'paid', 'account_id', 'occurred_on', 'category_id', 'fx_typed'];

  String get _currency => _invoice.currency;
  bool get _isAhead => (_day ?? '').compareTo(todayOnPhone(ref)) > 0;

  /// The currency that moves in the account, when it is not the one of the invoice.
  String? get _otherCurrency => _account == null || _account!.currency == _currency ? null : _account!.currency;

  @override
  void initState() {
    super.initState();
    _chooseAccount();
  }

  /// The account that was used last, of those in the currency of the invoice when there are.
  void _chooseAccount() {
    final accounts = ref.read(accountsProvider).value;
    if (_account != null || accounts == null) return;
    final fitting = [
      for (final account in accounts.inUse)
        if (account.currency == _currency) account,
    ];
    _account = ref.read(lastAccountProvider).choose(fitting.isEmpty ? accounts.inUse : fitting);
  }

  void _show(Object error) {
    setState(() {
      _error = error;
      // Nothing that is wrong may be folded away.
      if (partError(error, 'category_id') != null) _more = true;
      if (partError(error, 'amount') != null) _amountShown = true;
    });
    if (error is ValidationFailure) scrollToTop(context);
  }

  String? _amountProblem(Money? amount) => switch (amount?.amount) {
    null => context.t('validation.required'),
    <= 0 => context.t('dues.amount_positive'),
    > maxEntryAmount => context.t('amount.too_large'),
    _ => null,
  };

  /// More than is left. Once something was sent that may be recorded, only the API can tell what is.
  String? get _tooMuch {
    final left = _invoice.left;
    if (_unsure != null || (_amount?.amount ?? 0) <= left.amount) return null;
    return _over(left);
  }

  String _over(Money left) => left.amount <= 0
      ? context.t('invoices.pay.nothing_left')
      : context.t('invoices.pay.over', {'left': ref.read(moneyFormatterProvider).format(left)});

  /// What the API refused, at the field it is about.
  ApiFailure _atField(ApiFailure failure) {
    final remaining = failure.details['remaining'];
    return switch (failure.code) {
      'due_over_settled' when remaining is Json => localValidation({'amount': _over(Money.fromJson(remaining))}),
      'due_over_settled' ||
      'due_currency_mismatch' ||
      'amount_out_of_range' => localValidation({'amount': invoiceFailureMessage(context.strings, failure)}),
      'exchange_rate_missing' => localValidation({'fx_typed': context.t('transactions.rate_needed')}),
      _ => failure,
    };
  }

  /// Somebody looked, and it is not there: it is recorded as something new.
  void _saveAsNew() {
    _once.forget();
    unawaited(_save());
  }

  Future<void> _save() async {
    if (_busy) return;
    final account = _account;
    final missing = {
      'amount': ?_amountProblem(_amount) ?? _tooMuch,
      if (account == null) 'account_id': context.t('transactions.pick_account'),
      if (_otherCurrency != null) 'paid': ?_amountProblem(_paid),
      if (_needsRate && _rate == null) 'fx_typed': _rateProblem ?? context.t('transactions.rate_needed'),
    };
    if (missing.isNotEmpty) return _show(localValidation(missing));

    final planned = _isAhead;
    final amount = _amount!;
    final Json body = {
      'account_id': account!.id,
      'amount': amount.toJson(),
      if (_otherCurrency != null) 'paid': _paid!.toJson(),
      'occurred_on': ?_day,
      'category_id': ?_category?.id,
      if (_rate != null) 'fx_typed': {'rate': _rate!.rate, 'per': _rate!.per},
      // A day that has not come cannot be recorded.
      'status': planned ? TransactionStatus.waiting.api : TransactionStatus.recorded.api,
    };
    final day = _day ?? todayOnPhone(ref);
    setState(() {
      _busy = true;
      _error = null;
      // What is left can change while this is on its way. Trying again has to send the same.
      _amountTouched = true;
    });
    // The answer may come after the user left the form or the workspace.
    final messages = LateMessages(context);
    final container = ProviderScope.containerOf(context, listen: false);
    final owner = container.read(workOwnerProvider);
    bool isHere() => container.read(workOwnerProvider) == owner;
    final formatter = ref.read(moneyFormatterProvider);
    final last = ref.read(lastAccountProvider);
    final changes = ref.read(invoicesChangesProvider.notifier);
    final loader = ref.read(invoiceLoaderProvider(_invoice.id).notifier);
    final me = ref.read(currentUserProvider)?.id;
    final known = {for (final payment in _invoice.payments) payment.id};

    void done(TransactionStatus? status) {
      last.remember(account.id);
      messages.say(
        messages.strings.t(
          switch (status) {
            TransactionStatus.waiting ||
            TransactionStatus.draft => planned ? 'transactions.added_waiting' : 'transactions.needs_approval',
            _ => 'invoices.pay.done',
          },
          {'amount': formatter.format(amount)},
        ),
      );
      if (mounted) closePage(context, true);
    }

    try {
      final (invoice: _, :payment) = await changes.pay(_invoice.id, body, once: _once);
      if (isHere()) done(payment?.status);
    } on ApiFailure catch (failure) {
      if (!mounted || !isPageOpen(context)) {
        if (isHere() && failure is! UnauthenticatedFailure) {
          messages.say(leftMessage(messages.strings, failure));
        }
        return;
      }
      FullInvoice? now;
      if (isLost(failure) || failure is ConflictFailure || failure is ForbiddenFailure) now = await loader.look();
      if (!mounted || !isPageOpen(context)) return;
      if (mayBeRecorded(failure)) {
        // It was recorded, and only the answer was lost.
        final found = now?.payments
            .where((one) => !known.contains(one.id) && one.createdById == me && one.day == day && one.amount == amount)
            .firstOrNull;
        if (found != null && isLost(failure)) return done(found.status);
        final isStuck = _once.isStuck(failure, ref.read(clockProvider)());
        setState(() {
          _busy = false;
          _unsure = (failure: failure, isStuck: isStuck);
        });
        return scrollToTop(context);
      }
      if (now != null && !now.canPay) {
        messages.say(invoiceFailureMessage(messages.strings, failure));
        return closePage(context, false);
      }
      setState(() => _busy = false);
      if (failure.code == 'exchange_rate_missing') _needsRate = true;
      _show(_atField(failure));
    }
  }

  void _forgetRate() {
    _needsRate = false;
    _rate = null;
    _rateProblem = null;
  }

  Future<void> _pickAccount() async {
    final picked = await pickAccount(context, title: context.t('invoices.pay.account'), currentId: _account?.id);
    if (picked == null || !mounted) return;
    setState(() {
      if (picked.currency != _account?.currency) {
        _paid = null;
        _forgetRate();
      }
      _account = picked;
      _touched = true;
    });
  }

  Future<void> _pickDay() async {
    final today = todayOnPhone(ref);
    final picked = await pickDay(
      context,
      current: _day ?? today,
      first: firstEntryDay,
      last: lastEntryDay,
      today: today,
    );
    if (picked == null || !mounted) return;
    setState(() {
      _day = picked;
      _touched = true;
      // Another day may have a rate.
      _forgetRate();
    });
  }

  Future<void> _pickCategory() async {
    final picked = await pickCategory(context, kind: CategoryKind.income, currentId: _category?.id, allowNone: true);
    if (picked == null || !mounted) return;
    setState(() {
      _category = picked.category;
      _touched = true;
    });
  }

  @override
  Widget build(BuildContext context) {
    // The fields learn from it how many decimals a currency has.
    ref.watch(currenciesProvider);
    ref.listen(accountsProvider, (_, _) => setState(_chooseAccount));
    _invoice = ref.watch(invoiceProvider(widget.opened.id)).value?.value ?? _invoice;
    if (!_amountTouched) _amount = _invoice.left;
    final format = ref.watch(moneyFormatterProvider).format;
    final amount = _amount;
    return LeaveGuard(
      unsaved: _amountTouched || _touched,
      saving: _busy,
      child: AppPage(
        title: context.t('invoices.one.pay'),
        actions: const [EyeAction()],
        bottom: Column(
          mainAxisSize: MainAxisSize.min,
          crossAxisAlignment: CrossAxisAlignment.stretch,
          children: [
            InvoiceError(_error, fields: _fields),
            AppButton(
              key: const Key('pay-save'),
              label: amount == null || amount.amount <= 0
                  ? context.t('invoices.pay.record_none')
                  : context.t('invoices.pay.record', {'amount': format(amount)}),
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
    final account = _account;
    final accounts = ref.watch(accountsProvider).value;
    final today = todayOnPhone(ref);
    return [
      if (_unsure case (:final failure, :final isStuck)) ...[
        UnsureNotice(
          failure,
          isStuck: isStuck,
          message: context.t(unsureKey('invoices.unsure.pay', failure, isStuck: isStuck)),
          lookLabel: context.t('invoices.unsure.pay.look'),
          lookPermission: 'invoicing.view',
          onLook: () => Navigator.of(context).maybePop(),
          againLabel: context.t('invoices.unsure.pay.again'),
          onAgain: _busy ? null : _saveAsNew,
        ),
        const SectionGap(),
      ],
      Text(
        [context.strings.invoiceName(_invoice), _invoice.contact.name].join(' · '),
        key: const Key('pay-about'),
        style: AppText.body.copyWith(color: AppColors.muted),
      ),
      const SizedBox(height: AppSpacing.md),
      ..._amounts(context),
      const SectionGap(),
      AppListCard(
        children: [
          PickRow(
            key: const Key('pay-account'),
            leading: account == null ? null : AccountIcon(account.type),
            title: context.t('invoices.pay.account'),
            value: account?.name,
            none: context.t(
              accounts != null && accounts.inUse.isEmpty ? 'transactions.first_account' : 'transactions.pick_account',
            ),
            error: partError(_error, 'account_id'),
            onPick: _pickAccount,
          ),
          PickRow(
            key: const Key('pay-day'),
            title: context.t('invoices.pay.when'),
            value: dayName(context, _day ?? today, today),
            error: partError(_error, 'occurred_on'),
            onPick: _pickDay,
          ),
        ],
      ),
      if (account?.isPrivate ?? false) const PrivatePaymentNotice(),
      if (_isAhead) ...[
        const SizedBox(height: AppSpacing.md),
        NoticeCard(key: const Key('pay-ahead'), icon: LucideIcons.clock, message: context.t('invoices.pay.ahead')),
      ],
      if (_needsRate && account != null) ...[
        const SizedBox(height: AppSpacing.md),
        RatePart(
          key: ValueKey('rate-${account.currency}'),
          foreign: account.currency,
          base: ref.watch(baseCurrencyProvider),
          day: _day,
          typed: _rate,
          error: partError(_error, 'fx_typed'),
          onChanged: (rate, problem) => setState(() {
            _rate = rate;
            _rateProblem = problem;
            _touched = true;
          }),
        ),
      ],
      if (ref.watch(canProvider('categories.view'))) ...[
        const SizedBox(height: AppSpacing.sm),
        MoreDetails(key: const Key('pay-more'), isOpen: _more, onTap: () => setState(() => _more = !_more)),
        if (_more)
          AppListCard(
            children: [
              PickRow(
                key: const Key('pay-category'),
                leading: CategoryIcon(icon: _category?.icon, color: _category?.color),
                title: context.t('invoices.pay.category'),
                value: _category?.name,
                none: context.t('categories.pick_none'),
                error: partError(_error, 'category_id'),
                onPick: _pickCategory,
              ),
            ],
          ),
      ],
    ];
  }

  List<Widget> _amounts(BuildContext context) {
    final other = _otherCurrency;
    final problem = partError(_error, 'amount') ?? _tooMuch;
    return [
      if (_amountShown)
        AmountField(
          // Until somebody types, it follows what is left.
          key: _amountTouched ? _amountKey : _amountKey = ValueKey('pay-amount ${_amount?.amount}'),
          label: context.t('invoices.pay.amount'),
          currency: _currency,
          initialAmount: _amount?.amount,
          error: problem,
          help: problem == null && _unsure == null && _amount == _invoice.left ? context.t('invoices.pay.hint') : null,
          onChanged: (amount) => setState(() {
            _amount = amount;
            _amountTouched = true;
            // The API said it about the amount before.
            if (partError(_error, 'amount') != null) _error = null;
          }),
        )
      else
        AppListCard(
          children: [
            RecordRow(
              key: const Key('pay-amount-hidden'),
              title: context.t('invoices.pay.amount'),
              lines: [Text(context.t('dues.amount_change'), style: AppText.caption)],
              amount: _amount == null ? null : MoneyText(_amount!, sign: MoneySign.none),
              onTap: () => setState(() => _amountShown = true),
            ),
          ],
        ),
      if (other != null) ...[
        const SizedBox(height: AppSpacing.md),
        AmountField(
          key: ValueKey('pay-paid $other'),
          label: context.t('invoices.pay.paid'),
          currency: other,
          help: context.t('invoices.pay.paid_hint', {
            'currency': ref.watch(moneyFormatterProvider).currencyLabel(other),
          }),
          error: partError(_error, 'paid'),
          onChanged: (amount) => setState(() {
            _paid = amount;
            _touched = true;
          }),
        ),
        Padding(
          padding: const EdgeInsetsDirectional.only(top: AppSpacing.sm, start: AppSpacing.xs),
          child: UnitPrice(sent: _amount, received: _paid),
        ),
      ],
    ];
  }
}
