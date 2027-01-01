import 'dart:async';

import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:lucide_icons_flutter/lucide_icons.dart';
import 'package:material_ui/material_ui.dart';

import '../../../app/app_strings.dart';
import '../../../core/api/api_failure.dart';
import '../../../core/money/money_formatter.dart';
import '../../../core/session/session_providers.dart';
import '../../../core/widgets/widgets.dart';
import '../../projects/projects_feature.dart' show MoreButton, WorkError, WorkFeed, isolate, workOwnerProvider;
import '../../transactions/transactions_feature.dart'
    show Loading, OwnerGuard, RecordRow, RoundIcon, openTransaction, todayOnPhone;
import '../domain/goal.dart';
import 'goals_providers.dart';
import 'parts.dart';

/// What was put in a goal, the latest day first. A row leads to the transaction the money moved with and to taking it
/// back, as far as the member may.
class GoalContributions extends ConsumerStatefulWidget {
  const GoalContributions(this.goal, {super.key});

  final Goal goal;

  @override
  ConsumerState<GoalContributions> createState() => _GoalContributionsState();
}

class _GoalContributionsState extends ConsumerState<GoalContributions> {
  bool _busy = false;
  Object? _error;

  String get _goalId => widget.goal.id;

  /// Its note, or the month it was put in.
  String _title(GoalContribution one) {
    final day = DateTime.tryParse(one.day);
    if (one.note case final note?) return note;
    if (day == null) return one.day;
    final month = context.t('date.month.${day.month}');
    return one.day.substring(0, 4) == todayOnPhone(ref).substring(0, 4) ? month : '$month ${day.year}';
  }

  String _about(GoalContribution one) {
    final date = formatIsoDay(context.strings, one.day);
    return one.by == null ? date : context.t('goals.put_in.by', {'date': date, 'name': isolate(one.by!.name)});
  }

  Future<void> _open(GoalContribution one) async {
    final seesTransaction = one.transactionId != null && ref.read(canProvider('transactions.view'));
    final choice = await showAppSheet<String>(
      context,
      title: _title(one),
      builder: (context) => OwnerGuard(
        isSheet: true,
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.stretch,
          children: [
            MoneyText(one.amount, style: AppText.statFigure),
            Text(_about(one), style: AppText.caption),
            if (!one.counts) StatusText(context.t('goals.put_in.not_counted')),
            const SectionGap(),
            if (seesTransaction)
              AppButton(
                key: const Key('contribution-transaction'),
                label: context.t('goals.put_in.transaction'),
                kind: AppButtonKind.secondary,
                onPressed: () => Navigator.of(context).pop('transaction'),
              ),
            if (seesTransaction && one.canDelete) const SizedBox(height: AppSpacing.sm),
            if (one.canDelete)
              AppButton(
                key: const Key('contribution-take-back'),
                label: context.t('goals.put_in.take_back'),
                kind: AppButtonKind.danger,
                icon: LucideIcons.undo2,
                onPressed: () => Navigator.of(context).pop('take_back'),
              ),
          ],
        ),
      ),
    );
    if (!mounted) return;
    if (choice == 'transaction') await openTransaction(context, one.transactionId!);
    if (choice == 'take_back') await _takeBack(one);
  }

  Future<void> _takeBack(GoalContribution one) async {
    final amount = ref.read(moneyFormatterProvider).format(one.amount);
    final confirmed = await showAppConfirm(
      context,
      title: context.t('goals.put_in.take_back_title'),
      message: context.t(
        one.transactionId == null ? 'goals.put_in.take_back_text' : 'goals.put_in.take_back_text_transaction',
        {'amount': amount},
      ),
      confirmLabel: context.t('goals.put_in.take_back'),
      danger: true,
    );
    if (!confirmed || !mounted || _busy) return;
    setState(() {
      _busy = true;
      _error = null;
    });
    // The answer may come after the user left the screen or the workspace.
    final messages = LateMessages(context);
    final container = ProviderScope.containerOf(context, listen: false);
    final owner = container.read(workOwnerProvider);
    bool isHere() => container.read(workOwnerProvider) == owner;
    try {
      await ref.read(goalChangesProvider.notifier).takeBack(_goalId, one.id);
      if (isHere()) messages.say(messages.strings.t('goals.put_in.taken_back'));
    } on ApiFailure catch (failure) {
      if (mounted && isPageOpen(context)) {
        setState(() => _error = failure);
      } else if (isHere() && failure is! UnauthenticatedFailure) {
        messages.say(leftGoalMessage(messages.strings, failure));
      }
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    final seesTransactions = ref.watch(canProvider('transactions.view'));
    final loader = contributionFeedLoaderProvider(_goalId);
    return Column(
      key: const Key('goal-contributions'),
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        SectionTitle(title: context.t('goals.put_in.title')),
        const SizedBox(height: AppSpacing.sm),
        WorkError(_error, codes: goalCodes),
        Loading<WorkFeed<GoalContribution>>(
          value: ref.watch(contributionFeedProvider(_goalId)),
          rows: 2,
          onRetry: () => ref.invalidate(loader),
          builder: (context, feed) => Column(
            crossAxisAlignment: CrossAxisAlignment.stretch,
            children: [
              if (feed.items.isEmpty)
                AppCard(
                  child: Text(context.t('goals.put_in.empty'), style: AppText.body.copyWith(color: AppColors.muted)),
                )
              else
                AppListCard(
                  children: [
                    for (final one in feed.items)
                      RecordRow(
                        key: ValueKey('contribution-${one.id}'),
                        leading: const RoundIcon(LucideIcons.arrowDownLeft),
                        title: _title(one),
                        faded: !one.counts,
                        lines: [
                          Text(_about(one), style: AppText.caption),
                          if (!one.counts) StatusText(context.t('goals.put_in.not_counted')),
                        ],
                        amount: MoneyText(
                          one.amount,
                          sign: one.counts ? MoneySign.incoming : MoneySign.none,
                          style: one.counts
                              ? AppText.rowAmount
                              : AppText.rowAmount.copyWith(
                                  color: AppColors.muted,
                                  decoration: TextDecoration.lineThrough,
                                ),
                        ),
                        onTap: !_busy && (one.canDelete || (one.transactionId != null && seesTransactions))
                            ? () => _open(one)
                            : null,
                      ),
                  ],
                ),
              MoreButton(feed: feed, onMore: ref.read(loader.notifier).loadMore),
            ],
          ),
        ),
      ],
    );
  }
}
