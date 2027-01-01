import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';

import '../../../app/app_strings.dart';
import '../../../core/session/session_providers.dart';
import '../../../core/widgets/widgets.dart';
import '../../projects/projects_feature.dart';
import '../../transactions/transactions_feature.dart' show Loading;
import 'time_providers.dart';
import 'time_screen.dart';

/// The home widget `time_week`: the hours of this week, and how many are on no invoice yet.
class TimeWeekTile extends ConsumerWidget {
  const TimeWeekTile({super.key});

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final loaded = ref.watch(timeWeekProvider);
    // The API has nothing for it: the member may not see it any more.
    if (loaded.hasValue && loaded.value == null) return const SizedBox.shrink();
    final seesInvoices = ref.watch(canProvider('invoicing.view'));
    return Loading<TimeWeek?>(
      value: loaded,
      rows: 1,
      onRetry: () => ref.invalidate(timeWeekLoaderProvider),
      builder: (context, week) => MergeSemantics(
        child: StatTile(
          key: const Key('time-week-tile'),
          label: context.t('time.widget.title'),
          onTap: () => openTime(context),
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.start,
            mainAxisSize: MainAxisSize.min,
            children: [
              Text(duration(context.strings, week!.minutes), style: AppText.statFigure),
              if (seesInvoices && week.notInvoiced > 0)
                Text(
                  context.t('time.widget.not_invoiced', {'time': duration(context.strings, week.notInvoiced)}),
                  style: AppText.caption,
                ),
            ],
          ),
        ),
      ),
    );
  }
}
