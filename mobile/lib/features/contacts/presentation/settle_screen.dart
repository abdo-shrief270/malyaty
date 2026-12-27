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
import '../../categories/categories_feature.dart' show Category, CategoryIcon, pickCategory;
import '../../currency/currency_feature.dart' show AmountField, currenciesProvider, pickDay;
import '../../transactions/transactions_feature.dart'
    show
        OnceKey,
        PickRow,
        RatePart,
        TransactionStatus,
        TypedRate,
        UnitPrice,
        UnsureNotice,
        baseCurrencyProvider,
        dayName,
        firstEntryDay,
        lastAccountProvider,
        lastEntryDay,
        maxDescription,
        maxEntryAmount,
        mayBeRecorded,
        todayOnPhone;
import '../domain/due.dart';
import 'contacts_providers.dart';
import 'due_screen.dart';
import 'link_screen.dart';
import 'parts.dart';

/// Opens the form for a payment of [due], as far as its `can.settle` allows one: money that came in for a receivable,
/// that went out for a payable. Returns the due as it is afterwards, or null.
Future<Due?> settleDue(BuildContext context, Due due) => Navigator.of(context).push(
  MaterialPageRoute<Due>(
    builder: (_) => OwnerGuard(child: _SettleForm(due: due)),
  ),
);

/// The due [opened] as it is now, or as it was when the form opened. The API is asked, because a list says nothing about
/// the payments and somebody else may have paid.
Due dueNow(WidgetRef ref, Due opened) => ref.watch(dueProvider(opened.id)).value?.value ?? opened;

/// What the API refused, at the field it is about. Another [failure] comes back as it is.
ApiFailure paymentProblem(AppStrings strings, MoneyFormatter formatter, ApiFailure failure) {
  final remaining = failure.details['remaining'];
  final left = remaining is Json ? Money.fromJson(remaining) : null;
  String amount() => formatter.format(left!);
  return switch (failure.code) {
    'due_over_settled' => localValidation({
      'amount': left == null
          ? strings.t('dues.error.over_settled')
          : left.amount <= 0
          ? strings.t('dues.pay.nothing_left')
          : strings.t('dues.pay.too_much', {'amount': amount()}),
    }),
    'transaction_over_used' when left != null && left.amount <= 0 => localValidation({
      'transaction_id': strings.t('dues.error.used_up'),
    }),
    'transaction_over_used' => localValidation({
      'amount': left == null
          ? strings.t('dues.error.over_used')
          : strings.t('dues.error.over_used_left', {'amount': amount()}),
    }),
    'transaction_already_linked' => localValidation({'transaction_id': strings.t('dues.error.already_linked')}),
    'due_currency_mismatch' => localValidation({'amount': strings.t('dues.error.currency')}),
    'amount_out_of_range' => localValidation({'amount': strings.t('amount.too_large')}),
    'exchange_rate_missing' => localValidation({'fx_typed': strings.t('transactions.rate_needed')}),
    _ => failure,
  };
}

/// Says that the payment of [due] may be saved after [failure], and leads to its payments: the transaction tells nothing,
/// because one that is linked was there before.
class UnsurePayment extends StatelessWidget {
  const UnsurePayment(this.failure, {super.key, required this.due, required this.isStuck, required this.onAgain});

  final ApiFailure failure;
  final Due due;
  final bool isStuck;

  /// Null while it is on its way.
  final VoidCallback? onAgain;

  @override
  Widget build(BuildContext context) => UnsureNotice(
    failure,
    isStuck: isStuck,
    message: context.t(
      isStuck
          ? 'dues.pay.unsure.stuck'
          : failure.code == 'idempotency_in_progress'
          ? 'dues.pay.unsure.running'
          : 'dues.pay.unsure.lost',
    ),
    lookLabel: context.t('dues.pay.unsure.look'),
    lookPermission: 'dues.view',
    onLook: () => openDue(context, due.id),
    againLabel: context.t('dues.pay.unsure.again'),
    onAgain: onAgain,
  );
}

/// Says that the others see a payment from a private account, and what they do not see of it. Shows nothing when there is
/// nobody else.
class PrivatePaymentNotice extends ConsumerWidget {
  const PrivatePaymentNotice({super.key});

  @override
  Widget build(BuildContext context, WidgetRef ref) => ref.watch(isAloneProvider)
      ? const SizedBox.shrink()
      : Padding(
          padding: const EdgeInsetsDirectional.only(top: AppSpacing.md),
          child: NoticeCard(
            key: const Key('payment-private'),
            icon: LucideIcons.lock,
            message: context.t('dues.pay.private'),
          ),
        );
}

/// What stays owed of [due] after [amount] is paid. Shows nothing without an amount that can be paid.
class StaysLine extends ConsumerWidget {
  const StaysLine({super.key, required this.due, required this.amount, required this.waits});

  final Due due;
  final Money? amount;

  /// It will not count at once.
  final bool waits;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final amount = this.amount;
    if (amount == null || amount.amount <= 0 || amount.amount > due.left.amount) return const SizedBox.shrink();
    return Padding(
      padding: const EdgeInsetsDirectional.only(top: AppSpacing.sm, start: AppSpacing.xs),
      child: Semantics(
        liveRegion: true,
        child: Text(
          staysOwedSentence(context.strings, ref.watch(moneyFormatterProvider), due, adding: amount, waits: waits),
          key: const Key('payment-stays'),
          style: AppText.body.copyWith(color: AppColors.muted),
        ),
      ),
    );
  }
}

class _SettleForm extends ConsumerStatefulWidget {
  const _SettleForm({required this.due});

  final Due due;

  @override
  ConsumerState<_SettleForm> createState() => _SettleFormState();
}

class _SettleFormState extends ConsumerState<_SettleForm> {
  late Due _due = widget.due;

  /// All that is left, until somebody types another amount. From then on, and once it was sent, it stays as it is.
  late Money? _amount = _due.left;
  bool _amountTouched = false;

  /// Hidden amounts stay hidden here too, until the person wants to change it.
  late bool _amountShown = !ref.read(balanceHiddenProvider);
  Account? _account;

  /// What moved in an account of another currency.
  Money? _paid;

  /// Null for today of the workspace.
  String? _day;
  Category? _category;
  final _description = TextEditingController();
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

  static const _fields = [
    'amount', 'paid', 'account_id', 'occurred_on', 'category_id', 'description', 'fx_typed', //
  ];

  bool get _comesIn => _due.direction == DueDirection.receivable;
  bool get _isAhead => (_day ?? '').compareTo(todayOnPhone(ref)) > 0;

  /// The currency that moves in the account, when it is not the one of the due.
  String? get _otherCurrency =>
      _account == null || _account!.currency == _due.amount.currency ? null : _account!.currency;

  @override
  void initState() {
    super.initState();
    _chooseAccount();
  }

  @override
  void dispose() {
    _description.dispose();
    super.dispose();
  }

  /// The account that was used last, as a new transaction chooses it, of those in the currency of the due when there are.
  void _chooseAccount() {
    final accounts = ref.read(accountsProvider).value;
    if (_account != null || accounts == null) return;
    final fitting = [
      for (final account in accounts.inUse)
        if (account.currency == _due.amount.currency) account,
    ];
    _account = ref.read(lastAccountProvider).choose(fitting.isEmpty ? accounts.inUse : fitting);
  }

  void _show(Object error) {
    setState(() {
      _error = error;
      // Nothing that is wrong may be folded away.
      if (error is ValidationFailure &&
          (partError(error, 'description') != null || partError(error, 'category_id') != null)) {
        _more = true;
      }
      if (partError(error, 'amount') != null) _amountShown = true;
    });
    if (error is ValidationFailure) _scrollUp();
  }

  void _scrollUp() {
    final scroll = PrimaryScrollController.maybeOf(context);
    if (scroll?.hasClients ?? false) {
      scroll!.animateTo(0, duration: const Duration(milliseconds: 200), curve: Curves.easeOut);
    }
  }

  String? _amountProblem(Money? amount) => switch (amount?.amount) {
    null => context.t('validation.required'),
    <= 0 => context.t('dues.amount_positive'),
    > maxEntryAmount => context.t('amount.too_large'),
    _ => null,
  };

  /// More than is left. Once something was sent that may be recorded, only the API can tell what is.
  String? get _tooMuch {
    final left = _due.left;
    if (_unsure != null || (_amount?.amount ?? 0) <= left.amount) return null;
    return left.amount <= 0
        ? context.t('dues.pay.nothing_left')
        : context.t('dues.pay.too_much', {'amount': ref.read(moneyFormatterProvider).format(left)});
  }

  /// Somebody looked, and it is not there: it is recorded as something new.
  void _saveAsNew() {
    _once.forget();
    unawaited(_save());
  }

  Future<void> _save() async {
    final account = _account;
    final missing = {
      'amount': ?_amountProblem(_amount) ?? _tooMuch,
      if (account == null) 'account_id': context.t('transactions.pick_account'),
      if (_otherCurrency != null) 'paid': ?_amountProblem(_paid),
      if (_needsRate && _rate == null) 'fx_typed': _rateProblem ?? context.t('transactions.rate_needed'),
    };
    if (missing.isNotEmpty) return _show(localValidation(missing));

    final planned = _isAhead;
    final description = _description.text.trim();
    final Json body = {
      'account_id': account!.id,
      'amount': _amount!.toJson(),
      if (_otherCurrency != null) 'paid': _paid!.toJson(),
      'occurred_on': ?_day,
      'category_id': ?_category?.id,
      if (description.isNotEmpty) 'description': description,
      if (_rate != null) 'fx_typed': {'rate': _rate!.rate, 'per': _rate!.per},
      // A day that has not come cannot be recorded.
      'status': planned ? TransactionStatus.waiting.api : TransactionStatus.recorded.api,
    };
    setState(() {
      _busy = true;
      _error = null;
      // What is left can change while this is on its way. Trying again has to send the same.
      _amountTouched = true;
    });
    // The answer may come after the user left the form or the workspace.
    final messages = LateMessages(context);
    final container = ProviderScope.containerOf(context, listen: false);
    final owner = container.read(contactsOwnerProvider);
    bool isHere() => container.read(contactsOwnerProvider) == owner;
    final formatter = ref.read(moneyFormatterProvider);
    final last = ref.read(lastAccountProvider);
    final changes = ref.read(contactsChangesProvider.notifier);
    try {
      final (:due, :payment) = await changes.settle(_due.id, body, once: _once);
      if (!isHere()) return;
      last.remember(account.id);
      final saved = messages.strings.t(switch (payment?.status) {
        TransactionStatus.waiting ||
        TransactionStatus.draft => planned ? 'transactions.added_waiting' : 'transactions.needs_approval',
        _ => 'dues.pay.done',
      });
      messages.say('$saved ${staysOwedSentence(messages.strings, formatter, due)}');
      if (mounted) closePage(context, due);
    } on ApiFailure catch (failure) {
      if (mounted && isPageOpen(context)) {
        setState(() => _busy = false);
        if (mayBeRecorded(failure)) {
          final isStuck = _once.isStuck(failure, ref.read(clockProvider)());
          setState(() => _unsure = (failure: failure, isStuck: isStuck));
          return _scrollUp();
        }
        if (failure.code == 'exchange_rate_missing') _needsRate = true;
        _show(paymentProblem(context.strings, formatter, failure));
      } else if (isHere() && failure is! UnauthenticatedFailure) {
        messages.say(leftFormMessage(messages.strings, failure, Tried.pay));
      }
    }
  }

  Future<void> _link() async {
    final due = await linkPayment(context, _due);
    if (due != null && mounted) closePage(context, due);
  }

  void _forgetRate() {
    _needsRate = false;
    _rate = null;
    _rateProblem = null;
  }

  Future<void> _pickAccount() async {
    final picked = await pickAccount(context, title: context.t('transactions.pick_account'), currentId: _account?.id);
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
    final picked = await pickCategory(
      context,
      kind: _due.direction.paidAs.categoryKind!,
      currentId: _category?.id,
      allowNone: true,
    );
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
    _due = dueNow(ref, widget.due);
    if (!_amountTouched) _amount = _due.left;
    return LeaveGuard(
      unsaved: _amountTouched || _touched || _description.text.isNotEmpty,
      saving: _busy,
      child: AppPage(
        title: context.t('dues.pay.${_due.direction.name}'),
        actions: const [EyeAction()],
        bottom: Column(
          mainAxisSize: MainAxisSize.min,
          crossAxisAlignment: CrossAxisAlignment.stretch,
          children: [
            PaymentError(_error, fields: _fields),
            AppButton(
              key: const Key('payment-save'),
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

  List<Widget> _content(BuildContext context) {
    final account = _account;
    final accounts = ref.watch(accountsProvider).value;
    final today = todayOnPhone(ref);
    return [
      if (_unsure case (:final failure, :final isStuck)) ...[
        UnsurePayment(failure, due: _due, isStuck: isStuck, onAgain: _busy ? null : _saveAsNew),
        const SectionGap(),
      ],
      Text(dueSentence(context.strings, _due), style: AppText.heroLabel),
      Text(_due.title, style: AppText.rowTitle),
      // The transaction is there: nothing has to be typed.
      if (ref.watch(canProvider('transactions.view')))
        Align(
          alignment: AlignmentDirectional.centerStart,
          child: AppButton(
            key: const Key('payment-link'),
            label: context.t('dues.link'),
            kind: AppButtonKind.text,
            icon: LucideIcons.link,
            expand: false,
            onPressed: _busy ? null : _link,
          ),
        ),
      const SizedBox(height: AppSpacing.md),
      ..._amounts(context),
      const SectionGap(),
      AppListCard(
        children: [
          PickRow(
            key: const Key('payment-account'),
            leading: account == null ? null : AccountIcon(account.type),
            title: context.t('transactions.account'),
            value: account?.name,
            none: context.t(
              accounts != null && accounts.inUse.isEmpty ? 'transactions.first_account' : 'transactions.pick_account',
            ),
            error: partError(_error, 'account_id'),
            onPick: _pickAccount,
          ),
          PickRow(
            key: const Key('payment-day'),
            title: context.t('transactions.day'),
            value: dayName(context, _day ?? today, today),
            error: partError(_error, 'occurred_on'),
            onPick: _pickDay,
          ),
        ],
      ),
      if (account?.isPrivate ?? false) const PrivatePaymentNotice(),
      if (_isAhead) ...[
        const SizedBox(height: AppSpacing.md),
        NoticeCard(
          key: const Key('payment-ahead'),
          icon: LucideIcons.clock,
          message: context.t('transactions.ahead_waiting'),
        ),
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
      const SizedBox(height: AppSpacing.sm),
      Align(
        alignment: AlignmentDirectional.centerStart,
        child: AppButton(
          key: const Key('payment-more'),
          label: context.t(_more ? 'transactions.less' : 'transactions.more'),
          kind: AppButtonKind.text,
          icon: _more ? LucideIcons.chevronUp : LucideIcons.chevronDown,
          expand: false,
          onPressed: () => setState(() => _more = !_more),
        ),
      ),
      if (_more) ...[
        const SizedBox(height: AppSpacing.sm),
        if (ref.watch(canProvider('categories.view'))) ...[
          AppListCard(
            children: [
              PickRow(
                key: const Key('payment-category'),
                leading: CategoryIcon(icon: _category?.icon, color: _category?.color),
                title: context.t('transactions.category'),
                value: _category?.name,
                none: context.t('categories.pick_none'),
                error: partError(_error, 'category_id'),
                onPick: _pickCategory,
              ),
            ],
          ),
          const SectionGap(),
        ],
        AppTextField(
          key: const Key('payment-description'),
          controller: _description,
          label: context.t('transactions.description'),
          // What the API writes when nothing is typed.
          hint: _due.title,
          error: partError(_error, 'description'),
          maxLength: maxDescription,
          textInputAction: TextInputAction.done,
          onChanged: (_) => setState(() {}),
        ),
      ],
    ];
  }

  List<Widget> _amounts(BuildContext context) {
    final other = _otherCurrency;
    return [
      if (_amountShown) ...[
        AmountField(
          // Until somebody types, it follows what is left.
          key: _amountTouched ? _amountKey : _amountKey = ValueKey('payment-amount ${_amount?.amount}'),
          label: context.t('dues.pay.how_much'),
          currency: _due.amount.currency,
          initialAmount: _amount?.amount,
          error: partError(_error, 'amount') ?? _tooMuch,
          onChanged: (amount) => setState(() {
            _amount = amount;
            _amountTouched = true;
            // The API said it about the amount before.
            if (partError(_error, 'amount') != null) _error = null;
          }),
        ),
        // Not next to the API's word that something else is left.
        if (_unsure == null && partError(_error, 'amount') == null)
          StaysLine(due: _due, amount: _amount, waits: _isAhead),
      ] else
        AppListCard(
          children: [
            RecordRow(
              key: const Key('payment-amount-hidden'),
              title: context.t('dues.pay.how_much'),
              lines: [Text(context.t('dues.amount_change'), style: AppText.caption)],
              amount: _amount == null ? null : MoneyText(_amount!, sign: MoneySign.none),
              onTap: () => setState(() => _amountShown = true),
            ),
          ],
        ),
      if (other != null) ...[
        const SizedBox(height: AppSpacing.md),
        AmountField(
          key: ValueKey('payment-paid $other'),
          label: context.t(_comesIn ? 'dues.pay.moved_in' : 'dues.pay.moved_out'),
          currency: other,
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

  Key _amountKey = const ValueKey('payment-amount');
}

/// The sentence over the button for [error]. The field that says why may be out of sight, so it sends the person there.
class PaymentError extends StatelessWidget {
  const PaymentError(this.error, {super.key, required this.fields});

  final Object? error;
  final List<String> fields;

  @override
  Widget build(BuildContext context) => fields.any((field) => partError(error, field) != null)
      ? Padding(
          padding: const EdgeInsetsDirectional.only(bottom: AppSpacing.md),
          child: Semantics(
            liveRegion: true,
            child: Text(
              context.t('error.validation'),
              key: const Key('form-error'),
              style: AppText.body.copyWith(color: AppColors.danger),
            ),
          ),
        )
      : ContactsError(error, tried: Tried.pay);
}
