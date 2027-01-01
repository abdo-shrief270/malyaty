import 'dart:async';

import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:lucide_icons_flutter/lucide_icons.dart';
import 'package:material_ui/material_ui.dart';

import '../../../app/app_strings.dart';
import '../../../core/api/api_failure.dart';
import '../../../core/money/money_formatter.dart';
import '../../../core/session/session_providers.dart';
import '../../../core/widgets/widgets.dart';
import '../../contacts/contacts_feature.dart' show openContact;
import '../../transactions/transactions_feature.dart' show EyeAction, FilterChoice, Loading, OfflineNotice, OwnerGuard;
import '../domain/project.dart';
import '../domain/work.dart';
import 'parts.dart';
import 'project_extras.dart';
import 'project_form_screen.dart';
import 'project_spending.dart';
import 'project_stages.dart';
import 'projects_providers.dart';
import 'work_loading.dart';
import 'work_words.dart';

/// Opens the screen of the project [id]. It needs `projects.view`.
Future<void> openProject(BuildContext context, String id) =>
    Navigator.of(context).push(MaterialPageRoute<void>(builder: (_) => OwnerGuard(child: ProjectScreen(id))));

/// One project: what it earned, its stages, what other features add (its hours, its invoices), what was spent on it, and
/// what may be done with it.
class ProjectScreen extends ConsumerStatefulWidget {
  const ProjectScreen(this.id, {super.key});

  final String id;

  @override
  ConsumerState<ProjectScreen> createState() => _ProjectScreenState();
}

class _ProjectScreenState extends ConsumerState<ProjectScreen> {
  bool _busy = false;

  /// Why the last change was refused. It stands where it was tried: the page is long.
  ({bool isStatus, Object error})? _refused;

  Future<void> _refresh() => Future.wait([
    ref.read(projectLoaderProvider(widget.id).notifier).refresh(),
    if (ref.read(canProvider('transactions.view'))) ref.read(earnedLoaderProvider(widget.id).notifier).refresh(),
  ]);

  /// Runs a write and says what was done.
  Future<bool> _run(Future<void> Function(ProjectChanges changes) write, String done, {required bool isStatus}) async {
    if (_busy) return false;
    setState(() {
      _busy = true;
      _refused = null;
    });
    // The answer may come after the user left the screen or the workspace.
    final messages = LateMessages(context);
    final container = ProviderScope.containerOf(context, listen: false);
    final owner = container.read(workOwnerProvider);
    bool isHere() => container.read(workOwnerProvider) == owner;
    try {
      await write(ref.read(projectChangesProvider.notifier));
      if (isHere()) messages.say(messages.strings.t(done));
      return mounted;
    } on ApiFailure catch (failure) {
      if (mounted && isPageOpen(context)) {
        setState(() => _refused = (isStatus: isStatus, error: failure));
      } else if (isHere() && failure is! UnauthenticatedFailure) {
        messages.say(leftWorkMessage(messages.strings, failure));
      }
      return false;
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  /// What few taps change most often.
  Future<void> _changeStatus(Project project) async {
    final picked = await showAppSheet<ProjectStatus>(
      context,
      title: context.t('projects.form.status'),
      builder: (context) => OwnerGuard(
        isSheet: true,
        child: AppListCard(
          children: [
            for (final status in ProjectStatus.values)
              AppListRow(
                key: ValueKey('pick-status-${status.name}'),
                title: context.t('projects.status.${status.name}'),
                trailing: status == project.status ? const ChosenMark() : null,
                onTap: () => Navigator.of(context).pop(status),
              ),
          ],
        ),
      ),
    );
    if (picked == null || picked == project.status || !mounted) return;
    await _run((changes) => changes.save(project.id, {'status': picked.name}), 'common.saved', isStatus: true);
  }

  Future<void> _delete(Project project) async {
    final confirmed = await showAppConfirm(
      context,
      title: context.t('projects.remove.title', {'title': isolate(project.name)}),
      message: context.t('projects.remove.text'),
      confirmLabel: context.t('projects.remove.action'),
      danger: true,
    );
    if (!confirmed || !mounted) return;
    final gone = await _run((changes) => changes.delete(project.id), 'projects.remove.done', isStatus: false);
    if (gone && mounted) closePage(context);
  }

  @override
  Widget build(BuildContext context) {
    ref.listen(projectProvider(widget.id), (before, now) {
      // Deleted by somebody else: the lists behind this screen still name it.
      if (now.error is NotFoundFailure && before?.error is! NotFoundFailure) {
        // Not while the providers are at it: the same answer may be loading the lists again right now.
        scheduleMicrotask(() {
          if (mounted) ref.read(projectChangesProvider.notifier).gone(widget.id);
        });
      }
    });
    final loaded = ref.watch(projectProvider(widget.id));
    final project = loaded.value?.value;
    final buttons = project == null ? const <Widget>[] : _buttons(context, project);
    return AppPage(
      title: project?.name ?? context.t('projects.one'),
      onRefresh: _refresh,
      actions: [if (project != null) const EyeAction()],
      bottom: buttons.isEmpty ? null : _Bottom(buttons),
      children: [
        if (loaded.error is NotFoundFailure)
          EmptyState(message: context.t('projects.gone'))
        else
          Loading<Loaded<Project>>(
            value: loaded,
            onRetry: () => ref.invalidate(projectLoaderProvider(widget.id)),
            builder: (context, loaded) =>
                Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: _content(context, loaded)),
          ),
      ],
    );
  }

  /// What is done most often, in reach of the thumb.
  List<Widget> _buttons(BuildContext context, Project project) {
    final bill = ref.watch(mayBillWorkProvider);
    final actions = [
      if (bill != null)
        (
          key: const Key('project-invoice'),
          icon: LucideIcons.filePlus,
          label: context.t('projects.actions.invoice'),
          onPressed: (BuildContext context, Project project) => bill(context, project: project),
        ),
      for (final action in ref.watch(projectActionsProvider)) ?action(context, ref, project),
    ];
    return [
      for (final (at, action) in actions.indexed)
        AppButton(
          key: action.key,
          label: action.label,
          icon: action.icon,
          kind: at == 0 ? AppButtonKind.primary : AppButtonKind.secondary,
          onPressed: () => action.onPressed(context, project),
        ),
    ];
  }

  List<Widget> _content(BuildContext context, Loaded<Project> loaded) {
    final (value: project, :stale) = loaded;
    final seesMoney = ref.watch(canProvider('transactions.view'));
    final earned = seesMoney ? ref.watch(earnedProvider(project.id)) : null;
    final isOld = stale || (earned?.value?.stale ?? false);
    return [
      if (isOld) OfflineNotice(onRetry: () => unawaited(_refresh())),
      _about(context, project),
      if (_refused case (isStatus: true, :final error)) WorkError(error),
      if (earned != null) ...[
        const SectionGap(),
        Loading<Loaded<Earned>>(
          value: earned,
          rows: 1,
          onRetry: () => ref.invalidate(earnedLoaderProvider(project.id)),
          builder: (context, loaded) => _EarnedFigure(loaded.value),
        ),
      ],
      const SectionGap(),
      _tiles(context, project, earned?.value?.value),
      const SectionGap(factor: 1.5),
      ProjectStages(project: project),
      for (final extra in ref.watch(projectExtrasProvider)) extra(context, project),
      if (seesMoney) ProjectSpending(project: project),
      if (project.notes case final notes?) ...[
        const SectionGap(factor: 1.5),
        SectionTitle(title: context.t('projects.form.notes')),
        const SizedBox(height: AppSpacing.sm),
        AppCard(
          child: Text(notes, key: const Key('project-notes'), style: AppText.body),
        ),
      ],
      const SectionGap(factor: 1.5),
      if (_refused case (isStatus: false, :final error)) WorkError(error),
      if (project.canUpdate)
        AppButton(
          key: const Key('project-edit'),
          label: context.t('projects.form.edit_title'),
          kind: AppButtonKind.secondary,
          icon: LucideIcons.pencil,
          onPressed: _busy ? null : () => changeProject(context, project),
        ),
      if (project.canDelete) ...[
        const SizedBox(height: AppSpacing.sm),
        AppButton(
          key: const Key('project-delete'),
          label: context.t('projects.remove.action'),
          kind: AppButtonKind.danger,
          icon: LucideIcons.trash2,
          onPressed: _busy ? null : () => _delete(project),
        ),
      ],
    ];
  }

  /// The client, how it is paid, and where it stands.
  Widget _about(BuildContext context, Project project) {
    final Project(:contact, :billing, :hourlyRate, :status) = project;
    final paid = [
      context.t('projects.billing.${billing.name}'),
      if (!project.isFixed && hourlyRate != null) ref.watch(moneyFormatterProvider).format(hourlyRate),
    ].join(' · ');
    final word = context.t('projects.status.${status.name}');
    return Wrap(
      spacing: AppSpacing.md,
      crossAxisAlignment: WrapCrossAlignment.center,
      children: [
        if (ref.watch(canProvider('contacts.view')))
          InkWell(
            key: const Key('project-contact'),
            onTap: () => openContact(context, contact.id),
            child: ConstrainedBox(
              constraints: const BoxConstraints(minHeight: AppSpacing.touch, minWidth: AppSpacing.touch),
              child: Align(
                widthFactor: 1,
                heightFactor: 1,
                alignment: AlignmentDirectional.centerStart,
                child: Text(contact.name, style: AppText.body.copyWith(color: AppColors.primary)),
              ),
            ),
          )
        else
          Text(contact.name, style: AppText.body),
        Text(paid, style: AppText.body.copyWith(color: AppColors.muted)),
        if (project.canUpdate)
          FilterChoice(
            key: const Key('project-status'),
            label: word,
            icon: LucideIcons.chevronDown,
            selected: false,
            onTap: () => _busy ? null : _changeStatus(project),
          )
        else
          StatusText(word, color: AppColors.muted),
      ],
    );
  }

  Widget _tiles(BuildContext context, Project project, Earned? earned) {
    final format = ref.watch(moneyFormatterProvider).format;
    final Project(:amounts, :budget, :stillToCome) = project;
    Widget tile(String label, Money money, {MoneySign sign = MoneySign.auto, Widget? under}) => MergeSemantics(
      child: StatTile(
        label: context.t(label),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          mainAxisSize: MainAxisSize.min,
          children: [
            MoneyText(money, style: AppText.statFigure, sign: sign),
            ?under,
          ],
        ),
      ),
    );
    return TileGrid(
      key: const Key('project-tiles'),
      children: [
        tile('projects.received', amounts.paid, sign: amounts.paid.amount > 0 ? MoneySign.incoming : MoneySign.auto),
        if (earned != null)
          tile(
            'projects.spent.title',
            earned.expenses,
            under: budget == null
                ? null
                : Text(context.t('projects.spent.budget', {'amount': format(budget)}), style: AppText.caption),
          ),
        tile(
          'projects.waiting',
          amounts.open,
          under: amounts.overdue.amount == 0
              ? null
              : StatusText(context.t('projects.late_of', {'amount': format(amounts.overdue)})),
        ),
        if (stillToCome != null) tile('projects.to_come', stillToCome),
      ],
    );
  }
}

/// The buttons side by side, or one under the other where their words would not fit.
class _Bottom extends StatelessWidget {
  const _Bottom(this.buttons);

  final List<Widget> buttons;

  @override
  Widget build(BuildContext context) => LayoutBuilder(
    builder: (context, constraints) => constraints.maxWidth / MediaQuery.textScalerOf(context).scale(1) >= 300
        ? Row(
            spacing: AppSpacing.sm,
            children: [for (final button in buttons) Expanded(child: button)],
          )
        : Column(mainAxisSize: MainAxisSize.min, spacing: AppSpacing.sm, children: buttons),
  );
}

/// What stays of what came in, said so that it is no riddle when it is less than nothing.
class _EarnedFigure extends ConsumerWidget {
  const _EarnedFigure(this.earned);

  final Earned earned;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final about = _about(context, ref);
    return Column(
      key: const Key('project-earned'),
      crossAxisAlignment: CrossAxisAlignment.start,
      children: [
        MergeSemantics(
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [
              Text(
                context.t(earned.profit.isNegative ? 'projects.earned.lost' : 'projects.earned.title'),
                style: AppText.heroLabel,
              ),
              MoneyText(earned.profit, style: AppText.heroFigure),
              if (about != null) Text(about, style: AppText.body.copyWith(color: AppColors.muted)),
            ],
          ),
        ),
        ConversionNote(isConverted: earned.isConverted, unconverted: earned.unconverted),
      ],
    );
  }

  String? _about(BuildContext context, WidgetRef ref) {
    final Earned(:income, :expenses, :perHour) = earned;
    if (income.amount == 0 && expenses.amount == 0) return context.t('projects.earned.nothing');
    final after = expenses.amount == 0 ? '' : '_after';
    final worked = earned.minutes?.worked ?? 0;
    if (perHour != null && perHour.amount > 0 && worked > 0) {
      final formatter = ref.watch(moneyFormatterProvider);
      final amount = formatter.format(wholeUnits(perHour, formatter.exponentOf(perHour.currency)));
      // Of little time the minutes are said too: 10,000 for 6 h 30 min is not 1,538 for each of 7 hours.
      if (worked < 600 && worked % 60 > 0) {
        return context.t('projects.earned.each_time$after', {
          'amount': amount,
          'time': duration(context.strings, worked),
        });
      }
      return counted(context.strings, 'projects.earned.each_hour$after', (worked + 30) ~/ 60, {'amount': amount});
    }
    return after.isEmpty ? null : context.t('projects.earned.after');
  }
}
