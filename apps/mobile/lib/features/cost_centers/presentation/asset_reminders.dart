import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';

import '../../../app/app_strings.dart';
import '../../../core/session/session_providers.dart';
import '../../../core/widgets/widgets.dart';
import '../../projects/projects_feature.dart' show WorkFeed;
import '../../transactions/transactions_feature.dart' show Loading, OfflineNotice;
import '../domain/cost_center.dart';
import 'cost_centers_providers.dart';
import 'parts.dart';
import 'reminder_form_screen.dart';
import 'reminder_screen.dart';

/// What is to be remembered about a car or another thing, the nearest first. What is done for good waits behind its own
/// button.
class AssetReminderList extends ConsumerStatefulWidget {
  const AssetReminderList(this.page, {super.key, required this.isStale});

  final AssetPage page;

  /// It may be out of date: nothing is added from it.
  final bool isStale;

  @override
  ConsumerState<AssetReminderList> createState() => _AssetReminderListState();
}

class _AssetReminderListState extends ConsumerState<AssetReminderList> {
  bool _showsDone = false;

  @override
  Widget build(BuildContext context) {
    final AssetPage(:one, :reminders, :hasFuel) = widget.page;
    final mayAdd = !widget.isStale && !one.isArchived && ref.watch(canProvider('cost_centers.create'));
    return Column(
      key: const Key('asset-reminders'),
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        SectionTitle(
          title: context.t('cost_centers.reminder.title'),
          actionLabel: mayAdd ? context.t('cost_centers.reminder.add') : null,
          onAction: mayAdd ? () => addReminder(context, one, hasDistance: hasFuel) : null,
        ),
        const SizedBox(height: AppSpacing.sm),
        if (reminders.isEmpty)
          Text(
            context.t(hasFuel ? 'cost_centers.reminder.empty_car' : 'cost_centers.reminder.empty'),
            style: AppText.body.copyWith(color: AppColors.muted),
          )
        else
          _rows(context, reminders),
        Align(
          alignment: AlignmentDirectional.centerStart,
          child: AppButton(
            key: const Key('reminders-done'),
            label: context.t(_showsDone ? 'cost_centers.reminder.hide_done' : 'cost_centers.reminder.show_done'),
            kind: AppButtonKind.text,
            expand: false,
            onPressed: () => setState(() => _showsDone = !_showsDone),
          ),
        ),
        if (_showsDone)
          Loading<WorkFeed<AssetReminder>>(
            value: ref.watch(assetRemindersProvider(one.id)),
            rows: 1,
            onRetry: () => ref.invalidate(assetRemindersLoaderProvider(one.id)),
            builder: (context, feed) {
              final done = feed.items.where((reminder) => reminder.isDone).toList();
              return Column(
                crossAxisAlignment: CrossAxisAlignment.stretch,
                children: [
                  if (feed.fromCache)
                    OfflineNotice(onRetry: () => ref.invalidate(assetRemindersLoaderProvider(one.id))),
                  if (done.isEmpty)
                    Text(
                      context.t('cost_centers.reminder.none_done'),
                      style: AppText.body.copyWith(color: AppColors.muted),
                    )
                  else
                    _rows(context, done),
                ],
              );
            },
          ),
      ],
    );
  }

  Widget _rows(BuildContext context, List<AssetReminder> reminders) => AppListCard(
    children: [
      for (final reminder in reminders)
        ReminderRow(
          reminder,
          key: ValueKey('reminder-${reminder.id}'),
          onTap: () => openReminder(context, widget.page.one.id, reminder),
        ),
    ],
  );
}
