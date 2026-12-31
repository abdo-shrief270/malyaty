import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:lucide_icons_flutter/lucide_icons.dart';
import 'package:material_ui/material_ui.dart';

import '../../../app/app_strings.dart';
import '../../../app/settings/features_screen.dart';
import '../../../app/settings/module_names.dart';
import '../../../core/api/api_failure.dart';
import '../../../core/money/money_formatter.dart';
import '../../../core/session/session_providers.dart';
import '../../../core/widgets/widgets.dart';
import '../domain/rate.dart';

/// The currency as amounts write it: `EGP`, or `ج.م` in Arabic.
String currencyLabel(WidgetRef ref, String currency) => ref.watch(moneyFormatterProvider).currencyLabel(currency);

/// "54.23 EGP", or "54.23 ج.م" with the number left to right and never on two lines. [number] is written already.
String priceText(WidgetRef ref, String number, String currency) =>
    '\u2066$number\u2069\u00A0${currencyLabel(ref, currency)}';

/// "1 USD = 54.23 EGP".
String rateSentence(BuildContext context, WidgetRef ref, CurrencyRate rate) => context.t(
  rate.isRough ? 'rates.line_about' : 'rates.line',
  {'one': priceText(ref, '1', rate.base), 'price': priceText(ref, formatRate(rate.number), rate.quote)},
);

/// The same for a [number] that is written already: one that is only typed so far shows all its digits.
String typedSentence(BuildContext context, WidgetRef ref, String base, String quote, String number) =>
    context.t('rates.line', {'one': priceText(ref, '1', base), 'price': priceText(ref, number, quote)});

/// Where a rate comes from, in words: the workspace's own, the feed of the day, or the feed of an earlier day.
class RateOrigin extends StatelessWidget {
  const RateOrigin(this.rate, {super.key, required this.day});

  final CurrencyRate rate;

  /// The day that was asked for.
  final String day;

  @override
  Widget build(BuildContext context) {
    final date = formatIsoDay(context.strings, rate.rateOn);
    if (rate.source == RateSource.override) {
      return StatusText(context.t('rates.yours'), color: AppColors.primaryStrong);
    }
    if (rate.isOlderThan(day)) return StatusText(context.t('rates.older', {'date': date}));
    return Text(context.t('rates.from_feed', {'date': date}), style: AppText.caption);
  }
}

/// The error of the rates: a module that is off says who can switch it on, another refusal has no "Try again".
class RatesError extends ConsumerWidget {
  const RatesError(this.error, {super.key, required this.onRetry});

  final Object error;
  final VoidCallback onRetry;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final error = this.error;
    if (error is! ForbiddenFailure || error.code != 'module_disabled') {
      return ErrorState.of(context, error, onRetry: error is ForbiddenFailure ? null : onRetry);
    }
    final canTurnOn = ref.watch(canProvider('entitlements.manage'));
    return EmptyState(
      message: [
        context.t('rates.off', {'module': moduleName(context.strings, 'multi_currency')}),
        context.t(canTurnOn ? 'rates.off_manage' : 'rates.off_ask'),
      ].join(' '),
      actionLabel: context.t('home.empty_action'),
      actionIcon: LucideIcons.layoutGrid,
      onAction: !canTurnOn
          ? null
          : () async {
              await Navigator.of(context).push(MaterialPageRoute<void>(builder: (_) => const FeaturesScreen()));
              onRetry();
            },
    );
  }
}

/// Shown above something that comes from the phone because the API could not be reached.
class OfflineNotice extends StatelessWidget {
  const OfflineNotice({super.key});

  @override
  Widget build(BuildContext context) => Padding(
    padding: const EdgeInsetsDirectional.only(bottom: AppSpacing.md),
    child: NoticeCard(message: context.t('home.offline')),
  );
}

/// One row of a long card. Unlike `AppListCard`, a list of these builds only the rows near the screen.
class CardRow extends StatelessWidget {
  const CardRow({super.key, required this.first, required this.last, required this.child});

  final bool first;
  final bool last;
  final Widget child;

  @override
  Widget build(BuildContext context) => Material(
    color: AppColors.surface,
    clipBehavior: Clip.antiAlias,
    borderRadius: BorderRadius.vertical(
      top: Radius.circular(first ? AppRadius.card : 0),
      bottom: Radius.circular(last ? AppRadius.card : 0),
    ),
    child: Column(
      children: [
        if (!first)
          const Padding(
            padding: EdgeInsetsDirectional.symmetric(horizontal: AppSpacing.cardPadding),
            child: Divider(),
          ),
        child,
      ],
    ),
  );
}
