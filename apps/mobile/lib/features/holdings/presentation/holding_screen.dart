import 'dart:async';

import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:lucide_icons_flutter/lucide_icons.dart';
import 'package:material_ui/material_ui.dart';

import '../../../app/app_strings.dart';
import '../../../core/api/api_failure.dart';
import '../../../core/session/session_providers.dart';
import '../../../core/widgets/widgets.dart';
import '../../projects/projects_feature.dart' show Loaded, MoreButton, TileGrid, WorkFeed, isolate;
import '../../transactions/transactions_feature.dart'
    show EyeAction, Loading, OfflineNotice, PrivateNote, TransactionType, addTransaction;
import '../domain/holding.dart';
import 'holding_form_screen.dart';
import 'holding_payouts.dart';
import 'holding_words.dart';
import 'holdings_providers.dart';
import 'parts.dart';
import 'price_form_screen.dart';
import 'saving.dart';
import 'value_form_screen.dart';
import 'worth_chart.dart';

/// Opens the page of the holding [id]. It needs `holdings.view`.
Future<void> openHolding(BuildContext context, String id) => openOwned<void>(context, _HoldingScreen(id));

/// One thing that is owned: what it is worth and why, how that went, what it pays, and what can be done with it.
class _HoldingScreen extends ConsumerStatefulWidget {
  const _HoldingScreen(this.id);

  final String id;

  @override
  ConsumerState<_HoldingScreen> createState() => _HoldingScreenState();
}

class _HoldingScreenState extends ConsumerState<_HoldingScreen> with WritingState {
  /// The holding while it is deleted: it stays on the screen until the screen is closed.
  Holding? _leaving;

  @override
  Map<String, String> get codes => holdingCodes;

  Future<void> _refresh() => Future.wait([
    ref.read(holdingLoaderProvider(widget.id).notifier).refresh(),
    if (ref.read(holdingProvider(widget.id)).value?.value.type != HoldingType.gold)
      ref.read(valuationFeedLoaderProvider(widget.id).notifier).refresh(),
  ]);

  void _restore(Holding holding) => send(
    () => ref.read(holdingChangesProvider.notifier).save(holding.id, {'is_archived': false}),
    at: 'restore',
    isForm: false,
    done: (strings, _) => strings.t('worth.end.restored'),
  );

  Future<void> _delete(Holding holding) async {
    final confirmed = await showAppConfirm(
      context,
      title: context.t('worth.remove.ask', {'name': isolate(holding.name)}),
      message: context.t('worth.remove.text'),
      confirmLabel: context.t('worth.remove.action'),
      danger: true,
    );
    if (!confirmed || !mounted) return;
    _leaving = holding;
    await send(
      () => ref.read(holdingChangesProvider.notifier).delete(holding.id),
      at: 'delete',
      isForm: false,
      done: (strings, _) => strings.t('worth.remove.done'),
      then: (_) => closePage<void>(context),
      refused: (_) => setState(() => _leaving = null),
    );
  }

  @override
  Widget build(BuildContext context) {
    ref.listen(holdingProvider(widget.id), (before, now) {
      // Deleted or made private by somebody else: the lists behind this page still name it.
      if (now.error is NotFoundFailure && before?.error is! NotFoundFailure) {
        // Not while the providers are at it: the same answer may be loading the lists again right now.
        scheduleMicrotask(() {
          // Every list was told when it was deleted here.
          if (mounted && ref.read(holdingChangesProvider)?.goneId != widget.id) {
            ref.read(holdingChangesProvider.notifier).gone(widget.id);
          }
        });
      }
    });
    final now = ref.watch(holdingProvider(widget.id));
    final loaded = _leaving == null ? now : AsyncData((value: _leaving!, stale: false));
    final holding = loaded.value?.value;
    final mayValue = holding != null && !loaded.value!.stale && holding.canUpdate && holding.type != HoldingType.gold;
    return AppPage(
      title: holding?.name ?? context.t('worth.title'),
      onRefresh: _refresh,
      actions: [if (holding != null) const EyeAction()],
      bottom: mayValue
          ? AppButton(
              key: const Key('holding-value'),
              label: context.t('worth.value.action'),
              icon: LucideIcons.pencil,
              onPressed: busy == null ? () => valueHolding(context, holding) : null,
            )
          : null,
      children: [
        if (loaded.error is NotFoundFailure)
          EmptyState(message: context.t('worth.gone'))
        else
          Loading<Loaded<Holding>>(
            value: loaded,
            onRetry: () => ref.invalidate(holdingLoaderProvider(widget.id)),
            builder: (context, loaded) => Column(
              crossAxisAlignment: CrossAxisAlignment.stretch,
              children: _content(context, loaded.value, stale: loaded.stale),
            ),
          ),
      ],
    );
  }

  List<Widget> _content(BuildContext context, Holding holding, {required bool stale}) {
    final words = HoldingWords.of(context, ref);
    final Holding(:type, :worth, :paid, :since, :rate) = holding;
    // Nothing is changed from an answer that may be out of date.
    final canUpdate = holding.canUpdate && !stale;
    return [
      if (stale) OfflineNotice(onRetry: () => unawaited(_refresh())),
      if (holding.isArchived) ...[_ended(context, holding, words, canUpdate: canUpdate), const SectionGap()],
      MergeSemantics(
        child: Column(
          key: const Key('holding-worth'),
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            Text(context.t(holding.isArchived ? 'worth.last_worth' : 'worth.form.today'), style: AppText.heroLabel),
            if (worth.amount case final amount?)
              MoneyText(amount, style: AppText.heroFigure)
            else
              Text(context.t('worth.price.unknown_gold'), style: AppText.body),
            if ((worth.amount, worth.base) case (final amount?, final base?) when base.currency != amount.currency)
              AboutMoney(base),
            if (!holding.isArchived) Text(words.about(holding), style: AppText.body.copyWith(color: AppColors.muted)),
            if (holding.isPrivate) const PrivateNote(),
          ],
        ),
      ),
      if (paid != null || since != null || rate != null) ...[
        const SectionGap(),
        TileGrid(
          key: const Key('holding-tiles'),
          children: [
            if (paid != null)
              _tile(type.isSavings ? 'worth.put' : 'worth.paid', MoneyText(paid, style: AppText.statFigure)),
            if (since != null)
              _tile(type.isSavings ? 'worth.started' : 'worth.bought', Text(words.day(since), style: AppText.rowTitle)),
            if (rate != null)
              _tile('worth.rate', Text('$rate%', style: AppText.statFigure, textDirection: TextDirection.ltr)),
          ],
        ),
      ],
      if (type.isSavings && (holding.payout != null || !holding.isArchived)) ...[
        const SectionGap(factor: 1.5),
        HoldingPayouts(holding, canUpdate: canUpdate),
      ],
      const SectionGap(factor: 1.5),
      if (type == HoldingType.gold) _GoldPrice(holding) else _Valuations(holding),
      const SectionGap(factor: 1.5),
      if (canUpdate) ...[
        AppButton(
          key: const Key('holding-edit'),
          label: context.t('worth.form.edit_title'),
          kind: AppButtonKind.secondary,
          icon: LucideIcons.pencil,
          onPressed: busy == null ? () => changeHolding(context, holding) : null,
        ),
        if (!holding.isArchived) ...[
          const SizedBox(height: AppSpacing.sm),
          AppButton(
            key: const Key('holding-end'),
            label: context.t('worth.end.action'),
            kind: AppButtonKind.secondary,
            icon: LucideIcons.archive,
            onPressed: busy == null ? () => endHolding(context, holding) : null,
          ),
        ],
      ],
      if (holding.canDelete && !stale) ...[
        const SizedBox(height: AppSpacing.sm),
        AppButton(
          key: const Key('holding-delete'),
          label: context.t('worth.remove.action'),
          kind: AppButtonKind.danger,
          icon: LucideIcons.trash2,
          loading: busy == 'delete',
          onPressed: busy == null ? () => _delete(holding) : null,
        ),
        problemAt('delete'),
      ],
    ];
  }

  Widget _tile(String label, Widget child) => MergeSemantics(
    child: StatTile(label: context.t(label), child: child),
  );

  /// It was sold or came to its end: what it brought is recorded apart, and it can come back.
  Widget _ended(BuildContext context, Holding holding, HoldingWords words, {required bool canUpdate}) {
    final mayRecord = ref.watch(canProvider('transactions.create'));
    return Column(
      key: const Key('holding-ended'),
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        NoticeCard(
          icon: LucideIcons.archive,
          message: [
            holding.endedOn == null
                ? context.t('worth.ended')
                : context.t('worth.end.is', {'date': words.day(holding.endedOn!)}),
            if (mayRecord) context.t('worth.end.note_income'),
          ].join(' '),
          actionLabel: mayRecord ? context.t('worth.end.to_income') : null,
          onAction: mayRecord ? () => addTransaction(context, type: TransactionType.income) : null,
        ),
        if (canUpdate) ...[
          const SizedBox(height: AppSpacing.sm),
          AppButton(
            key: const Key('holding-end-day'),
            label: context.t('worth.end.change_day'),
            kind: AppButtonKind.secondary,
            onPressed: busy == null ? () => endHolding(context, holding) : null,
          ),
          const SizedBox(height: AppSpacing.sm),
          AppButton(
            key: const Key('holding-restore'),
            label: context.t('worth.end.restore'),
            kind: AppButtonKind.secondary,
            loading: busy == 'restore',
            onPressed: busy == null ? () => _restore(holding) : null,
          ),
          problemAt('restore'),
        ],
      ],
    );
  }
}

/// What a gram of this gold costs, where the price comes from, and one's own instead.
class _GoldPrice extends ConsumerWidget {
  const _GoldPrice(this.holding);

  final Holding holding;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final words = HoldingWords.of(context, ref);
    final Holding(:grams, :paid, worth: HoldingWorth(:amount, :perGram, :day)) = holding;
    final karat = holding.karat ?? 21;
    final price = priceOf(ref.watch(metalPricesProvider).value, Metal.gold, karat);
    final more = amount == null || paid == null || paid.currency != amount.currency ? 0 : amount.amount - paid.amount;
    return Column(
      key: const Key('gold-price'),
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        SectionTitle(title: context.t('worth.price.title')),
        const SizedBox(height: AppSpacing.sm),
        AppCard(
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [
              Text(
                perGram == null || grams == null
                    ? context.t('worth.price.unknown_gold')
                    : words.reckoned(grams, karat, perGram, day),
                style: AppText.body,
              ),
              if (more != 0)
                Text(
                  context.t(more > 0 ? 'worth.price.more_than_paid' : 'worth.price.less_than_paid', {
                    'amount': words.money(Money(more.abs(), paid!.currency)),
                  }),
                  key: const Key('since-bought'),
                  style: AppText.body,
                ),
              if (price?.perGram != null) ...[
                const SizedBox(height: AppSpacing.sm),
                Text(context.t(price!.isOwn ? 'worth.price.is_own' : 'worth.price.is_world'), style: AppText.caption),
              ],
              if (ref.watch(canProvider('holdings.manage')))
                AppButton(
                  key: const Key('type-price'),
                  label: context.t('worth.price.type'),
                  kind: AppButtonKind.text,
                  expand: false,
                  onPressed: () => typeMetalPrice(context, karat: karat),
                ),
            ],
          ),
        ),
      ],
    );
  }
}

/// What something was worth by the estimates that were typed: a line, and under it every one of them, the latest day first.
class _Valuations extends ConsumerWidget {
  const _Valuations(this.holding);

  final Holding holding;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final provider = valuationFeedLoaderProvider(holding.id);
    return Column(
      key: const Key('valuations'),
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        SectionTitle(title: context.t('worth.estimates.title')),
        const SizedBox(height: AppSpacing.sm),
        Loading<WorkFeed<HoldingValuation>>(
          value: ref.watch(valuationFeedProvider(holding.id)),
          rows: 2,
          onRetry: () => ref.invalidate(provider),
          builder: (context, feed) => Column(
            crossAxisAlignment: CrossAxisAlignment.stretch,
            children: [
              if (feed.items.isEmpty)
                Text(context.t('worth.estimates.empty'), style: AppText.body.copyWith(color: AppColors.muted)),
              if (feed.items.length > 1) ...[
                AppCard(
                  child: WorthChart(
                    points: [for (final one in feed.items.reversed) (day: one.day, amount: one.amount.amount)],
                    currency: holding.currency,
                    label: context.t('worth.estimates.label'),
                  ),
                ),
                const SizedBox(height: AppSpacing.md),
              ],
              if (feed.items.isNotEmpty)
                AppListCard(
                  children: [
                    for (final one in feed.items)
                      WorthRow(
                        key: ValueKey('valuation-${one.id}'),
                        name: formatIsoDay(context.strings, one.day),
                        amount: one.amount,
                      ),
                  ],
                ),
              MoreButton(feed: feed, onMore: ref.read(provider.notifier).loadMore),
            ],
          ),
        ),
      ],
    );
  }
}
