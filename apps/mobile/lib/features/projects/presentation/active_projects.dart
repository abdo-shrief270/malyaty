import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:lucide_icons_flutter/lucide_icons.dart';
import 'package:material_ui/material_ui.dart';

import '../../../app/app_strings.dart';
import '../../../core/money/money_formatter.dart';
import '../../../core/session/session_providers.dart';
import '../../../core/widgets/widgets.dart';
import '../../transactions/transactions_feature.dart' show Loading;
import '../domain/project.dart';
import '../domain/work.dart';
import 'parts.dart';
import 'project_form_screen.dart';
import 'project_screen.dart';
import 'projects_providers.dart';
import 'projects_screen.dart';
import 'work_words.dart';

/// The home widget `projects_active`: what is being worked on, and how far it is paid.
class ActiveProjects extends ConsumerWidget {
  const ActiveProjects({super.key});

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final loaded = ref.watch(activeProjectsProvider);
    // The API has nothing for it: the member may not see it any more.
    if (loaded.hasValue && loaded.value == null) return const SizedBox.shrink();
    final hasSome = loaded.value?.isNotEmpty ?? false;
    final canAdd = ref.watch(canProvider('projects.create'));
    Future<void> add() async {
      final added = await addProject(context);
      if (added != null && context.mounted) await openProject(context, added.id);
    }

    return Column(
      key: const Key('projects-active'),
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        SectionTitle(
          title: context.t('projects.widget.title'),
          actionLabel: hasSome ? context.t('projects.see_all') : null,
          onAction: hasSome ? () => openProjects(context) : null,
        ),
        const SizedBox(height: AppSpacing.sm),
        Loading<List<Project>?>(
          value: loaded,
          rows: 2,
          onRetry: () => ref.invalidate(activeProjectsLoaderProvider),
          builder: (context, projects) => projects!.isEmpty
              ? EmptyState(
                  message: context.t('projects.empty_viewer'),
                  actionLabel: canAdd ? context.t('projects.add') : null,
                  actionIcon: LucideIcons.plus,
                  onAction: canAdd ? add : null,
                )
              : AppListCard(
                  children: [
                    for (final project in projects)
                      _Row(
                        key: ValueKey('active-${project.id}'),
                        project: project,
                        onTap: () => openProject(context, project.id),
                      ),
                  ],
                ),
        ),
      ],
    );
  }
}

class _Row extends ConsumerWidget {
  const _Row({super.key, required this.project, required this.onTap});

  final Project project;
  final VoidCallback onTap;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final Project(:price, :amounts, :stageCount, :paidStageCount) = project;
    final percent = stageCount > 0
        ? percentOf(paidStageCount, stageCount)
        : price == null
        ? null
        : percentOf(amounts.paid.amount, price.amount);
    final words = LayoutBuilder(
      builder: (context, constraints) {
        final about = Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          mainAxisSize: MainAxisSize.min,
          children: [
            Text(_about(context, ref), style: AppText.button.copyWith(color: AppColors.ink)),
            if (percent != null) ...[const SizedBox(height: 6), WorkProgress(percent, color: AppColors.primary)],
          ],
        );
        final name = Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          mainAxisSize: MainAxisSize.min,
          children: [
            Text(project.name, style: AppText.rowTitle),
            Text(project.contact.name, style: AppText.caption),
          ],
        );
        final beside = constraints.maxWidth / MediaQuery.textScalerOf(context).scale(1) >= 260;
        return beside
            ? Row(
                spacing: AppSpacing.lg,
                children: [
                  Expanded(child: name),
                  SizedBox(width: constraints.maxWidth * 0.42, child: about),
                ],
              )
            : Column(crossAxisAlignment: CrossAxisAlignment.stretch, spacing: AppSpacing.sm, children: [name, about]);
      },
    );
    return MergeSemantics(
      child: InkWell(
        onTap: onTap,
        child: ConstrainedBox(
          constraints: const BoxConstraints(minHeight: AppSpacing.rowMinHeight),
          child: Padding(
            padding: const EdgeInsetsDirectional.symmetric(horizontal: AppSpacing.cardPadding, vertical: AppSpacing.md),
            child: Center(child: words),
          ),
        ),
      ),
    );
  }

  /// The best that can be said about it in a few words.
  String _about(BuildContext context, WidgetRef ref) {
    final format = ref.watch(moneyFormatterProvider).format;
    final Project(:price, :hourlyRate, :amounts, :stageCount, :paidStageCount) = project;
    if (stageCount > 0) {
      return counted(context.strings, 'projects.widget.stages', paidStageCount, {'total': stageCount});
    }
    if (!project.isFixed && hourlyRate != null) {
      return context.t('projects.widget.hourly', {'amount': format(hourlyRate)});
    }
    return price == null
        ? context.t('projects.widget.no_price')
        : context.t('projects.widget.paid_of', {'paid': format(amounts.paid), 'amount': format(price)});
  }
}
