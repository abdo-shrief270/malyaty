import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';

import '../../../app/app_strings.dart';
import '../../../core/widgets/widgets.dart';
import '../../holdings/holdings_feature.dart' show openOwned;
import '../../projects/projects_feature.dart' show counted;
import '../../transactions/transactions_feature.dart' show Loading;
import '../domain/cost_center.dart';
import 'asset_screen.dart';
import 'assets_screen.dart';
import 'cost_centers_providers.dart';
import 'parts.dart';

/// The home widget `asset_reminders`: what is next for the car and the other things. Each one leads to its car.
class AssetRemindersWidget extends ConsumerWidget {
  const AssetRemindersWidget({super.key});

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final loaded = ref.watch(assetRemindersWidgetProvider);
    // The API has nothing for it: the member may not see it any more.
    if (loaded.hasValue && loaded.value == null) return const SizedBox.shrink();
    return Column(
      key: const Key('asset-reminders-widget'),
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        SectionTitle(
          title: context.t('cost_centers.reminder.title'),
          actionLabel: loaded.hasValue ? context.t('cost_centers.see_all') : null,
          onAction: () => openOwned<void>(context, const AssetsScreen()),
        ),
        const SizedBox(height: AppSpacing.sm),
        Loading<AssetReminders?>(
          value: loaded,
          rows: 2,
          onRetry: () => ref.invalidate(assetRemindersWidgetLoaderProvider),
          builder: (context, reminders) => _content(context, reminders!),
        ),
      ],
    );
  }

  Widget _content(BuildContext context, AssetReminders reminders) {
    final (:nearest, :count) = reminders;
    if (nearest.isEmpty) {
      return Text(context.t('cost_centers.widget.empty'), style: AppText.body.copyWith(color: AppColors.muted));
    }
    final more = count - nearest.length;
    return Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        AppListCard(
          children: [
            for (final reminder in nearest)
              ReminderRow(
                reminder,
                key: ValueKey('home-reminder-${reminder.id}'),
                ofWhat: true,
                onTap: () => openAsset(context, reminder.assetId),
              ),
          ],
        ),
        if (more > 0)
          Padding(
            padding: const EdgeInsetsDirectional.only(top: AppSpacing.sm),
            child: Text(counted(context.strings, 'cost_centers.widget.more', more), style: AppText.caption),
          ),
      ],
    );
  }
}
