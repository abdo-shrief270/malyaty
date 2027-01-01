import 'dart:async';

import 'package:flutter/foundation.dart' show mapEquals;
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:lucide_icons_flutter/lucide_icons.dart';
import 'package:material_ui/material_ui.dart';

import '../../../app/app_strings.dart';
import '../../../core/api/json.dart';
import '../../../core/session/session_providers.dart';
import '../../../core/widgets/widgets.dart';
import '../../accounts/accounts_feature.dart' show Account, AccountIcon, accountsProvider, pickAccount;
import '../../categories/categories_feature.dart' show Category, CategoryIcon, CategoryKind, pickCategory;
import '../../currency/currency_feature.dart' show AmountField, currenciesProvider, pickDay;
import '../../holdings/holdings_feature.dart' show NumberField, WritingState, moneyProblem, openOwned;
import '../../people_ledger/people_ledger_feature.dart' show FactRow, MoreDetails;
import '../../projects/projects_feature.dart' show WorkFeed, isolate;
import '../../transactions/transactions_feature.dart'
    show
        Loading,
        OfflineNotice,
        PickRow,
        baseCurrencyProvider,
        dayName,
        firstEntryDay,
        lastAccountProvider,
        openTransaction,
        partError,
        todayOnPhone;
import '../domain/cost_center.dart';
import 'asset_form_screen.dart';
import 'asset_screen.dart';
import 'asset_words.dart';
import 'cost_center_picker.dart';
import 'cost_centers_providers.dart';
import 'logs_screen.dart';
import 'parts.dart';

/// Opens the form that writes down fuel or the odometer of [one]. [wasFull] is how the tank was left the last time: most
/// people fill it always or never. It needs `cost_centers.create`.
Future<void> addLog(BuildContext context, CostCenter one, {bool wasFull = true}) =>
    openOwned<void>(context, _LogForm(one: one, wasFull: wasFull));

/// The quick action `asset_log.create`: the same for the car, or for one that is chosen there. Its page comes after it.
Future<void> logSomewhere(BuildContext context) async {
  final id = await openOwned<String>(context, const _AnyAsset());
  if (id != null && context.mounted) await openAsset(context, id);
}

/// Corrects [log] of [one], or deletes it. What can be done is in its `can`.
Future<void> openLog(BuildContext context, CostCenter one, AssetLog log) =>
    openOwned<void>(context, _LogForm(one: one, log: log));

/// Asks for the cars first: the home page knows none. Fuel is for cars; without any it is for whatever there is.
class _AnyAsset extends ConsumerStatefulWidget {
  const _AnyAsset();

  @override
  ConsumerState<_AnyAsset> createState() => _AnyAssetState();
}

class _AnyAssetState extends ConsumerState<_AnyAsset> {
  static const CostCenterQuery _cars = (type: CostCenterType.vehicle, isArchived: false);

  /// What the form opened with. What is typed stays while the list loads again.
  _LogForm? _form;

  @override
  Widget build(BuildContext context) {
    if (_form case final form?) return form;
    final cars = ref.watch(costCenterFeedProvider(_cars));
    final hasNoCar = cars.value?.items.isEmpty ?? false;
    final query = hasNoCar ? costCentersInUse : _cars;
    final feed = hasNoCar ? ref.watch(costCenterFeedProvider(costCentersInUse)) : cars;
    if (feed.value case final found? when found.items.isNotEmpty && !found.fromCache) {
      final isOnly = found.items.length == 1 && found.nextCursor == null;
      return _form = _LogForm(one: isOnly ? found.items.single : null, type: query.type, wasFull: true);
    }
    void retry() => ref.invalidate(costCenterFeedLoaderProvider(query));
    final canAdd = ref.watch(canProvider('cost_centers.create'));
    return AppPage(
      title: context.t('cost_centers.log.action'),
      children: [
        Loading<WorkFeed<CostCenter>>(
          value: feed,
          rows: 2,
          onRetry: retry,
          builder: (context, feed) => feed.fromCache
              ? OfflineNotice(onRetry: retry)
              : EmptyState(
                  message: context.t(canAdd ? 'cost_centers.empty' : 'cost_centers.empty_viewer'),
                  actionLabel: canAdd ? context.t('cost_centers.add') : null,
                  actionIcon: LucideIcons.plus,
                  // The new one is in the list then, and the form opens for it.
                  onAction: canAdd ? () => addCostCenter(context) : null,
                ),
        ),
      ],
    );
  }
}

/// Writes down fuel, the odometer or both, with the money that was paid for it. Or corrects such an entry, whose money is
/// changed where all expenses are: then only what is different is sent.
class _LogForm extends ConsumerStatefulWidget {
  const _LogForm({required this.one, this.log, this.type, this.wasFull = true});

  /// Null while it has to be chosen, from those of [type].
  final CostCenter? one;
  final CostCenterType? type;

  /// Null for a new one.
  final AssetLog? log;
  final bool wasFull;

  @override
  ConsumerState<_LogForm> createState() => _LogFormState();
}

class _LogFormState extends ConsumerState<_LogForm> with WritingState {
  late CostCenter? _one = widget.one;
  late final _litres = TextEditingController(text: widget.log?.litres);
  late final _odometer = TextEditingController(text: '${widget.log?.odometer ?? ''}');
  late final _note = TextEditingController(text: widget.log?.note);
  late bool _isFull = widget.log?.litres == null ? widget.wasFull : widget.log!.isFull;

  /// Null for today, which the API knows better: it may be another day in the workspace.
  late String? _day = widget.log?.day;
  Money? _paid;
  bool _unreadable = false;
  Account? _account;
  Category? _category;
  bool _touched = false;
  late bool _more = !_isNew;
  late final Json _before = _now();
  late final ({String litres, String odometer}) _typedBefore = (litres: _litres.text, odometer: _odometer.text);

  static const _fields = [
    'cost_center', 'fuel_liters', 'is_full_tank', 'odometer', 'amount', 'account_id', //
    'category_id', 'logged_on', 'note',
  ];

  /// What is folded away while it is not asked for.
  static const _folded = ['logged_on', 'category_id', 'note'];

  @override
  Map<String, String> get codes => costCenterCodes;

  bool get _isNew => widget.log == null;
  bool get _canUpdate => widget.log?.canUpdate ?? true;

  /// What was paid is recorded with a new entry, never with a correction.
  bool get _mayPay => _isNew && ref.read(canProvider('transactions.create')) && ref.read(canProvider('accounts.view'));
  String get _currency => _account?.currency ?? ref.read(baseCurrencyProvider);

  @override
  void initState() {
    super.initState();
    (_before, _typedBefore);
    _chooseAccount();
  }

  @override
  void dispose() {
    for (final field in [_litres, _odometer, _note]) {
      field.dispose();
    }
    super.dispose();
  }

  /// The account that was used last, as soon as there is a list. Not over a choice made meanwhile.
  void _chooseAccount() {
    if (!_mayPay || _account != null) return;
    final accounts = ref.read(accountsProvider).value;
    if (accounts != null) _account = ref.read(lastAccountProvider).choose(accounts.inUse);
  }

  Json _now() {
    final litres = readLitres(_litres.text);
    final note = _note.text.trim();
    return {
      'logged_on': _day,
      'odometer': readKilometres(_odometer.text),
      'fuel_liters': litres,
      'is_full_tank': litres != null && _isFull,
      'note': note.isEmpty ? null : note,
    };
  }

  Json _body() {
    final now = _now();
    if (!_isNew) {
      return {
        for (final MapEntry(:key, :value) in now.entries)
          if (value != _before[key]) key: value,
      };
    }
    final paid = _mayPay ? _paid : null;
    return {
      for (final MapEntry(:key, :value) in now.entries)
        if (value != null && (key != 'is_full_tank' || now['fuel_liters'] != null)) key: value,
      if (paid != null) ...{'amount': paid.toJson(), 'account_id': _account!.id, 'category_id': ?_category?.id},
    };
  }

  Map<String, String> _wrong() {
    final strings = context.strings;
    final (litres, odometer) = (_litres.text.trim(), _odometer.text.trim());
    return {
      if (_one == null) 'cost_center': strings.t('cost_centers.log.missing.cost_center'),
      if (litres.isEmpty && odometer.isEmpty)
        'fuel_liters': strings.t('cost_centers.log.missing.both')
      else if (litres.isNotEmpty && readLitres(litres) == null)
        'fuel_liters': strings.t('cost_centers.log.missing.litres'),
      if (odometer.isNotEmpty && readKilometres(odometer) == null)
        'odometer': strings.t('cost_centers.log.missing.odometer'),
      if (_mayPay) ...{
        'amount': ?moneyProblem(strings, _paid, isUnreadable: _unreadable),
        if (_paid != null && _account == null) 'account_id': strings.t('transactions.pick_account'),
      },
    };
  }

  @override
  void refuse(Object why, {String at = 'save'}) {
    // It does not fit the reading of another day.
    final misfit = AssetWords.now(context, ref).misfit(why, readKilometres(_odometer.text));
    final now = misfit == null ? why : localValidation({'odometer': misfit});
    // Nothing that is wrong may be hidden.
    if (_folded.any((field) => partError(now, field) != null)) _more = true;
    super.refuse(now, at: at);
  }

  void _save() {
    final wrong = _wrong();
    if (wrong.isNotEmpty) return refuse(localValidation(wrong));
    final (one, log, body) = (_one!, widget.log, _body());
    if (log != null && body.isEmpty) return closePage<void>(context);
    final changes = ref.read(costCenterChangesProvider.notifier);
    final last = ref.read(lastAccountProvider);
    final account = body['account_id'];
    send(
      () => log == null ? changes.addLog(one.id, body, once: once) : changes.saveLog(one.id, log.id, body),
      done: (strings, saved) {
        if (account is String) last.remember(account);
        return log != null
            ? strings.t('common.saved')
            : saved.expense?.isPending ?? false
            ? strings.t('transactions.needs_approval')
            : strings.t('cost_centers.log.done');
      },
      then: (_) => closePage(context, one.id),
      lost: log == null ? 'cost_centers.log.unsure.left' : null,
    );
  }

  /// Asks, and what should become of its expense too.
  Future<void> _delete() async {
    final log = widget.log!;
    final cancels = await showAppSheet<bool>(
      context,
      title: context.t('cost_centers.log.remove.title'),
      builder: (_) => _DeleteQuestion(log),
    );
    if (cancels == null || !mounted) return;
    await send(
      () => ref.read(costCenterChangesProvider.notifier).deleteLog(_one!.id, log.id, cancelsExpense: cancels),
      at: 'delete',
      isForm: false,
      done: (strings, _) =>
          strings.t(cancels ? 'cost_centers.log.remove.done_expense' : 'cost_centers.log.remove.done'),
      then: (_) => closePage<void>(context),
    );
  }

  Future<void> _pickOne() async {
    final picked = await pickCostCenter(context, currentId: _one?.id, type: widget.type);
    if (picked == null || !mounted) return;
    change(const {'cost_center', 'odometer'}, () {
      _one = picked;
      _touched = true;
    });
  }

  Future<void> _pickAccount() async {
    final picked = await pickAccount(context, title: context.t('cost_centers.log.from'), currentId: _account?.id);
    if (picked == null || !mounted) return;
    change(const {'account_id', 'amount'}, () {
      _account = picked;
      _touched = true;
    });
  }

  Future<void> _pickCategory() async {
    final picked = await pickCategory(context, kind: CategoryKind.expense, currentId: _category?.id, allowNone: true);
    if (picked == null || !mounted) return;
    change(const {'category_id'}, () {
      _category = picked.category;
      _touched = true;
    });
  }

  Future<void> _pickDay() async {
    final today = todayOnPhone(ref);
    final picked = await pickDay(context, current: _day ?? today, first: firstEntryDay, last: today, today: today);
    // The reading is held against those of other days.
    if (picked != null && mounted) change(const {'logged_on', 'odometer'}, () => _day = picked);
  }

  /// How far it went since the last time, or that the number is lower than it was.
  String? _distance(AssetWords words, String today) {
    final (last, now) = (_one?.odometer, readKilometres(_odometer.text));
    if (!_isNew || last == null || now == null || (_day ?? today).compareTo(last.day) < 0) return null;
    return now >= last.value
        ? context.t('cost_centers.log.since', {'distance': words.km(now - last.value)})
        : context.t('cost_centers.log.was_more', {'distance': words.km(last.value)});
  }

  @override
  Widget build(BuildContext context) {
    // The field learns from it how many decimals a currency has.
    ref
      ..watch(currenciesProvider)
      ..watch(canProvider('transactions.create'))
      ..watch(canProvider('accounts.view'));
    final mayPay = _mayPay;
    if (mayPay) ref.listen(accountsProvider, (_, _) => setState(_chooseAccount));
    final words = AssetWords.of(context, ref);
    final log = widget.log;
    final paid = mayPay && !_unreadable && (_paid?.amount ?? 0) > 0 ? _paid : null;
    return LeaveGuard(
      unsaved:
          _touched ||
          _unreadable ||
          _paid != null ||
          !mapEquals(_now(), _before) ||
          (litres: _litres.text, odometer: _odometer.text) != _typedBefore,
      saving: busy != null,
      child: AppPage(
        title: log == null
            ? context.t('cost_centers.log.action')
            : context.t('cost_centers.log.edit_title', {'what': words.logTitle(log)}),
        bottom: _canUpdate
            ? saveButton(
                key: const Key('log-save'),
                label: paid == null
                    ? context.t('common.save')
                    : context.t('cost_centers.log.record', {'amount': words.money(paid)}),
                fields: _fields,
                onPressed: _save,
              )
            : null,
        children: [
          Column(
            crossAxisAlignment: CrossAxisAlignment.stretch,
            children: [
              if (_isNew)
                unsureNew(
                  'cost_centers.log.unsure',
                  lookPermission: 'cost_centers.view',
                  onLook: () => openLogs(context, _one!.id),
                  onAgain: _save,
                )
              else
                unsureChange('cost_centers.form.unsure_change'),
              if (_canUpdate) ..._form(context, words, mayPay: mayPay) else ..._facts(context, words, log!),
              if (log?.expense case final expense?) ...[const SectionGap(), _ExpenseNote(expense)],
              if (log?.canDelete ?? false) ...[
                const SectionGap(),
                AppButton(
                  key: const Key('log-delete'),
                  label: context.t('cost_centers.delete'),
                  kind: AppButtonKind.danger,
                  icon: LucideIcons.trash2,
                  loading: busy == 'delete',
                  onPressed: busy == null ? _delete : null,
                ),
                problemAt('delete'),
              ],
            ],
          ),
        ],
      ),
    );
  }

  /// For whoever may only delete it.
  List<Widget> _facts(BuildContext context, AssetWords words, AssetLog log) => [
    AppListCard(
      children: [
        FactRow.words(label: context.t('cost_centers.log.day'), text: words.day(log.day)),
        if (log.litres case final litres?)
          FactRow.words(label: context.t('cost_centers.log.title'), text: words.litres(litres)),
        if (log.odometer case final odometer?)
          FactRow.words(label: context.t('cost_centers.odometer'), text: words.km(odometer)),
        if (log.note case final note?) FactRow.words(label: context.t('cost_centers.log.note'), text: note),
      ],
    ),
  ];

  List<Widget> _form(BuildContext context, AssetWords words, {required bool mayPay}) {
    final today = todayOnPhone(ref);
    final account = _account;
    final accounts = mayPay ? ref.watch(accountsProvider).value : null;
    final category = _category;
    return [
      if (widget.one == null) ...[
        AppListCard(
          children: [
            PickRow(
              key: const Key('log-for'),
              leading: _one == null ? null : Icon(costCenterIcon(_one!.type), color: AppColors.primaryStrong),
              title: context.t('cost_centers.log.for'),
              value: _one == null ? null : isolate(_one!.name),
              none: context.t('cost_centers.picker.choose'),
              error: partError(error, 'cost_center'),
              onPick: _pickOne,
            ),
          ],
        ),
        const SectionGap(),
      ] else ...[
        Text(widget.one!.name, style: AppText.sectionTitle),
        const SectionGap(factor: 0.5),
      ],
      NumberField(
        key: const Key('log-litres'),
        controller: _litres,
        label: context.t('cost_centers.log.litres'),
        autofocus: _isNew && widget.one != null,
        error: partError(error, 'fuel_liters'),
        onChanged: () => change(const {'fuel_liters'}, () {}),
      ),
      if (mayPay) ...[
        const SectionGap(),
        AmountField(
          key: const Key('log-amount'),
          label: context.t('cost_centers.log.paid'),
          currency: _currency,
          error: partError(error, 'amount'),
          onUnreadable: (unreadable) => _unreadable = unreadable,
          onChanged: (amount) => change(const {'amount', 'account_id'}, () => _paid = amount),
        ),
      ],
      const SectionGap(),
      NumberField(
        key: const Key('log-odometer'),
        controller: _odometer,
        label: context.t('cost_centers.log.odometer'),
        whole: true,
        help: _distance(words, today),
        error: partError(error, 'odometer'),
        // Without litres it is enough.
        onChanged: () => change({'odometer', if (_litres.text.trim().isEmpty) 'fuel_liters'}, () {}),
      ),
      const SectionGap(),
      AppListCard(
        children: [
          if (mayPay)
            PickRow(
              key: const Key('log-account'),
              leading: account == null ? null : AccountIcon(account.type),
              title: context.t('cost_centers.log.from'),
              value: account == null ? null : isolate(account.name),
              none: context.t(
                accounts?.inUse.isEmpty ?? false ? 'transactions.first_account' : 'transactions.pick_account',
              ),
              isPrivate: account?.isPrivate ?? false,
              error: partError(error, 'account_id'),
              onPick: _pickAccount,
            ),
          AppSwitchRow(
            key: const Key('log-full'),
            title: context.t('cost_centers.log.full'),
            value: _isFull,
            onChanged: (isFull) => change(const {'is_full_tank'}, () => _isFull = isFull),
          ),
        ],
      ),
      if (_isNew) ...[
        const SectionGap(factor: 0.5),
        MoreDetails(isOpen: _more, onTap: () => setState(() => _more = !_more)),
      ] else
        const SectionGap(),
      if (_more) ...[
        AppListCard(
          children: [
            PickRow(
              key: const Key('log-day'),
              title: context.t('cost_centers.log.day'),
              value: dayName(context, _day ?? today, today),
              error: partError(error, 'logged_on'),
              onPick: _pickDay,
            ),
            if (mayPay && ref.watch(canProvider('categories.view')))
              PickRow(
                key: const Key('log-category'),
                leading: category == null ? null : CategoryIcon(icon: category.icon, color: category.color),
                title: context.t('cost_centers.log.category'),
                value: category == null ? null : isolate(category.name),
                none: context.t('cost_centers.picker.choose'),
                note: category == null ? context.t('cost_centers.log.category_hint') : null,
                error: partError(error, 'category_id'),
                onPick: _pickCategory,
              ),
          ],
        ),
        const SectionGap(),
        AppTextField(
          key: const Key('log-note'),
          controller: _note,
          label: context.t('cost_centers.log.note'),
          help: context.t('cost_centers.log.note_hint'),
          error: partError(error, 'note'),
          maxLength: 200,
          onChanged: (_) => change(const {'note'}, () {}),
        ),
      ],
    ];
  }
}

/// What was paid stands on its own, and is changed there.
class _ExpenseNote extends ConsumerWidget {
  const _ExpenseNote(this.expense);

  final LogExpense expense;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final words = AssetWords.of(context, ref);
    final canLook = ref.watch(canProvider('transactions.view'));
    return NoticeCard(
      key: const Key('log-expense'),
      icon: LucideIcons.receipt,
      message: context.t(expense.isPart ? 'cost_centers.log.expense_part' : 'cost_centers.log.expense', {
        'amount': words.money(expense.amount),
        'total': words.money(expense.total),
      }),
      actionLabel: canLook ? context.t('cost_centers.log.expense_link') : null,
      onAction: canLook ? () => openTransaction(context, expense.transactionId) : null,
    );
  }
}

/// Whether to delete it, and whether its expense is cancelled with it. Gives back the second, or null for no.
class _DeleteQuestion extends ConsumerStatefulWidget {
  const _DeleteQuestion(this.log);

  final AssetLog log;

  @override
  ConsumerState<_DeleteQuestion> createState() => _DeleteQuestionState();
}

class _DeleteQuestionState extends ConsumerState<_DeleteQuestion> {
  bool _cancels = false;

  @override
  Widget build(BuildContext context) {
    final words = AssetWords.of(context, ref);
    final AssetLog(:expense, :canCancelExpense) = widget.log;
    final mayCancel = expense != null && canCancelExpense;
    return Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        Text(
          context.t(
            expense != null && !mayCancel ? 'cost_centers.log.remove.text_expense' : 'cost_centers.log.remove.text',
          ),
          style: AppText.body,
        ),
        const SizedBox(height: AppSpacing.lg),
        if (mayCancel) ...[
          AppListCard(
            children: [
              AppSwitchRow(
                key: const Key('log-cancel-expense'),
                title: context.t('cost_centers.log.remove.cancel', {'amount': words.money(expense.total)}),
                caption: context.t(
                  expense.isPart ? 'cost_centers.log.remove.cancel_hint_part' : 'cost_centers.log.remove.cancel_hint',
                  {'amount': words.money(expense.amount)},
                ),
                value: _cancels,
                onChanged: (cancels) => setState(() => _cancels = cancels),
              ),
            ],
          ),
          const SizedBox(height: AppSpacing.lg),
        ],
        AppButton(
          key: const Key('log-delete-confirm'),
          label: context.t('cost_centers.delete'),
          kind: AppButtonKind.danger,
          icon: LucideIcons.trash2,
          onPressed: () => Navigator.of(context).pop(_cancels),
        ),
        const SizedBox(height: AppSpacing.sm),
        AppButton(
          label: context.t('common.cancel'),
          kind: AppButtonKind.secondary,
          onPressed: () => Navigator.of(context).pop(),
        ),
      ],
    );
  }
}
