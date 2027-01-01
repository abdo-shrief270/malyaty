import 'dart:async';

import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';

import '../../../app/app_strings.dart';
import '../../../core/api/json.dart';
import '../../../core/widgets/widgets.dart';
import '../../accounts/accounts_feature.dart' show Account, AccountIcon, accountsProvider, pickAccount;
import '../../currency/currency_feature.dart' show pickDay;
import '../../transactions/transactions_feature.dart'
    show
        PickRow,
        RatePart,
        TypedRate,
        baseCurrencyProvider,
        dayName,
        firstEntryDay,
        lastAccountProvider,
        partError,
        todayOnPhone;

/// The account and the day of money that is recorded with a loan or a shared cost, and the rate of an account in another
/// currency. It starts with the account somebody recorded in last, today. The API records neither of the two for a day to
/// come.
mixin MoneyFrom<W extends ConsumerStatefulWidget> on ConsumerState<W> {
  Account? account;

  /// `YYYY-MM-DD`, or null for today of the workspace.
  String? day;
  TypedRate? _rate;
  String? _rateProblem;

  /// The API knows no rate for the day.
  bool _needsRate = false;

  /// Something of it was chosen here.
  bool fromTouched = false;

  /// Told within `setState` which fields of the API are others now, so that the form takes back what was wrong there.
  void fromChanged(Set<String> fields) {}

  String get base => ref.read(baseCurrencyProvider);
  bool get _isForeign => account != null && account!.currency != base;

  /// To call from `initState`, and when the accounts came.
  void chooseAccount() {
    if (account != null) return;
    final accounts = ref.read(accountsProvider).value;
    if (accounts != null) account = ref.read(lastAccountProvider).choose(accounts.inUse);
  }

  void _forgetRate() {
    _needsRate = false;
    _rate = null;
    _rateProblem = null;
  }

  /// The API refused it for want of a rate.
  void rateIsMissing() => _needsRate = true;

  /// What is missing, as the API would say it.
  Map<String, String> fromMissing(BuildContext context) => {
    if (account == null) 'account_id': context.t('people.form.missing.account'),
    if (_rateProblem != null || (_needsRate && _rate == null))
      'fx_typed': _rateProblem ?? context.t('transactions.rate_needed'),
  };

  Json get fromBody => {
    'account_id': account!.id,
    'occurred_on': ?day,
    if (_rate != null) 'fx_typed': {'rate': _rate!.rate, 'per': _rate!.per},
  };

  Future<void> _pickAccount(String title) async {
    final picked = await pickAccount(context, title: title, currentId: account?.id);
    if (picked == null || !mounted) return;
    setState(() {
      fromChanged(const {'account_id', 'amount', 'fx_typed'});
      if (picked.currency != account?.currency) _forgetRate();
      account = picked;
      fromTouched = true;
    });
  }

  Future<void> _pickDay() async {
    final today = todayOnPhone(ref);
    final picked = await pickDay(context, current: day ?? today, first: firstEntryDay, last: today, today: today);
    if (picked == null || !mounted) return;
    setState(() {
      fromChanged(const {'occurred_on', 'fx_typed'});
      day = picked;
      fromTouched = true;
      // Another day may have a rate.
      _forgetRate();
    });
  }

  Widget accountRow(BuildContext context, {required String label, Object? error}) {
    final accounts = ref.watch(accountsProvider).value;
    return PickRow(
      key: const Key('from-account'),
      leading: account == null ? null : AccountIcon(account!.type),
      title: label,
      value: account?.name,
      none: context.t(
        accounts != null && accounts.inUse.isEmpty ? 'transactions.first_account' : 'transactions.pick_account',
      ),
      error: partError(error, 'account_id'),
      onPick: () => unawaited(_pickAccount(label)),
    );
  }

  Widget dayRow(BuildContext context, {Object? error}) {
    final today = todayOnPhone(ref);
    return PickRow(
      key: const Key('from-day'),
      title: context.t('people.lend.day'),
      value: dayName(context, day ?? today, today),
      error: partError(error, 'occurred_on'),
      onPick: () => unawaited(_pickDay()),
    );
  }

  /// The rate of an account in another currency: the one of the day, until somebody types another. Nothing for the
  /// currency of the workspace.
  Widget ratePart(BuildContext context, {Object? error}) => !_isForeign
      ? const SizedBox.shrink()
      : Padding(
          padding: const EdgeInsetsDirectional.only(top: AppSpacing.md),
          child: RatePart(
            key: ValueKey('rate-${account!.currency}'),
            foreign: account!.currency,
            base: base,
            day: day,
            typed: _rate,
            error: partError(error, 'fx_typed'),
            onChanged: (rate, problem) => setState(() {
              fromChanged(const {'fx_typed'});
              _rate = rate;
              _rateProblem = problem;
              fromTouched = true;
            }),
          ),
        );
}
