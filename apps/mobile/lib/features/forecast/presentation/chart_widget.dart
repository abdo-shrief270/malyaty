import 'dart:async';

import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';

import '../../../app/app_strings.dart';
import '../../../core/widgets/widgets.dart';
import '../../projects/projects_feature.dart' show isolate;
import '../../transactions/transactions_feature.dart' show LoadError, OfflineNotice;
import '../domain/days.dart';
import '../domain/forecast.dart';
import 'ahead_screen.dart';
import 'balance_chart.dart';
import 'forecast_providers.dart';
import 'safe_widget.dart';
import 'words.dart';

/// The home widget `forecast_chart`: the balance from today until the next income, or the end of the month.
class ForecastChartCard extends ConsumerWidget {
  const ForecastChartCard({super.key});

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    if (!ref.watch(canSeeAheadProvider)) {
      return const AppCard(child: NoAheadAccess(titleKey: 'forecast.widget.title'));
    }
    final safe = ref.watch(safeProvider);
    final until = safe.value?.value.until;
    final today = safe.value?.value.today;
    final words = today == null ? null : AheadWords.of(context.strings, ref, today: today, isOld: safe.value!.stale);
    final title = until == null || (until.isIncome && isPayday(until.title))
        ? context.t('forecast.widget.title')
        : context.t('forecast.widget.title_until', {'day': words!.day(until.on)});
    Widget body;
    if (until == null || today == null) {
      body = safe.hasError
          ? LoadError(safe.error!, onRetry: () => ref.invalidate(safeLoaderProvider))
          : const _Waiting();
    } else {
      final months = monthsTo(today, until.on);
      void retry() => ref.invalidate(forecastLoaderProvider(months));
      body = switch (ref.watch(forecastProvider(months))) {
        AsyncValue(value: (:final value, :final stale)) => _chart(
          context,
          ref,
          value,
          until,
          title,
          isOld: stale,
          onRetry: () {
            ref.invalidate(safeLoaderProvider);
            retry();
          },
        ),
        AsyncValue(:final error?) => LoadError(error, onRetry: retry),
        _ => const _Waiting(),
      };
    }
    return AppCard(
      key: const Key('forecast-widget'),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          SectionTitle(
            title: title,
            actionLabel: context.t('forecast.widget.ahead'),
            onAction: () => unawaited(openAhead(context)),
          ),
          const SizedBox(height: AppSpacing.sm),
          body,
        ],
      ),
    );
  }

  Widget _chart(
    BuildContext context,
    WidgetRef ref,
    Forecast forecast,
    Until until,
    String title, {
    required bool isOld,
    required VoidCallback onRetry,
  }) {
    final words = AheadWords.of(context.strings, ref, today: forecast.today, isOld: isOld);
    final points = [...forecast.points.where((point) => point.on.compareTo(until.on) <= 0)];
    final isFlat = points.every((point) => point.balance == points.first.balance);
    return Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        if (isOld) OfflineNotice(onRetry: onRetry),
        if (isFlat)
          EmptyState(message: context.t('forecast.widget.empty'))
        else
          BalanceChart(
            points: points,
            words: words,
            label: title,
            lastLabel: until.title == null
                ? null
                : context.t('forecast.widget.last', {'day': words.day(until.on), 'title': isolate(until.title!)}),
          ),
      ],
    );
  }
}

class _Waiting extends StatelessWidget {
  const _Waiting();

  @override
  Widget build(BuildContext context) =>
      Semantics(label: context.t('common.loading'), child: const SkeletonBlock(height: 220));
}
