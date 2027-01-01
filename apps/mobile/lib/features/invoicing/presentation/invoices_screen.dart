import 'dart:async';

import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:lucide_icons_flutter/lucide_icons.dart';
import 'package:material_ui/material_ui.dart';

import '../../../app/app_strings.dart';
import '../../../core/api/api_failure.dart';
import '../../../core/session/session_providers.dart';
import '../../../core/widgets/widgets.dart';
import '../../projects/projects_feature.dart' show MoreButton, isolate, workOwnerProvider;
import '../../transactions/transactions_feature.dart'
    show EyeAction, FilterChips, FilterChoice, LoadError, Loading, OfflineNotice, OwnerGuard, searchPause, todayOnPhone;
import '../domain/invoice.dart';
import 'invoice_form_screen.dart';
import 'invoice_screen.dart';
import 'invoicing_providers.dart';
import 'parts.dart';

/// Opens the invoices, with [show] chosen. It needs `invoicing.view`.
Future<void> openInvoices(BuildContext context, {InvoiceShow show = InvoiceShow.all}) => Navigator.of(context).push(
  MaterialPageRoute<void>(
    builder: (_) => OwnerGuard(child: InvoicesScreen(show: show)),
  ),
);

/// The `invoices` entry of the navigation: what clients still owe and what they paid this month, and every invoice, the
/// newest first. The API searches and filters.
class InvoicesScreen extends ConsumerWidget {
  const InvoicesScreen({super.key, this.show = InvoiceShow.all});

  final InvoiceShow show;

  // Another workspace starts anew: what was searched for in the last one is not carried over.
  @override
  Widget build(BuildContext context, WidgetRef ref) =>
      _Invoices(key: ValueKey(ref.watch(workOwnerProvider)), show: show);
}

class _Invoices extends ConsumerStatefulWidget {
  const _Invoices({super.key, required this.show});

  final InvoiceShow show;

  @override
  ConsumerState<_Invoices> createState() => _InvoicesState();
}

class _InvoicesState extends ConsumerState<_Invoices> {
  final _search = TextEditingController();
  Timer? _typing;
  late InvoiceQuery _query = (show: widget.show, search: '', projectId: null);

  @override
  void dispose() {
    _typing?.cancel();
    _search.dispose();
    super.dispose();
  }

  void _searched(String text) {
    _typing?.cancel();
    _typing = Timer(
      searchPause,
      () => setState(() => _query = (show: _query.show, search: text.trim(), projectId: null)),
    );
  }

  void _showAll() {
    _typing?.cancel();
    _search.clear();
    setState(() => _query = allInvoices);
  }

  void _retry() {
    ref.invalidate(invoiceFeedLoaderProvider(_query));
    if (_query != allInvoices) ref.invalidate(invoiceFeedLoaderProvider(allInvoices));
  }

  Future<void> _refresh() => Future.wait([
    for (final query in {_query, allInvoices}) ref.read(invoiceFeedLoaderProvider(query).notifier).refresh(),
  ]);

  @override
  Widget build(BuildContext context) {
    final feed = ref.watch(invoiceFeedProvider(_query));
    // The totals are those of all invoices, whatever the list shows. This one also makes "All" come back at once.
    final all = ref.watch(invoiceFeedProvider(allInvoices));
    if (!feed.hasValue && feed.error is ForbiddenFailure) {
      return AppPage(
        title: context.t('nav.invoices'),
        children: [LoadError(feed.error!, onRetry: _retry)],
      );
    }
    final canCreate = ref.watch(canProvider('invoicing.create'));
    return AppPage(
      title: context.t('nav.invoices'),
      actions: const [EyeAction()],
      onRefresh: _refresh,
      bottom: canCreate
          ? AppButton(
              key: const Key('invoices-add'),
              label: context.t('invoices.add'),
              icon: LucideIcons.plus,
              onPressed: () => writeInvoice(context),
            )
          : null,
      children: [
        _Totals(all),
        FilterChips(
          label: context.t('invoices.chips.label'),
          children: [
            for (final show in InvoiceShow.values)
              FilterChoice(
                key: ValueKey('invoices-${show.name}'),
                label: context.t('invoices.chips.${show.name}'),
                selected: _query.show == show,
                onTap: () => setState(() => _query = (show: show, search: _query.search, projectId: null)),
              ),
          ],
        ),
        const SizedBox(height: AppSpacing.sm),
        AppTextField(
          key: const Key('invoices-search'),
          controller: _search,
          label: context.t('invoices.search'),
          textInputAction: TextInputAction.search,
          maxLength: 100,
          onChanged: _searched,
        ),
        const SectionGap(),
        Loading<InvoiceFeed>(
          value: feed,
          onRetry: _retry,
          rows: 6,
          builder: (context, feed) => Column(
            crossAxisAlignment: CrossAxisAlignment.stretch,
            children: [
              if (feed.fromCache) OfflineNotice(onRetry: _retry),
              if (feed.items.isEmpty)
                _empty(context, canCreate: canCreate)
              else
                AppListCard(
                  children: [
                    for (final invoice in feed.items)
                      InvoiceRow(
                        key: ValueKey('invoice-${invoice.id}'),
                        invoice: invoice,
                        onTap: () => openInvoice(context, invoice.id),
                      ),
                  ],
                ),
              MoreButton(feed: feed, onMore: () => ref.read(invoiceFeedLoaderProvider(_query).notifier).loadMore()),
            ],
          ),
        ),
      ],
    );
  }

  Widget _empty(BuildContext context, {required bool canCreate}) {
    if (_query == allInvoices) {
      return EmptyState(message: context.t(canCreate ? 'invoices.empty' : 'invoices.empty_viewer'));
    }
    return EmptyState(
      message: _query.search.isEmpty
          ? context.t('invoices.none_here')
          : context.t('invoices.none_match', {'query': isolate(_query.search)}),
      actionLabel: context.t('invoices.show_all'),
      actionIcon: LucideIcons.list,
      onAction: _showAll,
    );
  }
}

/// What clients still owe, how much of it is late, and what they paid this month.
class _Totals extends ConsumerWidget {
  const _Totals(this.all);

  final AsyncValue<InvoiceFeed> all;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final totals = all.value?.totals;
    // After a write they are left out until the API has added again: the tiles stay where they are meanwhile.
    final isComing = ref.watch(invoiceFeedLoaderProvider(allInvoices).select((loaded) => loaded.isLoading));
    if (totals == null && !isComing) return const SizedBox.shrink();
    final month = DateTime.parse(todayOnPhone(ref)).month;
    Widget figure(Money? money, {MoneySign sign = MoneySign.auto, Color color = AppColors.ink}) => money == null
        ? const Padding(
            padding: EdgeInsetsDirectional.symmetric(vertical: AppSpacing.xs),
            child: SkeletonBlock(height: 22, width: 90, radius: AppRadius.nav),
          )
        : MoneyText(
            money,
            sign: sign,
            style: AppText.statFigure.copyWith(color: color),
          );
    final late = totals?.overdue;
    return Padding(
      key: const Key('invoices-totals'),
      padding: const EdgeInsetsDirectional.only(bottom: AppSpacing.section),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          IntrinsicHeight(
            child: Row(
              crossAxisAlignment: CrossAxisAlignment.stretch,
              children: [
                Expanded(
                  child: StatTile(label: context.t('invoices.waiting'), child: figure(totals?.open)),
                ),
                const SizedBox(width: AppSpacing.md),
                Expanded(
                  child: StatTile(
                    label: context.t('invoices.late'),
                    child: figure(late, color: (late?.amount ?? 0) == 0 ? AppColors.ink : AppColors.attention),
                  ),
                ),
              ],
            ),
          ),
          const SizedBox(height: AppSpacing.md),
          StatTile(
            label: context.t('invoices.paid_in', {'month': context.t('invoices.month.$month')}),
            child: figure(
              totals?.paidThisMonth,
              sign: totals?.paidThisMonth.amount == 0 ? MoneySign.auto : MoneySign.incoming,
            ),
          ),
          if (totals != null) ConversionNote(totals),
        ],
      ),
    );
  }
}
