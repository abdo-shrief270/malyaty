import 'dart:async';

import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:lucide_icons_flutter/lucide_icons.dart';
import 'package:material_ui/material_ui.dart';

import '../../../app/app_strings.dart';
import '../../../core/session/session_providers.dart';
import '../../../core/widgets/widgets.dart';
import '../../accounts/accounts_feature.dart' show accountsProvider, addAccount;
import '../../projects/projects_feature.dart' show Loaded;
import '../../transactions/transactions_feature.dart' show LoadError, OfflineNotice;
import '../domain/forecast.dart';
import 'ahead_screen.dart';
import 'forecast_providers.dart';
import 'movements.dart';
import 'words.dart';

/// The home widget `safe_to_spend`: the number the home page opens with. Below zero it has words of its own, not only a
/// minus.
class SafeToSpendHero extends ConsumerWidget {
  const SafeToSpendHero({super.key});

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    if (!ref.watch(canSeeAheadProvider)) return const NoAheadAccess(titleKey: 'forecast.safe.title');
    final accounts = ref.watch(accountsProvider).value;
    // With nothing to count, a zero would say that there is no money.
    if (accounts != null && !accounts.fromCache && accounts.inUse.isEmpty) return const _NoAccount();
    // The chart beside it is from the same moment.
    void retry() => ref
      ..invalidate(safeLoaderProvider)
      ..invalidate(forecastLoaderProvider);
    return switch (ref.watch(safeProvider)) {
      AsyncValue(value: final answer?) => _Spend(answer, onRetry: retry),
      AsyncValue(:final error?) => LoadError(error, onRetry: retry),
      _ => Semantics(label: context.t('common.loading'), child: const SkeletonBlock(height: 136)),
    };
  }
}

/// Said in the place of numbers that stand on balances the member may not see.
class NoAheadAccess extends StatelessWidget {
  const NoAheadAccess({super.key, required this.titleKey});

  final String titleKey;

  @override
  Widget build(BuildContext context) => Column(
    key: const Key('ahead-closed'),
    crossAxisAlignment: CrossAxisAlignment.start,
    children: [
      Text(context.t(titleKey), style: AppText.heroLabel),
      Text(context.t('forecast.no_access'), style: AppText.body.copyWith(color: AppColors.muted)),
    ],
  );
}

class _NoAccount extends ConsumerWidget {
  const _NoAccount();

  @override
  Widget build(BuildContext context, WidgetRef ref) => Column(
    key: const Key('safe-no-account'),
    crossAxisAlignment: CrossAxisAlignment.start,
    children: [
      Text(context.t('forecast.safe.title'), style: AppText.heroLabel),
      Text(context.t('forecast.safe.no_account'), style: AppText.body),
      if (ref.watch(canProvider('accounts.create'))) ...[
        const SizedBox(height: AppSpacing.md),
        AppButton(
          label: context.t('accounts.add'),
          icon: LucideIcons.plus,
          kind: AppButtonKind.secondary,
          expand: false,
          onPressed: () => unawaited(addAccount(context)),
        ),
      ],
    ],
  );
}

class _Spend extends ConsumerWidget {
  const _Spend(this.answer, {required this.onRetry});

  final Loaded<SafeToSpend> answer;
  final VoidCallback onRetry;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final (value: safe, :stale) = answer;
    final words = AheadWords.of(context.strings, ref, today: safe.today, isOld: stale);
    return Column(
      crossAxisAlignment: CrossAxisAlignment.start,
      children: [
        if (stale) OfflineNotice(onRetry: onRetry),
        Text(
          context.t(safe.isShort ? 'forecast.safe.short' : 'forecast.safe.title'),
          key: const Key('safe-label'),
          style: AppText.heroLabel,
        ),
        MoneyText(safe.amount, key: const Key('safe-amount'), sign: MoneySign.none, style: AppText.heroFigure),
        Wrap(
          crossAxisAlignment: WrapCrossAlignment.center,
          spacing: AppSpacing.sm,
          children: [
            Text(words.untilText(safe.until), style: AppText.body.copyWith(color: AppColors.muted)),
            AppButton(
              key: const Key('safe-how'),
              label: context.t('forecast.safe.how'),
              kind: AppButtonKind.text,
              expand: false,
              onPressed: () => unawaited(openAhead(context, toWorkedOut: true)),
            ),
          ],
        ),
        WaitingIncome(safe.waitingIncome, words: words),
        if (safe.missingCurrencies.isNotEmpty)
          Padding(
            padding: const EdgeInsetsDirectional.only(top: AppSpacing.sm),
            child: StatusText(words.missingText(safe.missingCurrencies), key: const Key('safe-missing')),
          ),
      ],
    );
  }
}

/// The stat tile that goes with the hero: what is to be paid until then.
class ToPayTile extends ConsumerWidget {
  const ToPayTile({super.key});

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    if (!ref.watch(canSeeAheadProvider)) {
      return StatTile(
        label: context.t('forecast.to_pay.payday'),
        child: Text(context.t('forecast.no_access'), style: AppText.caption),
      );
    }
    void open() => unawaited(openAhead(context, toWorkedOut: true));
    final safe = ref.watch(safeProvider);
    final answer = safe.value;
    // The number at the top says what went wrong, with a way to try again.
    if (answer == null) {
      return safe.hasError
          ? StatTile(
              label: context.t('forecast.to_pay.payday'),
              child: Text(context.t('forecast.to_pay.unknown'), style: AppText.caption),
            )
          : const SkeletonBlock(height: 74);
    }
    final (value: SafeToSpend(:until, :goesOut, :today), :stale) = answer;
    final words = AheadWords.of(context.strings, ref, today: today, isOld: stale);
    return StatTile(
      key: const Key('to-pay'),
      label: until.isIncome && isPayday(until.title)
          ? context.t('forecast.to_pay.payday')
          : context.t('forecast.to_pay.until', {'day': words.day(until.on)}),
      onTap: open,
      child: MoneyText(goesOut, style: AppText.statFigure),
    );
  }
}
