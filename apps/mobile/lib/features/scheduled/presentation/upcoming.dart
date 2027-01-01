import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:lucide_icons_flutter/lucide_icons.dart';
import 'package:material_ui/material_ui.dart';

import '../../../app/app_strings.dart';
import '../../../core/session/session_providers.dart';
import '../../../core/widgets/widgets.dart';
import '../../transactions/transactions_feature.dart' show Loading, OfflineNotice;
import 'answers.dart';
import 'parts.dart';
import 'scheduled_form_screen.dart';
import 'scheduled_providers.dart';
import 'scheduled_screen.dart';

/// The key of the widget on the home page. Its name is the string `home.widget.<key>`.
const upcomingKey = 'upcoming';

/// The home widget `upcoming`: what is late, due today and coming within a month. What waits is answered right there.
class UpcomingDays extends ConsumerWidget {
  const UpcomingDays({super.key});

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final upcoming = ref.watch(upcomingProvider);
    final canAdd = ref.watch(canAddScheduledProvider);
    void again() => ref.invalidate(upcomingLoaderProvider);
    final hasDays = upcoming.value?.days.isNotEmpty ?? false;
    return Column(
      key: const Key('upcoming'),
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        SectionTitle(
          title: context.t('home.widget.$upcomingKey'),
          actionLabel: hasDays && ref.watch(canProvider('scheduled.view')) ? context.t('scheduled.widget.all') : null,
          onAction: () => openScheduled(context),
        ),
        const SizedBox(height: AppSpacing.sm),
        Loading<Upcoming>(
          value: upcoming,
          rows: 3,
          onRetry: again,
          builder: (context, upcoming) {
            final (:days, :count, :stale) = upcoming;
            return Column(
              crossAxisAlignment: CrossAxisAlignment.stretch,
              children: [
                if (stale) OfflineNotice(onRetry: again),
                if (days.isEmpty)
                  EmptyState(
                    message: context.t('scheduled.widget.empty'),
                    actionLabel: canAdd ? context.t('scheduled.add') : null,
                    actionIcon: LucideIcons.plus,
                    onAction: canAdd ? () => addScheduled(context) : null,
                  )
                else
                  AppListCard(
                    children: [
                      for (final day in days)
                        OccurrenceRow(
                          key: ValueKey('upcoming-${day.id}'),
                          occurrence: day,
                          answers: day.isWaiting ? RowAnswers.all : RowAnswers.none,
                        ),
                    ],
                  ),
                if (count > days.length)
                  Padding(
                    padding: const EdgeInsetsDirectional.only(top: AppSpacing.sm, start: AppSpacing.xs),
                    child: Text(
                      context.t('scheduled.widget.more', {'count': count - days.length}),
                      style: AppText.caption,
                    ),
                  ),
              ],
            );
          },
        ),
      ],
    );
  }
}
