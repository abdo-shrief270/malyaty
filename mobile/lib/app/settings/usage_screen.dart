import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';

import '../../core/widgets/widgets.dart';
import '../app_strings.dart';
import 'data/settings_api.dart';
import 'data/settings_models.dart';

/// Usage against the limits of the plan (`GET /usage`).
class UsageScreen extends ConsumerWidget {
  const UsageScreen({super.key});

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final usage = ref.watch(usageProvider);
    return AppPage(
      title: context.t('usage.title'),
      onRefresh: () async => ref.invalidate(usageProvider),
      children: [
        AsyncBody<Usage>(
          value: usage,
          onRetry: () => ref.invalidate(usageProvider),
          builder: (context, data) => Column(
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [
              Text(context.t('usage.plan', {'plan': data.planName}), style: AppText.body),
              const SectionGap(),
              if (data.rows.isEmpty)
                EmptyState(message: context.t('usage.empty'))
              else
                AppListCard(children: [for (final row in data.rows) _UsageRowView(row: row)]),
            ],
          ),
        ),
      ],
    );
  }
}

class _UsageRowView extends StatelessWidget {
  const _UsageRowView({required this.row});

  final UsageRow row;

  /// Storage is counted in bytes; people read megabytes. Whole numbers only.
  String _amount(BuildContext context, int value) => row.metric == 'storage_bytes'
      ? context.t('usage.megabytes', {'count': _grouped((value + 524288) ~/ 1048576)})
      : _grouped(value);

  static String _grouped(int value) {
    final digits = value.toString();
    final buffer = StringBuffer();
    for (var i = 0; i < digits.length; i++) {
      if (i > 0 && (digits.length - i) % 3 == 0) buffer.write(',');
      buffer.write(digits[i]);
    }
    return buffer.toString();
  }

  @override
  Widget build(BuildContext context) {
    final limit = row.limit;
    final full = limit != null && row.used >= limit;
    return Padding(
      key: ValueKey('usage-${row.metric}'),
      padding: const EdgeInsetsDirectional.symmetric(horizontal: AppSpacing.cardPadding, vertical: AppSpacing.md),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Text(context.strings.maybe('usage.metric.${row.metric}') ?? row.metric, style: AppText.rowTitle),
          Text(
            limit == null
                ? context.t('usage.unlimited', {'used': _amount(context, row.used)})
                : context.t('usage.of', {'used': _amount(context, row.used), 'limit': _amount(context, limit)}),
            style: AppText.caption,
          ),
          if (limit != null && limit > 0) ...[
            const SizedBox(height: AppSpacing.sm),
            ClipRRect(
              borderRadius: BorderRadius.circular(AppRadius.pill),
              child: LinearProgressIndicator(
                value: (row.used / limit).clamp(0, 1).toDouble(),
                minHeight: 6,
                color: full ? AppColors.attention : AppColors.primary,
              ),
            ),
          ],
          if (full) StatusText(context.t('usage.reached')),
          if (row.resetsOn != null)
            Text(
              context.t('usage.resets_on', {'date': formatIsoDay(context.strings, row.resetsOn!)}),
              style: AppText.caption,
            ),
        ],
      ),
    );
  }
}
