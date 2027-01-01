import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';

import '../../../app/app_strings.dart';
import '../../../app/settings/features_screen.dart';
import '../../../core/session/session_providers.dart';
import '../../../core/widgets/widgets.dart';
import '../../accounts/accounts_feature.dart' show AccountScreen;
import '../../people_ledger/people_ledger_feature.dart' show FactRow;
import '../../scheduled/scheduled_feature.dart' show openScheduledItem;
import '../../transactions/transactions_feature.dart' show todayOnPhone;
import '../domain/holding.dart';
import '../domain/reckoning.dart';
import 'holding_form_screen.dart';
import 'holding_words.dart';
import 'holdings_providers.dart';
import 'parts.dart';
import 'saving.dart';

/// What a certificate or a deposit pays, when and into which account, and whether it stands among what is to come. When it
/// does not, one sentence says why and one button does something about it.
class HoldingPayouts extends ConsumerStatefulWidget {
  const HoldingPayouts(this.holding, {super.key, required this.canUpdate});

  final Holding holding;
  final bool canUpdate;

  @override
  ConsumerState<HoldingPayouts> createState() => _HoldingPayoutsState();
}

class _HoldingPayoutsState extends ConsumerState<HoldingPayouts> with WritingState {
  /// So many months ahead nothing is planned.
  static const _farthest = 120;

  @override
  Map<String, String> get codes => holdingCodes;

  /// What is missing to plan it, the first thing first. With all of it there, it is private and its account is not any more.
  static String _missing(HoldingPayout? payout, String today) => switch (payout) {
    null || HoldingPayout(amount: null) => 'amount',
    HoldingPayout(nextDay: null) => 'day',
    HoldingPayout(account: null) => 'account',
    HoldingPayout(:final nextDay?) => nextDay.compareTo(monthsAfter(today, _farthest)) > 0 ? 'far' : 'shared',
  };

  void _plan() => send(
    () => ref.read(holdingChangesProvider.notifier).save(widget.holding.id, {'plan_payouts': true}),
    at: 'plan',
    isForm: false,
    done: (strings, holding) => holding.payout?.status == PayoutStatus.planned ? strings.t('worth.payout.done') : null,
  );

  @override
  Widget build(BuildContext context) {
    final Holding(:payout, :until, :isArchived) = widget.holding;
    final words = HoldingWords.of(context, ref);
    final today = todayOnPhone(ref);
    bool can(String right) => ref.watch(canProvider(right));
    final mayPlan = widget.canUpdate && can('scheduled.create') && can('transactions.create');
    final maySwitch = can('entitlements.manage');
    final isEnded = payout?.status == PayoutStatus.ended || widget.holding.isOver(today);
    final missing = _missing(payout, today);
    final sentence = context.t(switch (payout?.status) {
      _ when isEnded => 'worth.payout.ended',
      null => 'worth.payout.nothing',
      PayoutStatus.incomplete => 'worth.payout.incomplete.$missing',
      PayoutStatus.moduleOff => maySwitch ? 'worth.payout.module_off' : 'worth.payout.module_off_ask',
      PayoutStatus.planned => 'worth.payout.planned',
      _ => mayPlan ? 'worth.payout.not_planned' : 'worth.payout.not_planned_viewer',
    });
    final button = switch (payout?.status) {
      PayoutStatus.planned => switch (payout?.scheduledId) {
        final id? when can('scheduled.view') => (
          key: 'payout-plan-open',
          label: 'worth.payout.open',
          onPressed: () => openScheduledItem(context, id),
        ),
        _ => null,
      },
      PayoutStatus.notPlanned when mayPlan => (key: 'payout-plan', label: 'worth.payout.plan', onPressed: _plan),
      PayoutStatus.moduleOff when maySwitch => (
        key: 'payout-features',
        label: 'worth.payout.to_features',
        onPressed: () => openOwned<void>(context, const FeaturesScreen()),
      ),
      null || PayoutStatus.incomplete when widget.canUpdate && !isEnded && missing != 'far' => (
        key: 'payout-complete',
        label: 'worth.payout.complete',
        onPressed: () => changeHolding(context, widget.holding),
      ),
      _ => null,
    };
    return Column(
      key: const Key('payouts'),
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        SectionTitle(title: context.t('worth.payout.title')),
        const SizedBox(height: AppSpacing.sm),
        if (payout != null || until != null)
          AppListCard(
            children: [
              if (payout != null)
                FactRow(
                  label: context.t('worth.frequencies.${payout.frequency.api}'),
                  value: switch (payout.amount) {
                    final amount? => MoneyText(amount),
                    null => Text(context.t('worth.payout.unknown'), style: AppText.body),
                  },
                ),
              if (payout?.nextDay case final day?)
                FactRow.words(label: context.t('worth.payout.next'), text: words.day(day)),
              if (payout?.account case final account?)
                FactRow.words(
                  key: const Key('payout-account'),
                  label: context.t('worth.payout.into'),
                  text: account.name,
                  onTap: can('accounts.view') ? () => openOwned<void>(context, AccountScreen(id: account.id)) : null,
                ),
              if (until != null) FactRow.words(label: context.t('worth.payout.ends'), text: words.day(until)),
            ],
          ),
        if (!isArchived) ...[
          const SizedBox(height: AppSpacing.md),
          Text(
            sentence,
            key: const Key('payout-status'),
            style: AppText.body.copyWith(color: AppColors.muted),
          ),
          if (button != null) ...[
            const SizedBox(height: AppSpacing.sm),
            AppButton(
              key: Key(button.key),
              label: context.t(button.label),
              kind: AppButtonKind.secondary,
              loading: busy == 'plan',
              onPressed: busy == null ? button.onPressed : null,
            ),
          ],
          problemAt('plan'),
        ],
      ],
    );
  }
}
