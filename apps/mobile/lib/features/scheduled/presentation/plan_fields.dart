import 'dart:async';

import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';

import '../../../app/app_strings.dart';
import '../../../core/session/session_providers.dart';
import '../../../core/widgets/widgets.dart';
import '../../currency/currency_feature.dart' show AmountField, NumberFieldFocus, NumberInputFormatter;
import '../../transactions/transactions_feature.dart'
    show Loading, OfflineNotice, OwnerGuard, PickRow, RecordRow, Transaction, entryTitle;
import '../../transactions/transactions_feature.dart' as transactions show Feed;
import '../domain/scheduled_draft.dart';
import '../domain/scheduled_item.dart';
import 'parts.dart';
import 'plan_parts.dart';
import 'scheduled_providers.dart';

/// What [PlanFields] shows messages for, from the top down.
const planFields = [
  'direction', 'loan', 'purchase_id', 'price', 'schedule.total_occurrences', 'paid_before', 'turn', 'amount', //
];

/// Those that are amounts.
const planAmounts = {'amount', 'loan.principal', 'price', 'fee'};

/// What the form for something that repeats asks about a loan, instalments or a gam'eya besides the name, the account and
/// the days. What is filled in goes into [draft] through [onChanged].
class PlanFields extends ConsumerStatefulWidget {
  const PlanFields({
    super.key,
    required this.draft,
    required this.item,
    required this.currency,
    required this.isMonthly,
    required this.amountsShown,
    required this.onShowAmounts,
    required this.wrong,
    required this.place,
    required this.onChanged,
    required this.onUnreadable,
  });

  final ScheduledDraft draft;

  /// Null for a new one. Only then can it be about a purchase that is on the card already.
  final ScheduledItem? item;
  final String currency;
  final bool isMonthly;
  final bool amountsShown;
  final VoidCallback onShowAmounts;

  /// What is wrong with a field, by its name in the API.
  final String? Function(String name) wrong;

  /// Remembers where the message for a field stands.
  final Widget Function(String name, Widget child) place;
  final void Function(Set<String> fields, VoidCallback change, {bool isTyped}) onChanged;

  /// Whether an optional amount is none.
  final void Function(String name, bool isUnreadable) onUnreadable;

  @override
  ConsumerState<PlanFields> createState() => _PlanFieldsState();
}

class _PlanFieldsState extends ConsumerState<PlanFields> {
  PlanDraft get _plan => widget.draft.plan;

  late final _rate = TextEditingController(text: _plan.rate);
  late final _count = TextEditingController(text: '${_plan.count ?? ''}');
  late final _before = TextEditingController(text: '${_plan.before ?? ''}');
  late final _turn = TextEditingController(text: '${_plan.turn ?? ''}');

  /// The payment that was worked out of the whole price. It follows it until somebody writes what is really asked for.
  Money? _derived;

  /// How often it was: the field is filled again then.
  int _derivations = 0;

  @override
  void dispose() {
    for (final controller in [_rate, _count, _before, _turn]) {
      controller.dispose();
    }
    super.dispose();
  }

  void _derive() {
    final draft = widget.draft;
    final (price, count) = (_plan.price, _plan.count);
    if (price == null || count == null || count < 1 || count > maxPayments || price.amount < count) return;
    if (draft.amount != null && draft.amount != _derived) return;
    final each = Money(evenPart(price.amount, count), price.currency);
    if (draft.amount == each) return;
    draft.amount = _derived = each;
    _derivations++;
  }

  @override
  Widget build(BuildContext context) {
    final kind = widget.draft.kindFor(widget.item);
    final isGameya = kind == ScheduledKind.gameya;
    final takesPurchase = widget.draft.takesPurchase(widget.item);
    final fields = [
      if (kind == ScheduledKind.loan) ..._loan(context),
      if (kind.isInstalments && widget.item == null) ..._whatFor(context, kind, takesPurchase),
      if (isGameya) _payment(context, 'scheduled.plan.payment.gameya'),
      widget.place(
        'schedule.total_occurrences',
        NumberField(
          key: const Key('plan-count'),
          controller: _count,
          label: context.t(
            isGameya
                ? 'scheduled.plan.count_turns'
                : widget.isMonthly
                ? 'scheduled.plan.count_months'
                : 'scheduled.plan.count',
          ),
          digits: 3,
          error: widget.wrong('schedule.total_occurrences'),
          onChanged: (count) => widget.onChanged(
            // How many are paid and whose turn it is are numbers out of these.
            const {'schedule.total_occurrences', 'paid_before', 'turn'},
            isTyped: true,
            () {
              _plan.count = count;
              _derive();
            },
          ),
        ),
      ),
      widget.place(
        'paid_before',
        NumberField(
          key: const Key('plan-before'),
          controller: _before,
          label: context.t('scheduled.plan.before'),
          hint: '0',
          help: context.t('scheduled.plan.before_hint'),
          digits: 3,
          error: widget.wrong('paid_before'),
          onChanged: (before) => widget.onChanged(const {'paid_before'}, isTyped: true, () => _plan.before = before),
        ),
      ),
      if (isGameya)
        widget.place(
          'turn',
          NumberField(
            key: const Key('plan-turn'),
            controller: _turn,
            label: context.t('scheduled.plan.turn'),
            help: context.t('scheduled.plan.turn_hint'),
            digits: 3,
            error: widget.wrong('turn'),
            onChanged: (turn) => widget.onChanged(const {'turn'}, isTyped: true, () => _plan.turn = turn),
          ),
        ),
      if (kind.isInstalments && !takesPurchase)
        _payment(
          context,
          widget.isMonthly ? 'scheduled.plan.payment.monthly' : 'scheduled.plan.payment.each',
          help: widget.item == null ? context.t('scheduled.plan.payment.hint') : null,
        ),
    ];
    return Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        for (final (index, field) in fields.indexed) ...[if (index > 0) const SizedBox(height: AppSpacing.lg), field],
      ],
    );
  }

  /// Answers under each other, with what stands over them.
  Widget _choices<T>(
    String label,
    T now,
    Map<T, ({String key, String title, String? hint})> choices,
    ValueChanged<T> onChosen,
  ) => Column(
    crossAxisAlignment: CrossAxisAlignment.stretch,
    children: [
      PartLabel(context.t(label)),
      for (final MapEntry(key: value, value: (:key, :title, :hint)) in choices.entries)
        ChoiceRow(
          key: Key(key),
          title: context.t(title),
          hint: hint == null ? null : context.t(hint),
          selected: value == now,
          onTap: () => onChosen(value),
        ),
    ],
  );

  List<Widget> _loan(BuildContext context) {
    final way = widget.draft.direction.name;
    return [
      widget.place(
        'direction',
        _choices('scheduled.plan.way', _plan.isLent, {
          for (final direction in FlowDirection.values)
            direction.isIncoming: (
              key: 'way-${direction.name}',
              title: 'scheduled.plan.ways.${direction.name}',
              hint: null,
            ),
        }, (isLent) => widget.onChanged(const {'direction'}, () => _plan.isLent = isLent)),
      ),
      widget.place(
        'loan',
        widget.amountsShown
            ? AmountField(
                key: ValueKey('plan-principal ${widget.currency}'),
                label: context.t('scheduled.plan.principal.$way'),
                currency: widget.currency,
                initialAmount: _plan.principal?.amount,
                help: context.t('scheduled.plan.principal_hint.$way'),
                error: widget.wrong('loan.principal'),
                onChanged: (principal) =>
                    widget.onChanged(const {'loan.principal'}, isTyped: true, () => _plan.principal = principal),
              )
            : HiddenAmount(
                key: const Key('scheduled-amount-hidden'),
                title: context.t('scheduled.plan.principal.$way'),
                amount: _plan.principal,
                onShow: widget.onShowAmounts,
              ),
      ),
      PercentField(
        key: const Key('plan-rate'),
        controller: _rate,
        label: context.t('scheduled.plan.rate'),
        help: context.t('scheduled.plan.rate_hint'),
        error: widget.wrong('loan.annual_rate'),
        onChanged: (rate) => widget.onChanged(const {'loan.annual_rate'}, isTyped: true, () => _plan.rate = rate),
      ),
      _choices('scheduled.plan.method', _plan.method, {
        for (final method in LoanMethod.values)
          method: (
            key: 'method-${method.name}',
            title: 'scheduled.plan.methods.${method.name}.title',
            hint: 'scheduled.plan.methods.${method.name}.hint',
          ),
      }, (method) => widget.onChanged(const {'loan.method'}, () => _plan.method = method)),
    ];
  }

  /// What is paid in parts: something new with its price, or a purchase that is on the card already.
  List<Widget> _whatFor(BuildContext context, ScheduledKind kind, bool takesPurchase) => [
    if (kind == ScheduledKind.cardInstallment && ref.watch(canProvider('transactions.view')))
      _choices(
        'scheduled.plan.purchase.from',
        takesPurchase,
        {
          false: (key: 'purchase-new', title: 'scheduled.plan.purchase.new', hint: null),
          true: (key: 'purchase-there', title: 'scheduled.plan.purchase.there', hint: null),
        },
        (uses) => widget.onChanged(const {'purchase_id', 'amount', 'price'}, () {
          _plan.usesPurchase = uses;
          // Its field goes, and with it what was wrong there.
          widget.onUnreadable('price', false);
        }),
      ),
    if (takesPurchase)
      widget.place(
        'purchase_id',
        Column(
          crossAxisAlignment: CrossAxisAlignment.stretch,
          children: [
            AppListCard(
              children: [
                PickRow(
                  key: const Key('plan-purchase'),
                  title: context.t('scheduled.plan.purchase.which'),
                  value: _plan.purchase?.title,
                  none: context.t('scheduled.plan.missing.purchase'),
                  error: widget.wrong('purchase_id'),
                  onPick: _pickPurchase,
                ),
              ],
            ),
            Padding(
              padding: const EdgeInsetsDirectional.only(top: 6, start: AppSpacing.xs),
              child: Text(context.t('scheduled.plan.purchase.what_happens'), style: AppText.caption),
            ),
          ],
        ),
      )
    else
      widget.place(
        'price',
        AmountField(
          key: ValueKey('plan-price ${widget.currency}'),
          label: context.t('scheduled.plan.price'),
          currency: widget.currency,
          initialAmount: _plan.price?.amount,
          help: context.t('scheduled.plan.price_hint'),
          error: widget.wrong('price'),
          onUnreadable: (isUnreadable) => widget.onUnreadable('price', isUnreadable),
          onChanged: (price) => widget.onChanged(const {'price'}, isTyped: true, () {
            _plan.price = price;
            _derive();
          }),
        ),
      ),
  ];

  Widget _payment(BuildContext context, String label, {String? help}) => widget.place(
    'amount',
    widget.amountsShown
        ? AmountField(
            key: ValueKey('scheduled-amount ${widget.currency} $_derivations'),
            label: context.t(label),
            currency: widget.currency,
            initialAmount: widget.draft.amount?.amount,
            help: help,
            error: widget.wrong('amount'),
            onChanged: (amount) =>
                widget.onChanged(const {'amount'}, isTyped: true, () => widget.draft.amount = amount),
          )
        : HiddenAmount(
            key: const Key('scheduled-amount-hidden'),
            title: context.t(label),
            amount: widget.draft.amount,
            onShow: widget.onShowAmounts,
          ),
  );

  Future<void> _pickPurchase() async {
    final accountId = widget.draft.accountId;
    if (accountId == null) return;
    final picked = await showAppSheet<CardPurchase>(
      context,
      title: context.t('scheduled.plan.purchase.which'),
      builder: (_) => OwnerGuard(
        isSheet: true,
        child: _Purchases(accountId: accountId, chosen: _plan.purchase?.id),
      ),
    );
    if (picked == null || !mounted) return;
    widget.onChanged(const {'purchase_id'}, () => _plan.purchase = picked);
  }
}

/// A field for a percentage, as people type it.
class PercentField extends StatelessWidget {
  const PercentField({
    super.key,
    required this.controller,
    required this.label,
    required this.onChanged,
    this.help,
    this.error,
  });

  final TextEditingController controller;
  final String label;
  final ValueChanged<String> onChanged;
  final String? help;
  final String? error;

  @override
  Widget build(BuildContext context) => NumberFieldFocus(
    controller: controller,
    child: AppTextField(
      controller: controller,
      label: label,
      help: help,
      error: error,
      keyboardType: const TextInputType.numberWithOptions(decimal: true),
      inputFormatters: const [NumberInputFormatter()],
      onChanged: onChanged,
    ),
  );
}

/// The purchases of a card that can be paid in parts instead, the latest first.
class _Purchases extends ConsumerWidget {
  const _Purchases({required this.accountId, required this.chosen});

  final String accountId;
  final String? chosen;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final provider = cardPurchasesLoaderProvider(accountId);
    void retry() => unawaited(ref.read(provider.notifier).refresh());
    return Loading<transactions.Feed<Transaction>>(
      value: ref.watch(cardPurchasesProvider(accountId)),
      onRetry: retry,
      builder: (context, feed) => Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          if (feed.fromCache) OfflineNotice(onRetry: retry),
          if (feed.items.isNotEmpty)
            AppListCard(
              children: [
                for (final entry in feed.items)
                  RecordRow(
                    key: ValueKey('purchase-${entry.id}'),
                    title: entryTitle(context.strings, entry),
                    lines: [
                      Text(formatIsoDay(context.strings, entry.day), style: AppText.caption),
                      if (entry.id == chosen) StatusText(context.t('common.selected'), color: AppColors.primary),
                    ],
                    amount: MoneyText(entry.amount, style: AppText.rowAmount, sign: MoneySign.none),
                    onTap: () => Navigator.of(context).pop<CardPurchase>((
                      id: entry.id,
                      title: entryTitle(context.strings, entry),
                      day: entry.day,
                      amount: entry.amount,
                    )),
                  ),
              ],
            )
          // The ones that fit may all stand on a later page.
          else if (feed.nextCursor == null && !feed.fromCache)
            EmptyState(message: context.t('scheduled.plan.purchase.none')),
          MoreButton(feed: feed, onMore: ref.read(provider.notifier).loadMore),
        ],
      ),
    );
  }
}
