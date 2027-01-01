import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:lucide_icons_flutter/lucide_icons.dart';
import 'package:material_ui/material_ui.dart';

import '../../../app/app_strings.dart';
import '../../../core/api/api_failure.dart';
import '../../../core/money/money_formatter.dart';
import '../../../core/session/session_providers.dart';
import '../../../core/widgets/widgets.dart';
import '../../transactions/transactions_feature.dart'
    show EyeAction, FilterChips, FilterChoice, LoadError, Loading, OfflineNotice, OwnerGuard;
import '../domain/project.dart';
import '../domain/work.dart';
import 'parts.dart';
import 'project_form_screen.dart';
import 'project_screen.dart';
import 'projects_providers.dart';
import 'work_loading.dart';
import 'work_words.dart';

/// Opens the list of projects as a page. It needs `projects.view`.
Future<void> openProjects(BuildContext context, {ProjectShow show = ProjectShow.active}) => Navigator.of(context).push(
  MaterialPageRoute<void>(
    builder: (_) => OwnerGuard(child: ProjectsScreen(show: show)),
  ),
);

/// The `projects` entry of the navigation: what is worked on, newest first, with what came in and what the client still
/// owes.
class ProjectsScreen extends ConsumerWidget {
  const ProjectsScreen({super.key, this.show = ProjectShow.active});

  final ProjectShow show;

  // Another workspace starts anew.
  @override
  Widget build(BuildContext context, WidgetRef ref) =>
      _Projects(key: ValueKey(ref.watch(workOwnerProvider)), show: show);
}

class _Projects extends ConsumerStatefulWidget {
  const _Projects({super.key, required this.show});

  final ProjectShow show;

  @override
  ConsumerState<_Projects> createState() => _ProjectsState();
}

class _ProjectsState extends ConsumerState<_Projects> {
  static const _chips = [ProjectShow.active, ProjectShow.lead, ProjectShow.done, ProjectShow.all];

  late ProjectShow _show = widget.show;

  ProjectQuery get _query => (show: _show, contactId: null, search: '');

  void _retry() => ref.invalidate(projectFeedLoaderProvider(_query));

  Future<void> _add() async {
    final added = await addProject(context);
    if (added != null && mounted) await openProject(context, added.id);
  }

  @override
  Widget build(BuildContext context) {
    final feed = ref.watch(projectFeedProvider(_query));
    final title = context.t('nav.projects');
    if (!feed.hasValue && feed.error is ForbiddenFailure) {
      return AppPage(
        title: title,
        children: [LoadError(feed.error!, onRetry: _retry)],
      );
    }
    final canAdd = ref.watch(canProvider('projects.create'));
    return AppPage(
      title: title,
      actions: const [EyeAction()],
      onRefresh: () => ref.read(projectFeedLoaderProvider(_query).notifier).refresh(),
      bottom: canAdd
          ? AppButton(
              key: const Key('projects-add'),
              label: context.t('projects.add'),
              icon: LucideIcons.plus,
              onPressed: _add,
            )
          : null,
      children: [
        FilterChips(
          label: context.t('projects.chips.label'),
          children: [
            for (final show in _chips)
              FilterChoice(
                key: ValueKey('projects-${show.name}'),
                label: context.t('projects.chips.${show.name}'),
                selected: show == _show,
                onTap: () => setState(() => _show = show),
              ),
          ],
        ),
        const SizedBox(height: AppSpacing.md),
        Loading<WorkFeed<Project>>(
          value: feed,
          onRetry: _retry,
          builder: (context, feed) => Column(
            crossAxisAlignment: CrossAxisAlignment.stretch,
            children: [
              if (feed.fromCache) OfflineNotice(onRetry: _retry),
              if (feed.items.isEmpty)
                EmptyState(
                  message: context.t(switch (_show) {
                    ProjectShow.lead || ProjectShow.done => 'projects.none_here',
                    _ => canAdd ? 'projects.empty' : 'projects.empty_viewer',
                  }),
                ),
              for (final (at, project) in feed.items.indexed) ...[
                if (at > 0) const SectionGap(factor: 0.7),
                ProjectCard(
                  key: ValueKey('project-${project.id}'),
                  project: project,
                  onTap: () => openProject(context, project.id),
                ),
              ],
              MoreButton(feed: feed, onMore: ref.read(projectFeedLoaderProvider(_query).notifier).loadMore),
            ],
          ),
        ),
      ],
    );
  }
}

/// A project in the list: what came in of what was agreed, what the client still owes, and the hours.
class ProjectCard extends ConsumerWidget {
  const ProjectCard({super.key, required this.project, required this.onTap});

  final Project project;
  final VoidCallback onTap;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final format = ref.watch(moneyFormatterProvider).format;
    final Project(:amounts, :price, :hourlyRate, :status, :minutes) = project;
    final (owed, color) = switch (amounts) {
      ProjectAmounts(:final overdue) when overdue.amount > 0 => (
        context.t('projects.late_of', {'amount': format(overdue)}),
        AppColors.attention,
      ),
      ProjectAmounts(:final open) when open.amount > 0 => (
        context.t('projects.waiting_of', {'amount': format(open)}),
        AppColors.ink,
      ),
      _ => (context.t('projects.nothing_waiting'), AppColors.muted),
    };
    Widget ends(Widget start, Widget? end) => Wrap(
      alignment: WrapAlignment.spaceBetween,
      crossAxisAlignment: WrapCrossAlignment.center,
      spacing: AppSpacing.md,
      children: [start, ?end],
    );
    return MergeSemantics(
      child: Material(
        color: AppColors.surface,
        borderRadius: BorderRadius.circular(AppRadius.card),
        clipBehavior: Clip.antiAlias,
        child: InkWell(
          onTap: onTap,
          child: Padding(
            padding: const EdgeInsetsDirectional.all(AppSpacing.cardPadding),
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.stretch,
              children: [
                Text(project.name, style: AppText.sectionTitle),
                Text(
                  '${isolate(project.contact.name)} · ${context.t('projects.billing.${project.billing.name}')}',
                  style: AppText.caption,
                ),
                // Of the usual ones the chip over the list says enough.
                if (status != ProjectStatus.active && status != ProjectStatus.done)
                  StatusText(context.t('projects.status.${status.name}'), color: AppColors.muted),
                const SizedBox(height: AppSpacing.md),
                MoneyText(amounts.paid, style: AppText.statFigure),
                if (project.isFixed && price != null) ...[
                  const SizedBox(height: AppSpacing.xs),
                  WorkProgress(percentOf(amounts.paid.amount, price.amount)),
                  const SizedBox(height: 6),
                ],
                ends(
                  Text(
                    !project.isFixed && hourlyRate != null
                        ? context.t('projects.received_hourly', {'amount': format(hourlyRate)})
                        : context.t('projects.received'),
                    style: AppText.caption,
                  ),
                  project.isFixed && price != null
                      ? Text(context.t('projects.of', {'amount': format(price)}), style: AppText.caption)
                      : null,
                ),
                const Padding(
                  padding: EdgeInsetsDirectional.symmetric(vertical: AppSpacing.md),
                  child: Divider(),
                ),
                ends(
                  Text(owed, style: AppText.button.copyWith(color: color)),
                  minutes == null
                      ? null
                      : Text(
                          context.t('projects.worked', {'time': roughly(context.strings, minutes.worked)}),
                          style: AppText.caption,
                        ),
                ),
              ],
            ),
          ),
        ),
      ),
    );
  }
}
