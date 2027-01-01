import 'dart:async';

import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:lucide_icons_flutter/lucide_icons.dart';
import 'package:material_ui/material_ui.dart';

import '../../../app/app_strings.dart';
import '../../../core/api/api_failure.dart';
import '../../../core/money/money_formatter.dart';
import '../../../core/session/session_providers.dart';
import '../../../core/widgets/widgets.dart';
import '../../goals/goals_feature.dart' show monthName;
import '../../projects/projects_feature.dart'
    show MoreButton, WorkFeed, WorkProgress, counted, isolate, percentOf, workOwnerProvider;
import '../../scheduled/scheduled_feature.dart'
    show
        ScheduledItem,
        ScheduledStatus,
        cardInstalmentsLoaderProvider,
        cardInstalmentsProvider,
        openScheduledItem,
        progressWords;
import '../../transactions/transactions_feature.dart'
    show
        Feed,
        Loading,
        OfflineNotice,
        RecordRow,
        Transaction,
        TransactionQuery,
        entryTitle,
        openTransaction,
        openTransactions,
        todayOnPhone;
import '../domain/card.dart';
import 'cards_providers.dart';
import 'parts.dart';
import 'reward_sheet.dart';

// What stands on a card, each part with its own loading and error states.

/// What is paid in instalments on the card, and how far each is. The ones that are paid off are left out, and without any
/// there is nothing here. It needs `scheduled.view`.
class CardInstalments extends ConsumerWidget {
  const CardInstalments(this.id, {super.key});

  final String id;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final loaded = ref.watch(cardInstalmentsProvider(id));
    final loader = cardInstalmentsLoaderProvider(id);
    final feed = loaded.value;
    if (feed != null && feed.items.isEmpty && feed.nextCursor == null) return const SizedBox.shrink();
    return Padding(
      padding: const EdgeInsetsDirectional.only(bottom: AppSpacing.section),
      child: Column(
        key: const Key('card-instalments'),
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          SectionTitle(title: context.t('cards.instalments.title')),
          const SizedBox(height: AppSpacing.sm),
          Loading<Feed<ScheduledItem>>(
            value: loaded,
            rows: 1,
            onRetry: () => ref.invalidate(loader),
            builder: (context, feed) => Column(
              crossAxisAlignment: CrossAxisAlignment.stretch,
              children: [
                if (feed.items.isNotEmpty)
                  AppListCard(
                    children: [
                      for (final item in feed.items) _Instalment(item, key: ValueKey('instalment-${item.id}')),
                    ],
                  ),
                if (feed.nextCursor != null) ...[
                  const SizedBox(height: AppSpacing.sm),
                  AppButton(
                    key: const Key('instalments-more'),
                    label: context.t(feed.moreError == null ? 'common.show_more' : 'common.try_again'),
                    kind: AppButtonKind.secondary,
                    loading: feed.loadingMore,
                    onPressed: () => ref.read(loader.notifier).loadMore(),
                  ),
                ],
              ],
            ),
          ),
        ],
      ),
    );
  }
}

class _Instalment extends ConsumerWidget {
  const _Instalment(this.item, {super.key});

  final ScheduledItem item;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final strings = context.strings;
    final plan = item.plan;
    final last = item.schedule.lastOn;
    final left = plan == null ? null : ref.watch(moneyFormatterProvider).format(plan.left);
    return MergeSemantics(
      child: InkWell(
        onTap: () => openScheduledItem(context, item.id),
        child: Padding(
          padding: const EdgeInsetsDirectional.symmetric(horizontal: AppSpacing.cardPadding, vertical: AppSpacing.md),
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.stretch,
            spacing: 6,
            children: [
              Wrap(
                alignment: WrapAlignment.spaceBetween,
                crossAxisAlignment: WrapCrossAlignment.center,
                spacing: AppSpacing.md,
                children: [
                  Text(item.title, style: AppText.rowTitle),
                  MoneyText(item.amount, style: AppText.rowAmount, sign: MoneySign.none),
                ],
              ),
              if (plan != null) ...[
                WorkProgress(percentOf(plan.paid, plan.count), color: AppColors.primary),
                Wrap(
                  alignment: WrapAlignment.spaceBetween,
                  spacing: AppSpacing.md,
                  children: [
                    Text(progressWords(strings, item), style: AppText.caption),
                    Text(
                      last == null
                          ? strings.t('cards.instalments.left', {'amount': left})
                          : strings.t('cards.instalments.left_until', {
                              'amount': left,
                              'month': monthName(strings, last, today: todayOnPhone(ref)),
                            }),
                      style: AppText.caption,
                    ),
                  ],
                ),
              ],
              if (item.status == ScheduledStatus.paused)
                StatusText(strings.t('cards.instalments.paused'), color: AppColors.muted),
            ],
          ),
        ),
      ),
    );
  }
}

/// The statements, the newest first. What an older one left open is in the balance of the one after it, so only the
/// newest is there to be paid.
class CardStatements extends ConsumerWidget {
  const CardStatements(this.card, {super.key});

  final CreditCard card;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final strings = context.strings;
    final loader = statementFeedLoaderProvider(card.id);
    void retry() => ref.invalidate(loader);
    return Padding(
      padding: const EdgeInsetsDirectional.only(bottom: AppSpacing.section * 1.5),
      child: Column(
        key: const Key('card-statements'),
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          SectionTitle(title: strings.t('cards.statements.title')),
          const SizedBox(height: AppSpacing.sm),
          Loading<WorkFeed<CardStatement>>(
            value: ref.watch(statementFeedProvider(card.id)),
            rows: 2,
            onRetry: retry,
            builder: (context, feed) => Column(
              crossAxisAlignment: CrossAxisAlignment.stretch,
              children: [
                if (feed.items.isEmpty)
                  EmptyState(
                    message: switch (card.period) {
                      final period? => strings.t('cards.statements.empty', {
                        'date': cardDay(strings, period.closesOn, today: todayOnPhone(ref)),
                      }),
                      null => strings.t('cards.statements.none'),
                    },
                  )
                else
                  AppListCard(
                    children: [
                      for (final (at, one) in feed.items.indexed)
                        _Statement(one, isNewest: at == 0, key: ValueKey('statement-${one.id}')),
                    ],
                  ),
                MoreButton(feed: feed, onMore: ref.read(loader.notifier).loadMore),
              ],
            ),
          ),
        ],
      ),
    );
  }
}

class _Statement extends ConsumerWidget {
  const _Statement(this.one, {super.key, required this.isNewest});

  final CardStatement one;
  final bool isNewest;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final strings = context.strings;
    final today = todayOnPhone(ref);
    final status = one.status;
    final hasMoved = !isNewest && status != StatementStatus.paid;
    String day(String words, String date) => strings.t(words, {'date': cardDay(strings, date, today: today)});
    final due = day('cards.statements.due', one.dueOn);
    final caption = switch (status) {
      _ when hasMoved => strings.t('cards.statements.moved'),
      StatementStatus.paid =>
        one.paidOn == null ? strings.t('cards.statements.nothing') : day('cards.statements.paid_on', one.paidOn!),
      StatementStatus.open => due,
      _ =>
        '$due · ${strings.t('cards.statements.left', {'amount': ref.watch(moneyFormatterProvider).format(one.left)})}',
    };
    final balance = one.balance;
    return RecordRow(
      title: monthName(strings, one.endsOn, today: today),
      lines: [Text(caption, style: AppText.caption)],
      amount: FigureOver(
        balance.amount < 0 ? Money(0, balance.currency) : balance,
        StatusText(
          strings.t(hasMoved ? 'cards.statements.in_next' : 'cards.statements.states.${status.name}'),
          color: switch (status) {
            _ when hasMoved => AppColors.muted,
            StatementStatus.paid => AppColors.positive,
            StatementStatus.overdue => AppColors.danger,
            _ => AppColors.attention,
          },
        ),
      ),
    );
  }
}

/// What went off the card since the last statement: the sum of all, and the newest of it for who may see transactions.
class CardSpending extends ConsumerWidget {
  const CardSpending(this.card, this.period, {super.key});

  final CreditCard card;
  final OpenPeriod period;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final query = (id: card.id, from: period.from);
    final back = period.cashback;
    void retry() => ref.invalidate(spentFeedLoaderProvider(query));
    return Padding(
      padding: const EdgeInsetsDirectional.only(bottom: AppSpacing.section * 1.5),
      child: Column(
        key: const Key('card-spending'),
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          MergeSemantics(
            child: Wrap(
              alignment: WrapAlignment.spaceBetween,
              crossAxisAlignment: WrapCrossAlignment.center,
              spacing: AppSpacing.md,
              children: [
                Semantics(header: true, child: Text(context.t('cards.spent.title'), style: AppText.sectionTitle)),
                MoneyText(period.spent, key: const Key('card-spent'), style: AppText.rowAmount, sign: MoneySign.none),
              ],
            ),
          ),
          const SizedBox(height: AppSpacing.sm),
          if (ref.watch(canProvider('transactions.view')))
            Loading<WorkFeed<Transaction>>(
              value: ref.watch(spentFeedProvider(query)),
              rows: 2,
              onRetry: retry,
              builder: (context, feed) => Column(
                crossAxisAlignment: CrossAxisAlignment.stretch,
                children: [
                  if (feed.items.isEmpty)
                    EmptyState(message: context.t('cards.spent.empty'))
                  else
                    AppListCard(
                      children: [
                        for (final entry in feed.items)
                          RecordRow(
                            key: ValueKey('spent-${entry.id}'),
                            title: entryTitle(context.strings, entry),
                            lines: [
                              Text(
                                cardDay(context.strings, entry.day, today: todayOnPhone(ref)),
                                style: AppText.caption,
                              ),
                            ],
                            amount: MoneyText(entry.amount, style: AppText.rowAmount, sign: MoneySign.none),
                            onTap: () => openTransaction(context, entry.id),
                          ),
                      ],
                    ),
                  if (feed.nextCursor != null)
                    Align(
                      alignment: AlignmentDirectional.centerStart,
                      child: AppButton(
                        key: const Key('spent-all'),
                        label: context.t('goals.see_all'),
                        kind: AppButtonKind.text,
                        expand: false,
                        onPressed: () => openTransactions(
                          context,
                          TransactionQuery(account: (id: card.id, name: card.name), from: period.from),
                        ),
                      ),
                    ),
                ],
              ),
            ),
          if (back != null && back.amount > 0)
            Padding(
              padding: const EdgeInsetsDirectional.only(top: AppSpacing.sm, start: AppSpacing.xs),
              child: Text(
                context.t('cards.spent.cashback', {'amount': ref.watch(moneyFormatterProvider).format(back)}),
                key: const Key('card-cashback'),
                style: AppText.caption,
              ),
            ),
        ],
      ),
    );
  }
}

/// What the card gave back, as somebody wrote it down. It moves no money: cashback that arrives is an income of its own.
class CardRewards extends ConsumerStatefulWidget {
  const CardRewards(this.card, this.kind, {super.key});

  final CreditCard card;

  /// What the settings say. What was written down before may be of the other kind.
  final RewardType kind;

  @override
  ConsumerState<CardRewards> createState() => _CardRewardsState();
}

class _CardRewardsState extends ConsumerState<CardRewards> {
  /// The reward that is being removed.
  String? _busy;
  Object? _error;

  String _value(CardReward one) => one.isPoints
      ? counted(context.strings, 'cards.rewards.points', one.value)
      : ref.watch(moneyFormatterProvider).format(Money(one.value, widget.card.currency));

  Future<void> _remove(CardReward one) async {
    final owner = ref.read(workOwnerProvider);
    final confirmed = await showAppConfirm(
      context,
      title: context.t('cards.rewards.remove_title'),
      message: context.t('cards.rewards.remove_text'),
      confirmLabel: context.t('cards.rewards.remove'),
      danger: true,
    );
    if (!confirmed || !mounted || ref.read(workOwnerProvider) != owner) return;
    setState(() {
      _busy = one.id;
      _error = null;
    });
    // The answer may come after the user left the page or the workspace.
    final messages = LateMessages(context);
    final container = ProviderScope.containerOf(context, listen: false);
    bool isHere() => container.read(workOwnerProvider) == owner;
    try {
      await ref.read(cardChangesProvider.notifier).removeReward(widget.card.id, one.id);
      if (isHere()) messages.say(messages.strings.t('cards.rewards.removed'));
    } on ApiFailure catch (failure) {
      if (!isHere() || failure is UnauthenticatedFailure) return;
      if (mounted && isPageOpen(context)) {
        setState(() => _error = failure);
      } else {
        messages.say(leftCardMessage(messages.strings, failure));
      }
    } finally {
      if (mounted) setState(() => _busy = null);
    }
  }

  @override
  Widget build(BuildContext context) {
    final card = widget.card;
    final strings = context.strings;
    final loader = rewardFeedLoaderProvider(card.id);
    void retry() => ref.invalidate(loader);
    return Padding(
      padding: const EdgeInsetsDirectional.only(bottom: AppSpacing.section * 1.5),
      child: Column(
        key: const Key('card-rewards'),
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          SectionTitle(
            title: strings.t('cards.rewards.title.${widget.kind.name}'),
            actionLabel: card.canUpdate ? strings.t('cards.rewards.add') : null,
            onAction: card.canUpdate ? () => addReward(context, card, widget.kind) : null,
          ),
          const SizedBox(height: AppSpacing.sm),
          CardError(_error),
          Loading<WorkFeed<CardReward>>(
            value: ref.watch(rewardFeedProvider(card.id)),
            rows: 1,
            onRetry: retry,
            builder: (context, feed) => Column(
              crossAxisAlignment: CrossAxisAlignment.stretch,
              children: [
                if (feed.fromCache) OfflineNotice(onRetry: retry),
                if (feed.items.isEmpty)
                  EmptyState(message: strings.t('cards.rewards.empty'))
                else
                  AppListCard(children: [for (final one in feed.items) _row(context, one)]),
                MoreButton(feed: feed, onMore: ref.read(loader.notifier).loadMore),
              ],
            ),
          ),
        ],
      ),
    );
  }

  Widget _row(BuildContext context, CardReward one) {
    final strings = context.strings;
    final value = _value(one);
    return Row(
      key: ValueKey('reward-${one.id}'),
      children: [
        Expanded(
          child: RecordRow(
            title: value,
            lines: [
              Text(
                [
                  cardDay(strings, one.day, today: todayOnPhone(ref)),
                  if (one.note case final note? when note.isNotEmpty) isolate(note),
                ].join(' · '),
                style: AppText.caption,
              ),
            ],
          ),
        ),
        if (widget.card.canUpdate)
          Padding(
            padding: const EdgeInsetsDirectional.only(end: AppSpacing.sm),
            child: IconButton(
              key: ValueKey('remove-${one.id}'),
              tooltip: strings.t('cards.rewards.remove_this', {'what': value}),
              constraints: const BoxConstraints.tightFor(width: AppSpacing.touch, height: AppSpacing.touch),
              icon: _busy == one.id
                  ? const SizedBox.square(dimension: 20, child: CircularProgressIndicator(strokeWidth: 2))
                  : const Icon(LucideIcons.trash2, size: 20, color: AppColors.muted),
              onPressed: _busy == null ? () => _remove(one) : null,
            ),
          ),
      ],
    );
  }
}
