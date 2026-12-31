import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:lucide_icons_flutter/lucide_icons.dart';
import 'package:material_ui/material_ui.dart';

import '../../../app/app_strings.dart';
import '../../../core/session/session_providers.dart';
import '../../../core/widgets/widgets.dart';
import '../../projects/projects_feature.dart';
import '../../transactions/transactions_feature.dart' show Loading;
import '../domain/time_entry.dart';
import 'parts.dart';
import 'time_form_screen.dart';
import 'time_providers.dart';
import 'time_screen.dart';

/// Puts the time on a project on its screen, and the button that adds some.
void addTimeToProjects(WidgetRef ref) {
  ref.read(projectExtrasProvider.notifier).add((_, project) => ProjectTime(project: project));
  ref
      .read(projectActionsProvider.notifier)
      .add(
        (context, ref, project) => !ref.watch(canAddTimeProvider)
            ? null
            : (
                key: const Key('project-add-time'),
                icon: LucideIcons.clock,
                label: context.t('time.quick'),
                onPressed: (context, project) => addTime(context, project: project),
              ),
      );
}

/// The newest time on a project, with the way to all of it. Nothing without `time_tracking.view`.
class ProjectTime extends ConsumerWidget {
  const ProjectTime({super.key, required this.project});

  final Project project;

  static const _count = 3;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    if (!ref.watch(canProvider('time_tracking.view'))) return const SizedBox.shrink();
    final query = timeOf(project.id);
    final feed = ref.watch(timeFeedProvider(query));
    final hasSome = feed.value?.items.isNotEmpty ?? false;
    final canAdd = ref.watch(canAddTimeProvider);
    return Column(
      key: const Key('project-time'),
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        const SectionGap(factor: 1.5),
        SectionTitle(
          title: context.t('time.of_project.title'),
          actionLabel: hasSome ? context.t('projects.see_all') : null,
          onAction: hasSome ? () => openTime(context, project: project) : null,
        ),
        const SizedBox(height: AppSpacing.sm),
        Loading<WorkFeed<TimeEntry>>(
          value: feed,
          rows: 2,
          onRetry: () => ref.invalidate(timeFeedLoaderProvider(query)),
          builder: (context, feed) => feed.items.isEmpty
              ? Text(
                  context.t(canAdd ? 'time.of_project.empty' : 'time.of_project.empty_viewer'),
                  style: AppText.body.copyWith(color: AppColors.muted),
                )
              : AppListCard(
                  children: [
                    for (final entry in feed.items.take(_count))
                      TimeRow(key: ValueKey('time-${entry.id}'), entry: entry, withDay: true),
                  ],
                ),
        ),
      ],
    );
  }
}
