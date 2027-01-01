import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:lucide_icons_flutter/lucide_icons.dart';
import 'package:material_ui/material_ui.dart';

import '../../../app/app_strings.dart';
import '../../../core/api/api_failure.dart';
import '../../../core/api/json.dart';
import '../../../core/money/money_formatter.dart';
import '../../../core/widgets/widgets.dart';
import '../../accounts/accounts_feature.dart' show Account, AccountIcon, accountsProvider, pickAccount;
import '../../contacts/contacts_feature.dart' show isAloneProvider;
import '../../currency/currency_feature.dart' show AmountField, currenciesProvider, pickDay;
import '../../holdings/holdings_feature.dart' show WritingState, moneyProblem, openOwned;
import '../../projects/projects_feature.dart' show isolate, workOwnerProvider;
import '../../transactions/transactions_feature.dart'
    show
        OnceKey,
        PickRow,
        baseCurrencyProvider,
        dayName,
        firstEntryDay,
        lastAccountProvider,
        mayBeRecorded,
        partError,
        todayOnPhone;
import '../domain/zakat.dart';
import 'parts.dart';
import 'zakat_providers.dart';
import 'zakat_screen.dart';

/// Opens the form for zakat that was paid: [toPay] is what there is to pay, as the page shows it, and [of] is the zakat of a
/// year of which something was paid already. Null is the one of today. With [isPart] the amount is asked for.
Future<void> payZakat(BuildContext context, Money toPay, {ZakatCalculation? of, bool isPart = false}) =>
    openOwned<void>(context, _PaymentForm(toPay: toPay, of: of, isPart: isPart));

/// What became of it: it is paid, or nothing was recorded.
typedef _Outcome = ({ZakatCalculation? paid, ApiFailure? notKept});

/// Zakat was paid: from which account and when. While nothing was paid of it the figures still follow today, so they are kept
/// first. When they came to something else than what was on the screen, somebody looks at it before anything is recorded.
class _PaymentForm extends ConsumerStatefulWidget {
  const _PaymentForm({required this.toPay, required this.of, required this.isPart});

  final Money toPay;
  final ZakatCalculation? of;
  final bool isPart;

  @override
  ConsumerState<_PaymentForm> createState() => _PaymentFormState();
}

class _PaymentFormState extends ConsumerState<_PaymentForm> with WritingState {
  /// What is paid of: kept by this form, or before it. It stays as it is here, so that the same is sent after a lost answer.
  late ZakatCalculation? _kept = widget.of;

  /// It came to another amount when it was kept.
  bool _moved = false;
  Account? _account;

  /// Null for today of the workspace.
  String? _day;
  Money? _amount;
  bool _unreadable = false;
  bool _touched = false;

  Money get _left => _kept?.open ?? widget.toPay;
  String get _currency => _account?.currency ?? _left.currency;
  bool get _isForeign => _currency != _left.currency;
  bool get _asksAmount => widget.isPart || _isForeign;
  List<String> get _fields => ['account_id', 'occurred_on', if (_asksAmount) 'amount'];

  @override
  Map<String, String> get codes => zakatCodes;

  @override
  void initState() {
    super.initState();
    _chooseAccount();
  }

  /// The account that was used last, of those in the currency of the workspace when there are.
  void _chooseAccount() {
    final accounts = ref.read(accountsProvider).value;
    if (_account != null || accounts == null) return;
    final fitting = accounts.inUse.where((account) => account.currency == ref.read(baseCurrencyProvider)).toList();
    _account = ref.read(lastAccountProvider).choose(fitting.isEmpty ? accounts.inUse : fitting);
  }

  String? _amountProblem() {
    if (!_asksAmount) return null;
    final problem = moneyProblem(
      context.strings,
      _amount,
      isUnreadable: _unreadable,
      missing: context.t('validation.required'),
    );
    // What may be recorded already is not left any more: only the API can tell.
    if (problem != null || _isForeign || unsure != null || _amount!.amount <= _left.amount) return problem;
    return context.t('zakat.pay.over', {'left': ref.read(moneyFormatterProvider).format(_left)});
  }

  void _save() {
    final missing = {
      if (_account == null) 'account_id': context.t('transactions.pick_account'),
      'amount': ?_amountProblem(),
    };
    if (missing.isNotEmpty) return refuse(localValidation(missing));
    final account = _account!;
    final Json body = {'account_id': account.id, 'occurred_on': ?_day, if (_asksAmount) 'amount': _amount!.toJson()};
    final waited = _kept?.waiting.amount ?? 0;
    final changes = ref.read(zakatChangesProvider.notifier);
    final container = ProviderScope.containerOf(context, listen: false);
    final owner = container.read(workOwnerProvider);
    final last = ref.read(lastAccountProvider);
    final format = ref.read(moneyFormatterProvider).format;
    setState(() => _moved = false);
    send<_Outcome>(
      () async {
        var calculation = _kept;
        if (calculation == null) {
          final shown = _left.amount;
          try {
            calculation = await changes.calculate(once: OnceKey());
          } on ApiFailure catch (failure) {
            // Whatever became of it, nothing is paid.
            return (paid: null, notKept: failure);
          }
          if (mounted) setState(() => _kept = calculation);
          // Somebody left the workspace meanwhile, or has to look at it again.
          if (container.read(workOwnerProvider) != owner || calculation.open.amount != shown) {
            return (paid: null, notKept: null);
          }
        }
        return (paid: await changes.pay(calculation.id, body, once: once), notKept: null);
      },
      done: (strings, outcome) {
        final paid = outcome.paid;
        if (paid == null) return null;
        last.remember(account.id);
        return paid.waiting.amount > waited
            ? strings.t('transactions.needs_approval')
            : paid.isPaid
            ? strings.t('zakat.pay.done_all')
            : strings.t('zakat.pay.done', {'left': format(paid.open)});
      },
      then: (outcome) {
        if (outcome.paid != null) return closePage<void>(context);
        if (outcome.notKept case final failure?) {
          return refuse(mayBeRecorded(failure) ? _NotKept(failure) : failure);
        }
        setState(() => _moved = true);
        toTheTop();
      },
      lost: 'zakat.pay.unsure.left',
    );
  }

  Future<void> _pickAccount() async {
    final picked = await pickAccount(context, title: context.t('zakat.pay.account'), currentId: _account?.id);
    if (picked == null || !mounted) return;
    change(const {'account_id', 'amount'}, () {
      // What was typed meant another currency. Its field starts anew.
      if (picked.currency != _currency) {
        _amount = null;
        _unreadable = false;
      }
      _account = picked;
      _touched = true;
    });
  }

  Future<void> _pickDay() async {
    final today = todayOnPhone(ref);
    final picked = await pickDay(context, current: _day ?? today, first: firstEntryDay, last: today, today: today);
    if (picked == null || !mounted) return;
    change(const {'occurred_on'}, () {
      _day = picked;
      _touched = true;
    });
  }

  /// The API knows no rate for a currency. It says which.
  String? _rateProblem() {
    final error = this.error;
    if (error is! ApiFailure || error.code != 'exchange_rate_missing') return null;
    final missing = asStringList(error.details['currencies']);
    final label = ref.read(moneyFormatterProvider).currencyLabel;
    return context.t('zakat.pay.no_rate', {
      'currencies': (missing.isEmpty ? [_currency] : missing).map(label).join(context.t('worth.comma')),
    });
  }

  @override
  Widget build(BuildContext context) {
    // The field learns from it how many decimals a currency has.
    ref.watch(currenciesProvider);
    ref.listen(accountsProvider, (_, _) => setState(_chooseAccount));
    final formatter = ref.watch(moneyFormatterProvider);
    final today = todayOnPhone(ref);
    final account = _account;
    final accounts = ref.watch(accountsProvider).value;
    final problem = error is _NotKept ? context.t('zakat.pay.not_kept') : _rateProblem();
    return LeaveGuard(
      unsaved: _touched || _amount != null || _unreadable,
      saving: busy != null,
      child: AppPage(
        title: context.t(widget.isPart ? 'zakat.pay.part_title' : 'zakat.pay.title'),
        bottom: Column(
          mainAxisSize: MainAxisSize.min,
          crossAxisAlignment: CrossAxisAlignment.stretch,
          children: [
            if (problem != null)
              Padding(
                padding: const EdgeInsetsDirectional.only(bottom: AppSpacing.md),
                child: Semantics(
                  liveRegion: true,
                  child: Text(
                    problem,
                    key: const Key('form-error'),
                    style: AppText.body.copyWith(color: AppColors.danger),
                  ),
                ),
              ),
            if (problem == null)
              saveButton(
                key: const Key('zakat-save'),
                label: context.t('zakat.pay.save'),
                fields: _fields,
                onPressed: _save,
              )
            else
              AppButton(
                key: const Key('zakat-save'),
                label: context.t('zakat.pay.save'),
                loading: busy == 'save',
                onPressed: busy == null ? _save : null,
              ),
          ],
        ),
        children: [
          Column(
            crossAxisAlignment: CrossAxisAlignment.stretch,
            children: [
              unsureNew(
                'zakat.pay.unsure',
                lookPermission: 'zakat.view',
                onLook: () => openZakat(context),
                onAgain: _save,
              ),
              if (_moved) ...[
                Semantics(
                  liveRegion: true,
                  child: NoticeCard(
                    key: const Key('zakat-moved'),
                    icon: LucideIcons.info,
                    message: context.t('zakat.pay.moved', {'amount': formatter.format(_left)}),
                  ),
                ),
                const SectionGap(),
              ],
              Text(
                context.t(widget.of == null ? 'zakat.pay.due' : 'zakat.pay.left', {'amount': formatter.format(_left)}),
                key: const Key('zakat-to-pay'),
                style: AppText.sectionTitle,
              ),
              Text(context.t('zakat.pay.text'), style: AppText.body.copyWith(color: AppColors.muted)),
              const SectionGap(),
              AppListCard(
                children: [
                  PickRow(
                    key: const Key('zakat-account'),
                    leading: account == null ? null : AccountIcon(account.type),
                    title: context.t('zakat.pay.account'),
                    value: account == null ? null : isolate(account.name),
                    none: context.t(
                      accounts != null && accounts.inUse.isEmpty
                          ? 'transactions.first_account'
                          : 'transactions.pick_account',
                    ),
                    isPrivate: account?.isPrivate ?? false,
                    error: partError(error, 'account_id'),
                    onPick: _pickAccount,
                  ),
                  PickRow(
                    key: const Key('zakat-day'),
                    title: context.t('zakat.pay.day'),
                    value: dayName(context, _day ?? today, today),
                    error: partError(error, 'occurred_on'),
                    onPick: _pickDay,
                  ),
                ],
              ),
              if (_asksAmount) ...[
                const SectionGap(),
                AmountField(
                  key: ValueKey('zakat-amount-$_currency'),
                  label: context.t('zakat.pay.amount'),
                  currency: _currency,
                  help: _isForeign
                      ? context.t('zakat.pay.foreign', {'currency': formatter.currencyLabel(_currency)})
                      : null,
                  error: partError(error, 'amount'),
                  onUnreadable: (unreadable) => _unreadable = unreadable,
                  onChanged: (amount) => change(const {'amount'}, () => _amount = amount),
                ),
              ],
              // In a workspace with others they see it as any other expense.
              if (account != null && !account.isPrivate && !ref.watch(isAloneProvider)) ...[
                const SectionGap(),
                NoticeCard(key: const Key('zakat-seen'), icon: LucideIcons.users, message: context.t('zakat.pay.seen')),
              ],
            ],
          ),
        ],
      ),
    );
  }
}

/// The figures were not kept, as far as anybody knows. Nothing was paid, and to try again does no harm.
class _NotKept {
  const _NotKept(this.failure);

  final ApiFailure failure;
}
