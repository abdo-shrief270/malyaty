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
import '../../categories/categories_feature.dart' show Category, CategoryIcon, CategoryKind, pickCategory;
import '../../currency/currency_feature.dart' show AmountField, currenciesProvider, pickDay;
import '../../transactions/transactions_feature.dart';
import '../domain/account.dart';
import '../domain/reconciliation.dart';
import 'accounts_providers.dart';
import 'parts.dart';
import 'reconcile_providers.dart';

/// Opens the comparison of [account] with the real balance. It needs the account's `can.reconcile`.
Future<void> checkBalance(BuildContext context, Account account) => Navigator.of(context).push(
  MaterialPageRoute<void>(
    builder: (_) => OwnerGuard(child: _CheckForm(account: account)),
  ),
);

/// Opens the transaction that corrects a balance.
Future<void> openCorrection(BuildContext context, Correction correction) =>
    openTransaction(context, correction.transactionId);

class _CheckForm extends ConsumerStatefulWidget {
  const _CheckForm({required this.account});

  final Account account;

  @override
  ConsumerState<_CheckForm> createState() => _CheckFormState();
}

class _CheckFormState extends ConsumerState<_CheckForm> {
  /// Null for today of the workspace.
  String? _day;

  /// What there really is, never below zero. [_turned] and the type say which way it goes.
  Money? _real;

  /// An account is below zero: it starts the way the app has it. Or the bank owes something on a card: that is only said on
  /// purpose, because the question of a card is what the person owes.
  late bool _turned = !_isCard && widget.account.balance.amount < 0;
  final _note = TextEditingController();

  /// By the way the difference goes: each has its own kind of category.
  final _categories = <CategoryKind, Category>{};
  TypedRate? _rate;
  String? _rateProblem;

  /// The API knows no rate for the day.
  bool _needsRate = false;

  /// What the person compares with, when it is not simply what was loaded: the balance that was sent, while nobody knows
  /// what became of it, or the new one that came with a refusal.
  ({String? asked, String day, Money app})? _held;

  /// The app's balance was another one by the time this was sent.
  bool _changed = false;

  /// What the API named when it refused, until the balance is loaded again and says it too.
  Correction? _waiting;
  final _once = OnceKey();
  ({ApiFailure failure, bool isStuck})? _unsure;
  bool _touched = false;
  bool _more = false;
  bool _busy = false;
  Object? _error;

  static const _fields = ['statement_balance', 'statement_on', 'category_id', 'note', 'fx_typed'];

  Account get _account => widget.account;
  bool get _isCard => _account.isCard;
  ({String accountId, String? on}) get _question => (accountId: _account.id, on: _day);

  /// [_real] with the sign of the account's balance.
  Money? get _signed => switch (_real) {
    null => null,
    final real => Money(_turned == _isCard ? real.amount : -real.amount, real.currency),
  };

  @override
  void dispose() {
    _note.dispose();
    super.dispose();
  }

  /// The day and the balance of the app this is compared with. Null until they are loaded.
  ({String day, Money app})? _comparedWith(BalanceOnDay? loaded) {
    if (_held case (:final asked, :final day, :final app) when asked == _day) return (day: day, app: app);
    return loaded == null ? null : (day: loaded.day, app: loaded.balance);
  }

  void _scrollUp() {
    final scroll = PrimaryScrollController.maybeOf(context);
    if (scroll?.hasClients ?? false) {
      scroll!.animateTo(0, duration: const Duration(milliseconds: 200), curve: Curves.easeOut);
    }
  }

  void _show(Object error) {
    setState(() {
      _error = error;
      // Nothing that is wrong may be folded away.
      if (error is ValidationFailure && error.fields.keys.any((key) => key == 'note' || key == 'category_id')) {
        _more = true;
      }
    });
    if (error is ValidationFailure) _scrollUp();
  }

  /// Somebody looked, and it is not there: it is recorded as something new. What the app had is sent with it, so it is
  /// refused when the first one was recorded after all.
  void _saveAsNew(({String day, Money app}) compared) {
    _once.forget();
    unawaited(_save(compared));
  }

  Future<void> _save(({String day, Money app}) compared) async {
    final real = _signed;
    final difference = (real?.amount ?? 0) - compared.app.amount;
    final missing = {
      if (real == null)
        'statement_balance': context.t('validation.required')
      else if (real.amount.abs() > maxEntryAmount)
        'statement_balance': context.t('amount.too_large'),
      if (_needsRate && difference != 0 && _rate == null)
        'fx_typed': _rateProblem ?? context.t('transactions.rate_needed'),
    };
    if (missing.isNotEmpty) return _show(localValidation(missing));

    final note = _note.text.trim();
    final Json body = {
      'statement_balance': real!.toJson(),
      'app_balance': compared.app.toJson(),
      'statement_on': compared.day,
      if (note.isNotEmpty) 'note': note,
      if (difference != 0) 'category_id': ?_categories[_kindOf(difference)]?.id,
      if (difference != 0 && _rate != null) 'fx_typed': {'rate': _rate!.rate, 'per': _rate!.per},
    };
    setState(() {
      _busy = true;
      _error = null;
      _changed = false;
      _held = (asked: _day, day: compared.day, app: compared.app);
    });
    // The answer may come after the user left the form or the workspace.
    final messages = LateMessages(context);
    final container = ProviderScope.containerOf(context, listen: false);
    final owner = container.read(accountsOwnerProvider);
    bool isHere() => container.read(accountsOwnerProvider) == owner;
    try {
      final done = await reconcile(container, _account.id, body, once: _once);
      if (!isHere()) return;
      messages.say(
        messages.strings.t(switch (done.correction?.status) {
          null when done.difference.amount == 0 => 'accounts.check.saved_match',
          TransactionStatus.waiting || TransactionStatus.draft => 'accounts.check.saved_waiting',
          _ => 'accounts.check.saved',
        }),
      );
      if (mounted) closePage<void>(context);
    } on ApiFailure catch (failure) {
      if (mounted && isPageOpen(context)) {
        _failed(failure);
      } else if (isHere() && failure is! UnauthenticatedFailure) {
        messages.say(
          mayBeRecorded(failure)
              ? messages.strings.t('accounts.check.error.maybe_saved')
              : messages.strings.t('leave.not_saved', {'reason': checkFailureMessage(messages.strings, failure)}),
        );
      }
    }
  }

  void _failed(ApiFailure failure) {
    setState(() => _busy = false);
    if (mayBeRecorded(failure)) {
      final isStuck = _once.isStuck(failure, ref.read(clockProvider)());
      // What was sent stays as it was: trying again has to send the same.
      setState(() => _unsure = (failure: failure, isStuck: isStuck));
      return _scrollUp();
    }
    final details = failure.details;
    final sent = _held!;
    // Loaded again in the meantime, unless something sent before may still be recorded.
    if (_unsure == null) setState(() => _held = null);
    switch (failure.code) {
      case 'balance_changed' when details['app_balance'] is Json:
        // The first try, if there was one nobody knows about, may be what changed it. The person decides again.
        final app = Money.fromJson(asJson(details['app_balance']));
        setState(() {
          _held = (asked: sent.asked, day: sent.day, app: app);
          _changed = true;
          _unsure = null;
        });
        return _scrollUp();
      case 'adjustment_pending' when asString(details['transaction_id']).isNotEmpty:
        setState(
          () => _waiting = (transactionId: asString(details['transaction_id']), status: TransactionStatus.waiting),
        );
        return;
      case 'exchange_rate_missing':
        setState(() => _needsRate = true);
        return _show(localValidation({'fx_typed': context.t('transactions.rate_needed')}));
    }
    _show(failure);
  }

  Future<void> _pickDay(String today) async {
    final picked = await pickDay(context, current: _day ?? today, first: _account.openingOn, last: today, today: today);
    if (picked == null || !mounted) return;
    setState(() {
      _day = picked == today ? null : picked;
      _changed = false;
      // Another day may have a rate.
      _needsRate = false;
      _rate = null;
      _rateProblem = null;
    });
  }

  /// The message for [field], also when the API names a part of it (`statement_balance.amount`).
  String? _messageAt(String field) => switch (_error) {
    final ValidationFailure error => error.first(
      error.fields.keys.firstWhere((key) => key.split('.').first == field, orElse: () => field),
    ),
    _ => null,
  };

  static CategoryKind _kindOf(int difference) => difference > 0 ? CategoryKind.income : CategoryKind.expense;

  Future<void> _pickCategory(CategoryKind kind) async {
    final picked = await pickCategory(context, kind: kind, currentId: _categories[kind]?.id, allowNone: true);
    if (picked == null || !mounted) return;
    setState(() {
      final category = picked.category;
      category == null ? _categories.remove(kind) : _categories[kind] = category;
    });
  }

  @override
  Widget build(BuildContext context) {
    // The fields learn from it how many decimals a currency has.
    ref.watch(currenciesProvider);
    // The day the workspace calls today, as soon as it has said so.
    final today = ref.watch(balanceOnDayProvider((accountId: _account.id, on: null))).value?.day ?? todayOnPhone(ref);
    final known = ref.watch(balanceOnDayProvider(_question));
    ref.listen(balanceOnDayProvider(_question), (_, now) {
      // It was approved or cancelled in the meantime: what the API says now counts.
      if (now is AsyncData && !now.isLoading && _waiting != null) setState(() => _waiting = null);
    });
    final waits = known.value?.waiting;
    final waiting = waits?.correction ?? _waiting;
    final compared = _comparedWith(known.value);
    final hidden = ref.watch(balanceHiddenProvider);
    final isOpen = waiting == null;
    return LeaveGuard(
      unsaved: isOpen && (_touched || _note.text.isNotEmpty || _categories.isNotEmpty),
      saving: _busy,
      child: AppPage(
        title: context.t('accounts.check'),
        actions: const [
          Padding(
            padding: EdgeInsetsDirectional.only(end: AppSpacing.md),
            child: BalanceToggleButton(),
          ),
        ],
        bottom: !isOpen || compared == null
            ? null
            : Column(
                mainAxisSize: MainAxisSize.min,
                crossAxisAlignment: CrossAxisAlignment.stretch,
                children: [
                  if (!hidden) _CheckError(_error, fields: _fields),
                  // The difference is said before anything is recorded.
                  hidden
                      ? AppButton(
                          key: const Key('check-show'),
                          label: context.t('privacy.show_balances'),
                          icon: LucideIcons.eye,
                          onPressed: () => ref.read(balanceHiddenProvider.notifier).set(false),
                        )
                      : AppButton(
                          key: const Key('check-save'),
                          label: context.t('common.save'),
                          loading: _busy,
                          onPressed: () => unawaited(_save(compared)),
                        ),
                ],
              ),
        children: [
          Text(_account.name, style: AppText.heroLabel),
          const SizedBox(height: AppSpacing.md),
          if (waiting != null)
            _WaitingNotice(waiting, known: waits)
          else ...[
            if (hidden) NoticeCard(icon: LucideIcons.eyeOff, message: context.t('accounts.check.hidden')),
            // In one piece, and kept while amounts are hidden: nothing typed is lost.
            Offstage(
              offstage: hidden,
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.stretch,
                children: _content(context, known, compared, today),
              ),
            ),
          ],
        ],
      ),
    );
  }

  List<Widget> _content(
    BuildContext context,
    AsyncValue<BalanceOnDay> known,
    ({String day, Money app})? compared,
    String today,
  ) {
    final real = _signed;
    final difference = real == null || compared == null ? null : real.amount - compared.app.amount;
    return [
      if (_unsure case (:final failure, :final isStuck)) ...[
        UnsureNotice(
          failure,
          isStuck: isStuck,
          onLook: () => openTransactions(context, TransactionQuery(account: (id: _account.id, name: _account.name))),
          onAgain: _busy || compared == null ? null : () => _saveAsNew(compared),
        ),
        const SectionGap(),
      ],
      if (_changed) ...[
        Semantics(
          liveRegion: true,
          child: NoticeCard(
            key: const Key('check-changed'),
            icon: LucideIcons.refreshCw,
            message: context.t('accounts.check.changed'),
          ),
        ),
        const SectionGap(),
      ],
      AmountField(
        key: const Key('check-real'),
        label: context.t(switch ((_isCard, _turned)) {
          (false, _) => 'accounts.check.real',
          (true, false) => 'accounts.check.real_card',
          (true, true) => 'accounts.check.real_ahead',
        }),
        currency: _account.currency,
        autofocus: true,
        error: _messageAt('statement_balance'),
        onChanged: (amount) => setState(() {
          _real = amount;
          _touched = true;
        }),
      ),
      const SizedBox(height: AppSpacing.sm),
      AppListCard(
        children: [
          AppSwitchRow(
            key: const Key('check-turn'),
            title: context.t(_isCard ? 'accounts.check.bank_owes' : 'accounts.below_zero_choice'),
            caption: context.t(_isCard ? 'accounts.paid_over' : 'accounts.below_zero_help'),
            value: _turned,
            onChanged: (value) => setState(() {
              _turned = value;
              _touched = true;
            }),
          ),
          PickRow(
            key: const Key('check-day'),
            title: context.t('accounts.opening_on'),
            value: dayName(context, _day ?? today, today),
            error: _messageAt('statement_on'),
            onPick: _busy ? null : () => unawaited(_pickDay(today)),
          ),
        ],
      ),
      const SectionGap(),
      if (compared != null)
        _Comparison(account: _account, app: compared.app, real: real)
      else if (known.hasError)
        AccountsLoadError(known.error!, onRetry: () => ref.invalidate(balanceOnDayProvider(_question)))
      else
        const LoadingBlocks(rows: 1),
      if (_needsRate && difference != 0) ...[
        const SizedBox(height: AppSpacing.md),
        RatePart(
          foreign: _account.currency,
          base: ref.watch(baseCurrencyProvider),
          day: compared?.day,
          typed: _rate,
          error: _messageAt('fx_typed'),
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
          key: const Key('check-more'),
          label: context.t(_more ? 'transactions.less' : 'transactions.more'),
          kind: AppButtonKind.text,
          icon: _more ? LucideIcons.chevronUp : LucideIcons.chevronDown,
          expand: false,
          onPressed: () => setState(() => _more = !_more),
        ),
      ),
      if (_more) ...[
        const SizedBox(height: AppSpacing.sm),
        // Without a difference there is nothing to put in a category.
        if (difference != null && difference != 0 && ref.watch(canProvider('categories.view'))) ...[
          AppListCard(children: [_categoryRow(context, _kindOf(difference))]),
          const SectionGap(),
        ],
        AppTextField(
          key: const Key('check-note'),
          controller: _note,
          label: context.t('accounts.check.note'),
          error: _messageAt('note'),
          maxLength: maxDescription,
          textInputAction: TextInputAction.done,
          onChanged: (_) => setState(() {}),
        ),
      ],
    ];
  }

  Widget _categoryRow(BuildContext context, CategoryKind kind) {
    final category = _categories[kind];
    return PickRow(
      key: const Key('check-category'),
      leading: CategoryIcon(icon: category?.icon, color: category?.color),
      title: context.t('transactions.category'),
      value: category?.name,
      none: context.t('categories.pick_none'),
      error: _messageAt('category_id'),
      onPick: () => unawaited(_pickCategory(kind)),
    );
  }
}

/// What the app has, and what that differs by from what was typed, in words.
class _Comparison extends ConsumerWidget {
  const _Comparison({required this.account, required this.app, required this.real});

  final Account account;
  final Money app;

  /// Null until something is typed.
  final Money? real;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final real = this.real;
    final words = switch (app.amount) {
      < 0 => account.isCard ? 'accounts.owed' : 'accounts.below_zero',
      0 => account.isCard ? 'accounts.owed_nothing' : null,
      _ => account.isCard ? 'accounts.paid_over' : null,
    };
    return AppCard(
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          MergeSemantics(
            child: Column(
              key: const Key('check-app'),
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                Text(context.t('accounts.check.app'), style: AppText.caption),
                MoneyText(app, sign: account.isCard ? MoneySign.none : MoneySign.auto),
                if (words != null) Text(context.t(words), style: AppText.caption),
              ],
            ),
          ),
          if (real != null) ...[
            const SizedBox(height: AppSpacing.md),
            Semantics(
              liveRegion: true,
              container: true,
              child: Column(
                key: const Key('check-difference'),
                crossAxisAlignment: CrossAxisAlignment.start,
                children: [
                  if (real.amount == app.amount) ...[
                    StatusText(context.t('accounts.check.match'), color: AppColors.positive),
                    Text(context.t('accounts.check.match_help'), style: AppText.body),
                  ] else ...[
                    Text(context.t('accounts.check.difference'), style: AppText.caption),
                    Text(
                      context.t('accounts.check.${differenceKey(account, real: real, app: app)}', {
                        'amount': ref
                            .watch(moneyFormatterProvider)
                            .format(Money((real.amount - app.amount).abs(), app.currency)),
                      }),
                      style: AppText.body,
                    ),
                  ],
                ],
              ),
            ),
          ],
        ],
      ),
    );
  }
}

/// How [real] compares with [app], as it is said of [account]: more or less than the app has. On a card it is about what
/// is owed, so it goes the other way, or about what the bank owes, when that is so by both.
String differenceKey(Account account, {required Money real, required Money app}) {
  final isMore = real.amount > app.amount;
  if (!account.isCard) return isMore ? 'more' : 'less';
  if (real.amount >= 0 && app.amount >= 0) return isMore ? 'ahead_more' : 'ahead_less';
  return isMore ? 'owed_less' : 'owed_more';
}

/// The last correction is not in the balance yet. Its difference would be recorded a second time, so there is no form.
class _WaitingNotice extends ConsumerWidget {
  const _WaitingNotice(this.correction, {required this.known});

  final Correction correction;

  /// Its day and its amount. Null while only a refusal has named it.
  final WaitingCorrection? known;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final sees = ref.watch(canProvider('transactions.view'));
    return NoticeCard(
      key: const Key('check-waiting'),
      icon: LucideIcons.clock,
      message: switch (known) {
        null => context.t('accounts.check.waiting'),
        final known => context.t('accounts.check.waiting_of', {
          'date': formatIsoDay(context.strings, known.day),
          'amount': ref
              .watch(moneyFormatterProvider)
              .format(Money(known.difference.amount.abs(), known.difference.currency)),
        }),
      },
      actionLabel: sees ? context.t('accounts.check.waiting_open') : null,
      onAction: sees ? () => openCorrection(context, correction) : null,
    );
  }
}

String checkFailureMessage(AppStrings strings, Object error) => switch (error is ApiFailure ? error.code : '') {
  'balance_changed' => strings.t('accounts.check.changed'),
  'adjustment_pending' => strings.t('accounts.check.waiting'),
  'account_is_archived' => strings.t('accounts.check.error.archived'),
  'exchange_rate_missing' => strings.t('transactions.rate_needed'),
  'amount_out_of_range' => strings.t('amount.too_large'),
  _ => accountFailureMessage(strings, error),
};

/// The sentence above the button for [error].
class _CheckError extends StatelessWidget {
  const _CheckError(this.error, {required this.fields});

  final Object? error;
  final List<String> fields;

  @override
  Widget build(BuildContext context) {
    final error = this.error;
    if (error == null) return const SizedBox.shrink();
    final atField = error is ValidationFailure && error.fields.keys.any((key) => fields.contains(key.split('.').first));
    return Padding(
      padding: const EdgeInsetsDirectional.only(bottom: AppSpacing.md),
      child: Semantics(
        liveRegion: true,
        child: Text(
          atField ? context.t('accounts.error.check') : checkFailureMessage(context.strings, error),
          key: const Key('form-error'),
          style: AppText.body.copyWith(color: AppColors.danger),
        ),
      ),
    );
  }
}
