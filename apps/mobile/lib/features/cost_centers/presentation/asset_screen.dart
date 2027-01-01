import 'dart:async';

import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:lucide_icons_flutter/lucide_icons.dart';
import 'package:material_ui/material_ui.dart';

import '../../../app/app_strings.dart';
import '../../../core/api/api_failure.dart';
import '../../../core/session/session_providers.dart';
import '../../../core/widgets/widgets.dart';
import '../../holdings/holdings_feature.dart' show WritingState, openOwned;
import '../../projects/projects_feature.dart' show Loaded, TileGrid, WorkProgress, isolate, percentOf;
import '../../transactions/transactions_feature.dart'
    show
        EyeAction,
        Loading,
        OfflineNotice,
        TransactionQuery,
        TransactionStatus,
        TransactionType,
        addTransaction,
        openTransactions;
import '../domain/cost_center.dart';
import 'asset_form_screen.dart';
import 'asset_reminders.dart';
import 'asset_words.dart';
import 'assets_screen.dart';
import 'cost_centers_providers.dart';
import 'log_form_screen.dart';
import 'logs_screen.dart';
import 'parts.dart';

/// Opens the page of the car, or of the other thing, [id]. It needs `cost_centers.view`.
Future<void> openAsset(BuildContext context, String id) => openOwned<void>(context, AssetScreen(id));

/// A car, or anything else with running costs: what it cost this year and for what, what to remember, and its fuel.
/// Whoever may not see transactions gets the rest without the money.
class AssetScreen extends ConsumerStatefulWidget {
  const AssetScreen(this.id, {super.key, this.isAlone = false});

  final String id;

  /// The only one there is: it stands in the place of the list, so what that offers is here.
  final bool isAlone;

  @override
  ConsumerState<AssetScreen> createState() => _AssetScreenState();
}

class _AssetScreenState extends ConsumerState<AssetScreen> with WritingState {
  /// The page while it is deleted or put away: it stays on the screen until the screen is closed.
  AssetPage? _leaving;

  @override
  Map<String, String> get codes => costCenterCodes;

  Future<void> _refresh() => ref.read(assetPageLoaderProvider(widget.id).notifier).refresh();

  /// Where it stands in the place of the list, the list itself takes over.
  void _close() => widget.isAlone ? setState(() => _leaving = null) : closePage<void>(context);

  void _restore(CostCenter one) => send(
    () => ref.read(costCenterChangesProvider.notifier).save(one.id, {'is_archived': false}),
    at: 'restore',
    isForm: false,
    done: (strings, _) => strings.t('cost_centers.archive.restored'),
  );

  Future<void> _archive(AssetPage page) async {
    final one = page.one;
    final confirmed = await showAppConfirm(
      context,
      title: context.t('cost_centers.archive.ask', {'name': isolate(one.name)}),
      message: context.t('cost_centers.archive.text'),
      confirmLabel: context.t('cost_centers.archive.action'),
    );
    if (!confirmed || !mounted) return;
    await send(
      () => ref.read(costCenterChangesProvider.notifier).save(one.id, {'is_archived': true}),
      at: 'archive',
      isForm: false,
      done: (strings, _) => strings.t('cost_centers.archive.done'),
      then: (_) => _close(),
    );
  }

  Future<void> _delete(AssetPage page) async {
    final one = page.one;
    final confirmed = await showAppConfirm(
      context,
      title: context.t('cost_centers.remove.ask', {'name': isolate(one.name)}),
      message: context.t('cost_centers.remove.text'),
      confirmLabel: context.t('cost_centers.delete'),
      danger: true,
    );
    if (!confirmed || !mounted) return;
    _leaving = page;
    await send(
      () => ref.read(costCenterChangesProvider.notifier).delete(one.id),
      at: 'delete',
      isForm: false,
      done: (strings, _) => strings.t('cost_centers.remove.done'),
      then: (_) => _close(),
      refused: (_) => setState(() => _leaving = null),
    );
  }

  @override
  Widget build(BuildContext context) {
    ref.listen(assetPageProvider(widget.id), (before, now) {
      // Deleted by somebody else: the lists behind this page still name it.
      if (now.error is NotFoundFailure && before?.error is! NotFoundFailure) {
        // Not while the providers are at it: the same answer may be loading the lists again right now.
        scheduleMicrotask(() {
          // Every list was told when it was deleted here.
          if (mounted && ref.read(costCenterChangesProvider)?.goneId != widget.id) {
            ref.read(costCenterChangesProvider.notifier).gone(widget.id);
          }
        });
      }
    });
    final now = ref.watch(assetPageProvider(widget.id));
    final loaded = _leaving == null ? now : AsyncData((value: _leaving!, stale: false));
    final page = loaded.value?.value;
    return AppPage(
      title: page?.one.name ?? context.t('cost_centers.title'),
      onRefresh: _refresh,
      actions: [if (page?.costs != null) const EyeAction()],
      // Nothing is recorded from an answer that may be out of date.
      bottom: page == null || loaded.value!.stale ? null : _actions(context, page),
      children: [
        if (loaded.error is NotFoundFailure)
          EmptyState(message: context.t('cost_centers.gone'))
        else
          Loading<Loaded<AssetPage>>(
            value: loaded,
            onRetry: () => ref.invalidate(assetPageLoaderProvider(widget.id)),
            builder: (context, loaded) => Column(
              crossAxisAlignment: CrossAxisAlignment.stretch,
              children: _content(context, loaded.value, stale: loaded.stale),
            ),
          ),
      ],
    );
  }

  Widget? _actions(BuildContext context, AssetPage page) {
    final one = page.one;
    if (one.isArchived) return null;
    final mayLog = page.hasFuel && ref.watch(canProvider('cost_centers.create'));
    final maySpend = ref.watch(maySpendOnItProvider);
    final buttons = [
      if (mayLog)
        AppButton(
          key: const Key('asset-log'),
          label: context.t('cost_centers.log.action'),
          icon: LucideIcons.fuel,
          onPressed: busy == null ? () => addLog(context, one, wasFull: page.fuel.firstOrNull?.isFull ?? true) : null,
        ),
      if (maySpend)
        AppButton(
          key: const Key('asset-cost'),
          label: context.t(mayLog ? 'cost_centers.other_cost' : 'cost_centers.add_cost'),
          icon: LucideIcons.plus,
          kind: mayLog ? AppButtonKind.secondary : AppButtonKind.primary,
          onPressed: busy == null ? () => addTransaction(context, costCenter: one.id) : null,
        ),
    ];
    return switch (buttons) {
      [] => null,
      [final only] => only,
      _ => LayoutBuilder(
        builder: (context, constraints) => constraints.maxWidth / MediaQuery.textScalerOf(context).scale(1) < 320
            ? Column(mainAxisSize: MainAxisSize.min, spacing: AppSpacing.sm, children: buttons)
            : Row(
                spacing: AppSpacing.sm,
                children: [
                  Expanded(flex: 4, child: buttons.first),
                  Expanded(flex: 3, child: buttons.last),
                ],
              ),
      ),
    };
  }

  List<Widget> _content(BuildContext context, AssetPage page, {required bool stale}) {
    final words = AssetWords.of(context, ref);
    final AssetPage(:one, :costs, :fuel, :hasFuel) = page;
    final canUpdate = one.canUpdate && !stale;
    final canDelete = one.canDelete && !stale;
    final canCreate = ref.watch(canProvider('cost_centers.create'));
    return [
      if (stale) OfflineNotice(onRetry: () => unawaited(_refresh())),
      if (one.about.isNotEmpty) ...[
        Text(one.about, style: AppText.body.copyWith(color: AppColors.muted)),
        const SectionGap(factor: 0.5),
      ],
      if (one.isArchived) ...[
        NoticeCard(
          key: const Key('asset-archived'),
          icon: LucideIcons.archive,
          message: context.t('cost_centers.archive.is'),
        ),
        if (canUpdate) ...[
          const SizedBox(height: AppSpacing.sm),
          AppButton(
            key: const Key('asset-restore'),
            label: context.t('cost_centers.archive.restore'),
            kind: AppButtonKind.secondary,
            loading: busy == 'restore',
            onPressed: busy == null ? () => _restore(one) : null,
          ),
          problemAt('restore'),
        ],
        const SectionGap(),
      ],
      if (costs != null) ...[_Hero(costs, words, hasFuel: hasFuel), const SectionGap()],
      if (hasFuel) ...[_tiles(context, one, costs, words), const SectionGap(factor: 1.5)],
      AssetReminderList(page, isStale: stale),
      if (hasFuel) ...[
        const SectionGap(factor: 1.5),
        SectionTitle(
          title: context.t('cost_centers.log.title'),
          actionLabel: fuel.isNotEmpty || one.odometer != null ? context.t('cost_centers.see_all') : null,
          onAction: () => openLogs(context, one.id),
        ),
        const SizedBox(height: AppSpacing.sm),
        if (fuel.isEmpty)
          Text(context.t('cost_centers.log.empty'), style: AppText.body.copyWith(color: AppColors.muted))
        else
          AppListCard(
            key: const Key('asset-fuel'),
            children: [
              for (final log in fuel)
                LogRow(
                  log,
                  key: ValueKey('log-${log.id}'),
                  onTap: !stale && (log.canUpdate || log.canDelete) ? () => openLog(context, one, log) : null,
                ),
            ],
          ),
      ],
      if (costs != null) ...[const SectionGap(factor: 1.5), _WhereItWent(one, costs)],
      const SectionGap(factor: 1.5),
      if (canUpdate)
        AppButton(
          key: const Key('asset-edit'),
          label: context.t('cost_centers.edit'),
          kind: AppButtonKind.secondary,
          icon: LucideIcons.pencil,
          onPressed: busy == null ? () => changeCostCenter(context, one) : null,
        ),
      if (canUpdate && !one.isArchived) ...[
        const SizedBox(height: AppSpacing.sm),
        AppButton(
          key: const Key('asset-archive'),
          label: context.t('cost_centers.archive.action'),
          kind: AppButtonKind.secondary,
          icon: LucideIcons.archive,
          loading: busy == 'archive',
          onPressed: busy == null ? () => _archive(page) : null,
        ),
        problemAt('archive'),
      ],
      if (canDelete) ...[
        const SizedBox(height: AppSpacing.sm),
        AppButton(
          key: const Key('asset-delete'),
          label: context.t('cost_centers.delete'),
          kind: AppButtonKind.danger,
          icon: LucideIcons.trash2,
          loading: busy == 'delete',
          onPressed: busy == null ? () => _delete(page) : null,
        ),
        problemAt('delete'),
      ],
      if (widget.isAlone) ...[
        if (canCreate) ...[
          const SizedBox(height: AppSpacing.md),
          Align(
            alignment: AlignmentDirectional.centerStart,
            child: AppButton(
              key: const Key('assets-add'),
              label: context.t('cost_centers.add_another'),
              kind: AppButtonKind.text,
              icon: LucideIcons.plus,
              expand: false,
              onPressed: () => addCostCenter(context),
            ),
          ),
        ],
        const ArchiveLink(),
      ],
    ];
  }

  Widget _tiles(BuildContext context, CostCenter one, AssetCosts? costs, AssetWords words) {
    Widget tile(String name, String label, Widget child) => MergeSemantics(
      key: Key('tile-$name'),
      child: StatTile(label: context.t(label), child: child),
    );
    Widget gap(FuelGap? gap) => Text(
      context.t(gap == null ? 'cost_centers.fuel.no_odometer' : 'cost_centers.fuel.missing.${gap.api}'),
      style: AppText.caption,
    );
    return TileGrid(
      children: [
        if (costs != null) ...[
          tile('per-100', 'cost_centers.fuel.per_100', switch (costs.litresPer100) {
            final litres? => Text(words.litres(litres), style: AppText.statFigure),
            null => gap(costs.litresGap ?? FuelGap.tooFewFullTanks),
          }),
          tile('per-km', 'cost_centers.fuel.per_km', switch (costs.perKm) {
            final amount? => MoneyText(amount, style: AppText.statFigure),
            null => gap(costs.perKmGap ?? FuelGap.tooFewFullTanks),
          }),
        ],
        tile('odometer', 'cost_centers.odometer', switch (one.odometer) {
          final odometer? => Text(words.km(odometer.value), style: AppText.statFigure),
          null => gap(null),
        }),
      ],
    );
  }
}

/// What it cost this year, and what that is a month.
class _Hero extends StatelessWidget {
  const _Hero(this.costs, this.words, {required this.hasFuel});

  final AssetCosts costs;
  final AssetWords words;
  final bool hasFuel;

  @override
  Widget build(BuildContext context) {
    final kind = hasFuel ? 'car' : 'other';
    return MergeSemantics(
      child: Column(
        key: const Key('asset-cost-hero'),
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Text(context.t('cost_centers.cost.title.$kind'), style: AppText.heroLabel),
          MoneyText(costs.cost, style: AppText.heroFigure),
          Text(
            costs.cost.amount == 0
                ? context.t('cost_centers.cost.none')
                : switch (costs.perMonth) {
                    final average? => context.t('cost_centers.cost.each_month.$kind', {
                      'amount': words.roundMoney(average),
                    }),
                    // Without a whole month behind it there is no average.
                    null => context.t('cost_centers.cost.this_month.$kind'),
                  },
            style: AppText.body.copyWith(color: AppColors.muted),
          ),
        ],
      ),
    );
  }
}

/// The costs by category, the largest first, each with a bar beside that one.
class _WhereItWent extends StatelessWidget {
  const _WhereItWent(this.one, this.costs);

  final CostCenter one;
  final AssetCosts costs;

  @override
  Widget build(BuildContext context) {
    final AssetCosts(:categories, :from, :to) = costs;
    final largest = categories.firstOrNull?.amount.amount ?? 0;
    return Column(
      key: const Key('asset-categories'),
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        SectionTitle(
          title: context.t('cost_centers.cost.where'),
          actionLabel: categories.isEmpty ? null : context.t('cost_centers.see_all'),
          onAction: () => openTransactions(
            context,
            TransactionQuery(
              costCenter: (id: one.id, name: one.name),
              type: TransactionType.expense,
              status: TransactionStatus.recorded,
              from: from,
              to: to,
            ),
          ),
        ),
        const SizedBox(height: AppSpacing.sm),
        if (categories.isEmpty)
          Text(context.t('cost_centers.cost.where_empty'), style: AppText.body.copyWith(color: AppColors.muted))
        else
          AppCard(
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.stretch,
              spacing: AppSpacing.md,
              children: [
                for (final (:id, :name, :amount) in categories)
                  MergeSemantics(
                    key: ValueKey('cost-${id ?? 'none'}'),
                    child: Column(
                      crossAxisAlignment: CrossAxisAlignment.stretch,
                      spacing: 6,
                      children: [
                        Wrap(
                          alignment: WrapAlignment.spaceBetween,
                          crossAxisAlignment: WrapCrossAlignment.center,
                          spacing: AppSpacing.md,
                          children: [
                            Text(name ?? context.t('cost_centers.no_category'), style: AppText.body),
                            MoneyText(amount),
                          ],
                        ),
                        WorkProgress(percentOf(amount.amount, largest), color: AppColors.primary),
                      ],
                    ),
                  ),
              ],
            ),
          ),
      ],
    );
  }
}
