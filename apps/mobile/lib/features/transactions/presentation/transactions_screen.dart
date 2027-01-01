import 'dart:async';

import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:lucide_icons_flutter/lucide_icons.dart';
import 'package:material_ui/material_ui.dart';

import '../../../app/app_strings.dart';
import '../../../core/api/api_failure.dart';
import '../../../core/api/json.dart';
import '../../../core/session/session_providers.dart';
import '../../../core/widgets/widgets.dart';
import '../domain/transaction.dart';
import 'entry_form_screen.dart';
import 'filters.dart';
import 'many_at_once.dart';
import 'parts.dart';
import 'templates_screen.dart';
import 'transaction_screen.dart';
import 'transactions_providers.dart';

/// Opens the list with what [query] asks for already chosen, for the screen of an account, a contact, a category or a
/// tag: `openTransactions(context, TransactionQuery(contact: (id: contact.id, name: contact.name)))`. It needs
/// `transactions.view`.
Future<void> openTransactions(BuildContext context, [TransactionQuery query = const TransactionQuery()]) =>
    Navigator.of(context).push(
      MaterialPageRoute<void>(
        builder: (_) => OwnerGuard(child: TransactionsScreen(query: query)),
      ),
    );

/// The `transactions` entry of the navigation: what was spent, received and moved, by day. The totals come from the API.
class TransactionsScreen extends ConsumerWidget {
  const TransactionsScreen({super.key, this.query = const TransactionQuery()});

  /// What it opens with.
  final TransactionQuery query;

  // Another workspace starts anew: what was searched for in the last one is not carried over.
  @override
  Widget build(BuildContext context, WidgetRef ref) =>
      _Transactions(key: ValueKey(ref.watch(transactionsOwnerProvider)), query: query);
}

class _Transactions extends ConsumerStatefulWidget {
  const _Transactions({super.key, required this.query});

  final TransactionQuery query;

  @override
  ConsumerState<_Transactions> createState() => _TransactionsState();
}

class _TransactionsState extends ConsumerState<_Transactions> {
  final _search = TextEditingController();
  Timer? _typing;
  late TransactionQuery _query = widget.query;

  /// The ids of the rows that are ticked, or null while none are being chosen.
  Set<String>? _chosen;

  /// Why rows were refused when many were changed at once, by id.
  Map<String, String> _refused = const {};
  Object? _manyError;
  bool _busy = false;
  var _once = OnceKey();

  @override
  void dispose() {
    _typing?.cancel();
    _search.dispose();
    super.dispose();
  }

  void _show(TransactionQuery query) {
    if (query == _query) return;
    if (_chosen?.isNotEmpty ?? false) showAppMessage(context, context.t('transactions.many.let_go'));
    setState(() {
      _query = query;
      if (_chosen != null) _chosen = {};
      _refused = const {};
      _manyError = null;
    });
  }

  void _searched(String text) {
    _typing?.cancel();
    _typing = Timer(searchPause, () => _show(_query.searching(text.trim())));
  }

  Future<void> _filter() async {
    final picked = await pickFilters(context, _query);
    // The search may have changed while the sheet was coming up.
    if (picked != null && mounted) _show(picked.searching(_query.search));
  }

  void _clear() => _show(TransactionQuery(search: _query.search));

  void _retry() => ref.invalidate(transactionFeedLoaderProvider(_query));

  // Many at once -------------------------------------------------------------------------------------------------

  void _choose([String? id]) => setState(() => _chosen = {?id});

  void _stopChoosing() => setState(() {
    _chosen = null;
    _refused = const {};
    _manyError = null;
  });

  void _toggle(String id) {
    final chosen = _chosen!;
    if (!chosen.contains(id) && chosen.length >= maxAtOnce) {
      return showAppMessage(context, context.t('transactions.many.limit', {'count': maxAtOnce}));
    }
    setState(() => _chosen = chosen.contains(id) ? ({...chosen}..remove(id)) : {...chosen, id});
  }

  void _chooseAll(List<Transaction> shown) {
    setState(() => _chosen = {for (final entry in shown.take(maxAtOnce)) entry.id});
    if (shown.length > maxAtOnce) {
      showAppMessage(context, context.t('transactions.many.limit', {'count': maxAtOnce}));
    }
  }

  Future<void> _changeMany(List<Transaction> entries) async {
    final Json? change = await askForMany(context, entries);
    if (change == null || !mounted || _chosen == null) return;
    setState(() {
      _busy = true;
      _refused = const {};
      _manyError = null;
    });
    // The answer may come after the user left the list.
    final messages = LateMessages(context);
    final container = ProviderScope.containerOf(context, listen: false);
    final owner = container.read(transactionsOwnerProvider);
    bool isHere() => container.read(transactionsOwnerProvider) == owner;
    try {
      await ref.read(transactionChangesProvider.notifier).changeMany({
        'ids': [for (final entry in entries) entry.id],
        ...change,
      }, once: _once);
      if (mounted) {
        _once = OnceKey();
        setState(() => _busy = false);
        _stopChoosing();
      }
      // The API lets those that need an approval wait, and says so only in the rows.
      final isAll =
          change['action'] != 'post' || await _areRecorded(container, {for (final entry in entries) entry.id});
      if (!isHere()) return;
      messages.say(
        isAll
            ? messages.strings.t('transactions.many.done', {'count': entries.length})
            : messages.strings.t('transactions.many.done_approval'),
      );
    } on ApiFailure catch (failure) {
      // None of it is done twice: a category is only given again, and what is recorded or cancelled stays so.
      _once.forgetIfStuck(failure, container.read(clockProvider)());
      if (!mounted) {
        if (isHere()) messages.say(leftFormMessage(messages.strings, failure, Tried.change));
        return;
      }
      final reasons = asJson(failure.details['errors']);
      setState(() {
        _busy = false;
        _manyError = failure;
        _refused = {
          for (final MapEntry(key: id, :value) in reasons.entries)
            id: refusalMessage(context.strings, asString(asJson(value)['code'])) ?? asString(asJson(value)['message']),
        };
      });
    }
  }

  /// Whether all of [ids] are recorded in the list that is loading again. False too when it does not show them all.
  Future<bool> _areRecorded(ProviderContainer container, Set<String> ids) async {
    final loader = transactionFeedLoaderProvider(_query);
    // It has to stay when the list is left meanwhile.
    final kept = container.listen(loader, (_, _) {});
    try {
      final (:owner, value: feed) = await container.read(loader.future).timeout(const Duration(seconds: 20));
      final recorded = {
        for (final entry in feed.items)
          if (entry.status == TransactionStatus.recorded) entry.id,
      };
      return !feed.fromCache && owner == container.read(transactionsOwnerProvider) && recorded.containsAll(ids);
    } on Exception {
      return false;
    } finally {
      kept.close();
    }
  }

  // ---------------------------------------------------------------------------------------------------------------

  @override
  Widget build(BuildContext context) {
    final feed = ref.watch(transactionFeedProvider(_query));
    if (!feed.hasValue && feed.error is ForbiddenFailure) {
      return AppPage(
        title: context.t('nav.transactions'),
        children: [LoadError(feed.error!, onRetry: _retry)],
      );
    }
    final canCreate = ref.watch(canProvider('transactions.create'));
    final canUpdate = ref.watch(canProvider('transactions.update'));
    final canDelete = ref.watch(canProvider('transactions.delete'));
    final shown = feed.value?.items ?? const <Transaction>[];
    final chosen = _chosen;
    final entries = [...shown.where((entry) => chosen?.contains(entry.id) ?? false)];

    return PopScope(
      canPop: chosen == null,
      onPopInvokedWithResult: (didPop, _) {
        if (!didPop && !_busy) _stopChoosing();
      },
      child: AppPage(
        title: chosen == null
            ? context.t('nav.transactions')
            : context.t('transactions.many.chosen', {'count': entries.length}),
        actions: [
          if (chosen != null)
            Padding(
              padding: const EdgeInsetsDirectional.only(end: AppSpacing.sm),
              child: TextButton(
                key: const Key('many-stop'),
                onPressed: _busy ? null : _stopChoosing,
                child: Text(context.t('common.cancel')),
              ),
            )
          else ...[
            PopupMenuButton<VoidCallback>(
              key: const Key('transactions-more'),
              tooltip: context.t('shell.more'),
              icon: const Icon(LucideIcons.ellipsisVertical),
              onSelected: (open) => open(),
              itemBuilder: (_) => [
                PopupMenuItem(
                  key: const Key('open-templates'),
                  value: () => openTemplates(context),
                  child: Text(context.t('templates.title')),
                ),
                if ((canUpdate || canDelete) && shown.isNotEmpty)
                  PopupMenuItem(
                    key: const Key('many-start'),
                    value: _choose,
                    child: Text(context.t('transactions.many.start')),
                  ),
              ],
            ),
            const EyeAction(),
          ],
        ],
        onRefresh: () => ref.read(transactionFeedLoaderProvider(_query).notifier).refresh(),
        bottom: chosen != null
            ? _manyButtons(context, shown, entries)
            : canCreate
            ? AppButton(
                key: const Key('transactions-add'),
                label: context.t('transactions.add'),
                icon: LucideIcons.plus,
                onPressed: () => addTransaction(
                  context,
                  type: _query.type ?? TransactionType.expense,
                  accountId: _query.account?.id,
                  contact: _query.contact,
                ),
              )
            : null,
        children: [
          AppTextField(
            key: const Key('transactions-search'),
            controller: _search,
            label: context.t('common.search'),
            textInputAction: TextInputAction.search,
            maxLength: 100,
            onChanged: _searched,
          ),
          const SizedBox(height: AppSpacing.md),
          _filters(context),
          if (!canCreate && !canUpdate)
            _note(context.t('transactions.read_only'))
          else if (canUpdate && !ref.watch(canProvider('transactions.manage')))
            _note(context.t('transactions.own_only')),
          const SectionGap(),
          Loading<Feed<Transaction>>(
            value: feed,
            onRetry: _retry,
            rows: 6,
            builder: (context, feed) => _list(context, feed, canCreate: canCreate),
          ),
        ],
      ),
    );
  }

  Widget _filters(BuildContext context) {
    final words = filterWords(context, ref, _query);
    return Column(
      crossAxisAlignment: CrossAxisAlignment.start,
      children: [
        FilterChips(
          label: context.t('transactions.filter'),
          children: [
            for (final type in TransactionType.values)
              FilterChoice(
                key: ValueKey('only-${type.name}'),
                label: typeName(context.strings, type),
                selected: _query.type == type,
                // A second tap brings the others back.
                onTap: () => _show(_of(_query.type == type ? null : type)),
              ),
            FilterChoice(
              key: const Key('transactions-filter'),
              label: context.t('transactions.filter'),
              icon: LucideIcons.slidersHorizontal,
              selected: words.isNotEmpty,
              onTap: _filter,
            ),
          ],
        ),
        if (words.isNotEmpty)
          Padding(
            padding: const EdgeInsetsDirectional.only(top: AppSpacing.md),
            child: Text(words.join(' · '), key: const Key('filter-words'), style: AppText.body),
          ),
        if (_query.isFiltered)
          AppButton(
            key: const Key('filter-clear'),
            label: context.t('transactions.filter.clear'),
            kind: AppButtonKind.text,
            expand: false,
            onPressed: _clear,
          ),
      ],
    );
  }

  /// The same filters for another [type]. A category belongs to one kind only.
  TransactionQuery _of(TransactionType? type) {
    final now = _query;
    final keepsCategory = type == null || type == now.type;
    return TransactionQuery(
      search: now.search,
      type: type,
      account: now.account,
      status: now.status,
      category: keepsCategory ? now.category : null,
      withoutCategory: now.withoutCategory && type != TransactionType.transfer,
      tag: now.tag,
      contact: now.contact,
      project: type == TransactionType.transfer ? null : now.project,
      costCenter: type == TransactionType.transfer ? null : now.costCenter,
      from: now.from,
      to: now.to,
      amount: now.amount,
    );
  }

  Widget _note(String text) => Padding(
    padding: const EdgeInsetsDirectional.only(top: AppSpacing.md),
    child: Text(text, style: AppText.caption),
  );

  Widget _list(BuildContext context, Feed<Transaction> feed, {required bool canCreate}) {
    final today = todayOnPhone(ref);
    final chosen = _chosen;
    final days = <String, List<Transaction>>{};
    for (final entry in feed.items) {
      days.putIfAbsent(entry.day, () => []).add(entry);
    }
    return Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        if (feed.fromCache) OfflineNotice(onRetry: _retry),
        if (feed.totals case final totals? when !totals.isEmpty) ...[
          _Totals(
            totals,
            ofParts:
                _query.category != null ||
                _query.withoutCategory ||
                _query.project != null ||
                _query.costCenter != null,
          ),
          const SectionGap(),
        ],
        if (feed.items.isEmpty)
          EmptyState(
            message: context.t(
              _query.search.isNotEmpty
                  ? 'common.no_match'
                  : _query.isFiltered
                  ? 'transactions.empty_filter'
                  : canCreate
                  ? 'transactions.empty'
                  : 'transactions.empty_read_only',
            ),
          )
        else
          for (final (index, MapEntry(key: day, value: entries)) in days.entries.indexed) ...[
            if (index > 0) const SectionGap(),
            Padding(
              padding: const EdgeInsetsDirectional.only(start: AppSpacing.xs, bottom: AppSpacing.sm),
              child: Semantics(
                header: true,
                child: Text(dayName(context, day, today), style: AppText.status.copyWith(color: AppColors.muted)),
              ),
            ),
            AppListCard(
              children: [
                for (final entry in entries)
                  EntryRow(
                    key: ValueKey('transaction-${entry.id}'),
                    entry: entry,
                    chosen: chosen?.contains(entry.id),
                    problem: _refused[entry.id],
                    onTap: _busy
                        ? null
                        : chosen == null
                        ? () => openTransaction(context, entry.id)
                        : () => _toggle(entry.id),
                    onLongPress:
                        chosen == null &&
                            (ref.watch(canProvider('transactions.update')) ||
                                ref.watch(canProvider('transactions.delete')))
                        ? () => _choose(entry.id)
                        : null,
                  ),
              ],
            ),
          ],
        MoreButton(feed: feed, onMore: () => ref.read(transactionFeedLoaderProvider(_query).notifier).loadMore()),
      ],
    );
  }

  Widget _manyButtons(BuildContext context, List<Transaction> shown, List<Transaction> entries) => Column(
    mainAxisSize: MainAxisSize.min,
    crossAxisAlignment: CrossAxisAlignment.stretch,
    children: [
      TransactionsError(_manyError),
      AppButton(
        key: const Key('many-change'),
        label: context.t('transactions.many.change'),
        loading: _busy,
        onPressed: entries.isEmpty ? null : () => _changeMany(entries),
      ),
      AppButton(
        key: const Key('many-all'),
        label: context.t('transactions.many.all'),
        kind: AppButtonKind.text,
        onPressed: _busy || shown.isEmpty ? null : () => _chooseAll(shown),
      ),
    ],
  );
}

/// The button that brings the next page of [feed], and why the last try failed.
class MoreButton extends StatelessWidget {
  const MoreButton({super.key, required this.feed, required this.onMore});

  final Feed<Object?> feed;
  final VoidCallback onMore;

  @override
  Widget build(BuildContext context) {
    if (feed.nextCursor == null) return const SizedBox.shrink();
    return Padding(
      padding: const EdgeInsetsDirectional.only(top: AppSpacing.lg),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          TransactionsError(feed.moreError, tried: Tried.load),
          AppButton(
            key: const Key('feed-more'),
            label: context.t(feed.moreError == null ? 'common.show_more' : 'common.try_again'),
            kind: AppButtonKind.secondary,
            loading: feed.loadingMore,
            onPressed: onMore,
          ),
        ],
      ),
    );
  }
}

/// What came in, what went out and what is left of it, over all that matches. The API adds it up.
class _Totals extends StatelessWidget {
  const _Totals(this.totals, {required this.ofParts});

  final EntryTotals totals;

  /// The list is narrowed by category, project or what it is a cost of. The API adds up whole transactions then too, a split one with all its lines.
  final bool ofParts;

  @override
  Widget build(BuildContext context) {
    Widget figure(String label, Money money, MoneySign sign) => MergeSemantics(
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Text(context.t(label), style: AppText.caption),
          MoneyText(money, sign: sign),
        ],
      ),
    );
    final figures = [
      figure('transactions.total.in', totals.income, totals.income.amount == 0 ? MoneySign.none : MoneySign.incoming),
      figure('transactions.total.out', totals.expense, MoneySign.none),
      figure('transactions.total.net', totals.net, MoneySign.auto),
    ];
    return LayoutBuilder(
      key: const Key('transactions-totals'),
      builder: (context, constraints) {
        final beside = constraints.maxWidth / MediaQuery.textScalerOf(context).scale(1) >= 300;
        return AppCard(
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [
              if (beside)
                Row(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    for (final (index, each) in figures.indexed) ...[
                      if (index > 0) const SizedBox(width: AppSpacing.md),
                      Expanded(child: each),
                    ],
                  ],
                )
              else
                for (final (index, each) in figures.indexed) ...[
                  if (index > 0) const SizedBox(height: AppSpacing.sm),
                  each,
                ],
              const SizedBox(height: AppSpacing.xs),
              Text(context.t('transactions.total.help'), style: AppText.caption),
              if (ofParts) Text(context.t('transactions.total.split'), style: AppText.caption),
            ],
          ),
        );
      },
    );
  }
}
