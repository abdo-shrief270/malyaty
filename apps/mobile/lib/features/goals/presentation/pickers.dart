import 'dart:async';

import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:lucide_icons_flutter/lucide_icons.dart';
import 'package:material_ui/material_ui.dart';

import '../../../app/app_strings.dart';
import '../../../core/widgets/widgets.dart';
import '../../projects/projects_feature.dart' show ChosenMark, MoreButton, WorkFeed, isolate;
import '../../transactions/transactions_feature.dart'
    show EntryRow, Loading, OfflineNotice, OwnerGuard, RoundIcon, Transaction, searchPause;
import '../domain/goal.dart';
import 'goals_providers.dart';
import 'parts.dart';

/// Picks one of the goals that still take money, in a sheet. Returns null when it was closed without a choice.
Future<Goal?> pickGoal(BuildContext context, {String? currentId}) => showAppSheet<Goal>(
  context,
  title: context.t('goals.put.choose'),
  builder: (_) => OwnerGuard(isSheet: true, child: _GoalPicker(currentId)),
);

class _GoalPicker extends ConsumerWidget {
  const _GoalPicker(this.currentId);

  final String? currentId;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final loader = goalFeedLoaderProvider(GoalShow.current);
    return Loading<WorkFeed<Goal>>(
      value: ref.watch(goalFeedProvider(GoalShow.current)),
      onRetry: () => ref.invalidate(loader),
      builder: (context, feed) => Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          AppListCard(
            children: [
              for (final goal in feed.items.where((goal) => goal.takesMoney))
                AppListRow(
                  key: ValueKey('pick-goal-${goal.id}'),
                  leading: const RoundIcon(LucideIcons.target),
                  title: goal.name,
                  caption: goalHint(context, ref, goal),
                  trailing: goal.id == currentId ? const ChosenMark() : null,
                  onTap: () => Navigator.of(context).pop(goal),
                ),
            ],
          ),
          MoreButton(feed: feed, onMore: ref.read(loader.notifier).loadMore),
        ],
      ),
    );
  }
}

/// The transaction money for a goal moved with, as the form needs it.
typedef MovedMoney = ({String id, String name, Money amount, String day});

/// Picks the transaction money for a goal moved with: recorded, in a shared account, in [currency]. Returns null when the
/// sheet was closed without a choice. It needs `transactions.view`.
Future<MovedMoney?> pickMovedMoney(BuildContext context, {required String currency, String? currentId}) =>
    showModalBottomSheet<MovedMoney>(
      context: context,
      isScrollControlled: true,
      useSafeArea: true,
      builder: (_) => OwnerGuard(
        isSheet: true,
        child: _MovedPicker(currency: currency, currentId: currentId),
      ),
    );

class _MovedPicker extends ConsumerStatefulWidget {
  const _MovedPicker({required this.currency, required this.currentId});

  final String currency;
  final String? currentId;

  @override
  ConsumerState<_MovedPicker> createState() => _MovedPickerState();
}

class _MovedPickerState extends ConsumerState<_MovedPicker> {
  final _search = TextEditingController();
  Timer? _typing;

  /// What the API is asked for: the text of the field once the typing pauses. Each text has its own answer, so a late
  /// one never stands under another text.
  String _query = '';

  MovedQuery get _asked => (currency: widget.currency, search: _query);

  @override
  void dispose() {
    _typing?.cancel();
    _search.dispose();
    super.dispose();
  }

  void _searched(String text) {
    _typing?.cancel();
    _typing = Timer(searchPause, () => setState(() => _query = text.trim()));
  }

  String _name(Transaction one) =>
      [
        one.description?.trim(),
        ...one.categories.map((category) => category.name),
        one.contact?.name,
      ].where((name) => name != null && name.isNotEmpty).firstOrNull ??
      context.t('transactions.type.${one.type.name}');

  @override
  Widget build(BuildContext context) {
    const gutter = AppSpacing.gutter;
    return Padding(
      padding: EdgeInsetsDirectional.only(bottom: MediaQuery.viewInsetsOf(context).bottom),
      child: SizedBox(
        height: MediaQuery.sizeOf(context).height * 0.9,
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            Padding(
              padding: const EdgeInsetsDirectional.symmetric(horizontal: gutter),
              child: Semantics(
                header: true,
                child: Text(context.t('goals.transaction.title'), style: AppText.sectionTitle),
              ),
            ),
            Padding(
              padding: const EdgeInsetsDirectional.fromSTEB(gutter, AppSpacing.sm, gutter, AppSpacing.sm),
              child: AppTextField(
                key: const Key('moved-search'),
                controller: _search,
                label: context.t('common.search'),
                textInputAction: TextInputAction.search,
                maxLength: 100,
                onChanged: _searched,
              ),
            ),
            Expanded(
              child: ListView(
                padding: const EdgeInsetsDirectional.only(bottom: AppSpacing.lg),
                children: _rows(context),
              ),
            ),
          ],
        ),
      ),
    );
  }

  List<Widget> _rows(BuildContext context) {
    final asked = _asked;
    final loader = movedFeedLoaderProvider(asked);
    Widget inset(Widget child) => Padding(
      padding: const EdgeInsetsDirectional.symmetric(horizontal: AppSpacing.gutter),
      child: child,
    );
    final loaded = ref.watch(movedFeedProvider(asked));
    final feed = loaded.value;
    void retry() => ref.invalidate(loader);
    if (feed == null) {
      return [inset(Loading(value: loaded, onRetry: retry, rows: 5, builder: (_, _) => const SizedBox.shrink()))];
    }
    return [
      if (feed.fromCache) inset(OfflineNotice(onRetry: retry)),
      for (final one in feed.items)
        EntryRow(
          key: ValueKey('moved-${one.id}'),
          entry: one,
          withDay: true,
          onTap: () => Navigator.of(context).pop((id: one.id, name: _name(one), amount: one.amount, day: one.day)),
        ),
      if (feed.items.isEmpty)
        inset(
          EmptyState(
            message: asked.search.isEmpty
                ? context.t('goals.transaction.empty')
                : context.t('goals.transaction.none_match', {'query': isolate(asked.search)}),
          ),
        ),
      inset(MoreButton(feed: feed, onMore: ref.read(loader.notifier).loadMore)),
    ];
  }
}
