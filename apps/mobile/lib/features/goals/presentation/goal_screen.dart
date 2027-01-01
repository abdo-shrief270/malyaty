import 'dart:async';

import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:lucide_icons_flutter/lucide_icons.dart';
import 'package:material_ui/material_ui.dart';

import '../../../app/app_strings.dart';
import '../../../core/api/api_failure.dart';
import '../../../core/session/session_providers.dart';
import '../../../core/widgets/widgets.dart';
import '../../accounts/accounts_feature.dart' show AccountScreen;
import '../../projects/projects_feature.dart' show Loaded, TileGrid, WorkError, isolate, workOwnerProvider;
import '../../transactions/transactions_feature.dart' show EyeAction, Loading, OfflineNotice, OwnerGuard;
import '../domain/goal.dart';
import 'contribution_form_screen.dart';
import 'goal_contributions.dart';
import 'goal_form_screen.dart';
import 'goals_providers.dart';
import 'parts.dart';

/// Opens the screen of the goal [id]. It needs `goals.view`.
Future<void> openGoal(BuildContext context, String id) =>
    Navigator.of(context).push(MaterialPageRoute<void>(builder: (_) => OwnerGuard(child: _GoalScreen(id))));

/// One goal: how much of it is there, what it takes, what was put in, and what may be done with it.
class _GoalScreen extends ConsumerStatefulWidget {
  const _GoalScreen(this.id);

  final String id;

  @override
  ConsumerState<_GoalScreen> createState() => _GoalScreenState();
}

class _GoalScreenState extends ConsumerState<_GoalScreen> {
  /// Which button is working.
  String? _busy;

  /// The goal while it is deleted: it stays on the screen until the screen is closed.
  Goal? _leaving;

  /// Why the last change was refused. It stands where it was tried.
  ({String button, Object error})? _refused;

  Future<void> _refresh() => Future.wait([
    ref.read(goalLoaderProvider(widget.id).notifier).refresh(),
    ref.read(contributionFeedLoaderProvider(widget.id).notifier).refresh(),
  ]);

  /// Runs a write and says what was done.
  Future<bool> _run(String button, Future<void> Function(GoalChanges changes) write, String done) async {
    if (_busy != null) return false;
    setState(() {
      _busy = button;
      _refused = null;
    });
    // The answer may come after the user left the screen or the workspace.
    final messages = LateMessages(context);
    final container = ProviderScope.containerOf(context, listen: false);
    final owner = container.read(workOwnerProvider);
    bool isHere() => container.read(workOwnerProvider) == owner;
    try {
      await write(ref.read(goalChangesProvider.notifier));
      if (isHere()) messages.say(messages.strings.t(done));
      return mounted;
    } on ApiFailure catch (failure) {
      if (mounted && isPageOpen(context)) {
        setState(() => _refused = (button: button, error: failure));
      } else if (isHere() && failure is! UnauthenticatedFailure) {
        messages.say(leftGoalMessage(messages.strings, failure));
      }
      return false;
    } finally {
      if (mounted) setState(() => _busy = null);
    }
  }

  Future<void> _archive(Goal goal) async {
    final confirmed = await showAppConfirm(
      context,
      title: context.t('goals.archive.ask', {'name': isolate(goal.name)}),
      message: context.t('goals.archive.text'),
      confirmLabel: context.t('goals.archive.action'),
    );
    if (!confirmed || !mounted) return;
    final gone = await _run('archive', (changes) => changes.save(goal.id, {'is_archived': true}), 'goals.archive.done');
    if (gone && mounted) closePage(context);
  }

  Future<void> _restore(Goal goal) =>
      _run('restore', (changes) => changes.save(goal.id, {'is_archived': false}), 'goals.archive.restored');

  Future<void> _delete(Goal goal) async {
    final confirmed = await showAppConfirm(
      context,
      title: context.t('goals.remove.ask', {'name': isolate(goal.name)}),
      message: context.t('goals.remove.text'),
      confirmLabel: context.t('goals.remove.action'),
      danger: true,
    );
    if (!confirmed || !mounted) return;
    _leaving = goal;
    final gone = await _run('delete', (changes) => changes.delete(goal.id), 'goals.remove.done');
    if (gone && mounted) return closePage(context);
    if (mounted) setState(() => _leaving = null);
  }

  @override
  Widget build(BuildContext context) {
    ref.listen(goalProvider(widget.id), (before, now) {
      // Deleted by somebody else: the lists behind this screen still name it.
      if (now.error is NotFoundFailure && before?.error is! NotFoundFailure) {
        // Not while the providers are at it: the same answer may be loading the lists again right now.
        scheduleMicrotask(() {
          // Every list was told when it was deleted here.
          if (mounted && ref.read(goalChangesProvider)?.goneId != widget.id) {
            ref.read(goalChangesProvider.notifier).gone(widget.id);
          }
        });
      }
    });
    final now = ref.watch(goalProvider(widget.id));
    final loaded = _leaving == null ? now : AsyncData((value: _leaving!, stale: false));
    final goal = loaded.value?.value;
    return AppPage(
      title: goal?.name ?? context.t('goals.one'),
      onRefresh: _refresh,
      actions: [if (goal != null) const EyeAction()],
      bottom: goal != null && goal.canContribute
          ? AppButton(
              key: const Key('goal-put'),
              label: context.t('goals.put_aside'),
              icon: LucideIcons.plus,
              onPressed: () => putAside(context, goal: goal),
            )
          : null,
      children: [
        if (loaded.error is NotFoundFailure)
          EmptyState(message: context.t('goals.gone'))
        else
          Loading<Loaded<Goal>>(
            value: loaded,
            onRetry: () => ref.invalidate(goalLoaderProvider(widget.id)),
            builder: (context, loaded) =>
                Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: _content(context, loaded)),
          ),
      ],
    );
  }

  List<Widget> _content(BuildContext context, Loaded<Goal> loaded) {
    final (value: goal, :stale) = loaded;
    final mayRestore = goal.isArchived && goal.canUpdate;
    return [
      if (stale) OfflineNotice(onRetry: () => unawaited(_refresh())),
      if (goal.isArchived) ...[
        NoticeCard(
          key: const Key('goal-archived'),
          icon: LucideIcons.archive,
          message: context.t('goals.archive.is'),
          actionLabel: mayRestore ? context.t('goals.archive.restore') : null,
          onAction: mayRestore ? () => _restore(goal) : null,
        ),
        const SizedBox(height: AppSpacing.sm),
        _problem('restore'),
        const SizedBox(height: AppSpacing.sm),
      ],
      MergeSemantics(
        child: Column(
          key: const Key('goal-saved'),
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            Text(context.t('goals.saved'), style: AppText.heroLabel),
            MoneyText(goal.saved, style: AppText.heroFigure),
            Text(goalAbout(context, ref, goal), style: AppText.body.copyWith(color: AppColors.muted)),
            if (goal.isReached) GoalHint(goal),
          ],
        ),
      ),
      const SizedBox(height: AppSpacing.md),
      GoalProgress(goal),
      const SectionGap(),
      _tiles(context, goal),
      const SectionGap(factor: 1.5),
      GoalContributions(goal),
      const SectionGap(factor: 1.5),
      if (goal.canUpdate) ...[
        AppButton(
          key: const Key('goal-edit'),
          label: context.t('goals.form.edit_title'),
          kind: AppButtonKind.secondary,
          icon: LucideIcons.pencil,
          onPressed: _busy == null ? () => changeGoal(context, goal) : null,
        ),
        if (!goal.isArchived) ...[
          const SizedBox(height: AppSpacing.sm),
          AppButton(
            key: const Key('goal-archive'),
            label: context.t('goals.archive.action'),
            kind: AppButtonKind.secondary,
            icon: LucideIcons.archive,
            loading: _busy == 'archive',
            onPressed: _busy == null ? () => _archive(goal) : null,
          ),
          _problem('archive'),
        ],
      ],
      if (goal.canDelete) ...[
        const SizedBox(height: AppSpacing.sm),
        AppButton(
          key: const Key('goal-delete'),
          label: context.t('goals.remove.action'),
          kind: AppButtonKind.danger,
          icon: LucideIcons.trash2,
          loading: _busy == 'delete',
          onPressed: _busy == null ? () => _delete(goal) : null,
        ),
        _problem('delete'),
      ],
    ];
  }

  Widget _problem(String button) => switch (_refused) {
    (button: final tried, :final error) when tried == button => Padding(
      padding: const EdgeInsetsDirectional.only(top: AppSpacing.sm),
      child: WorkError(error, codes: goalCodes),
    ),
    _ => const SizedBox.shrink(),
  };

  Widget _tiles(BuildContext context, Goal goal) {
    final Goal(:missing, :monthly, :monthsLeft, :account) = goal;
    Widget amount(String label, Money money) => MergeSemantics(
      child: StatTile(
        label: context.t(label),
        child: MoneyText(money, style: AppText.statFigure),
      ),
    );
    final seesAccounts = ref.watch(canProvider('accounts.view'));
    return TileGrid(
      key: const Key('goal-tiles'),
      children: [
        if (!goal.isReached) amount('goals.missing', missing),
        if (!goal.isReached && monthly != null && (monthsLeft ?? 0) > 0) amount('goals.each_month', monthly),
        if (account != null)
          StatTile(
            key: const Key('goal-account'),
            label: context.t('goals.kept_in'),
            onTap: seesAccounts
                ? () async {
                    await Navigator.of(context)
                        .push(MaterialPageRoute<void>(builder: (_) => AccountScreen(id: account.id)));
                    // It may have another name now.
                    if (mounted) unawaited(ref.read(goalLoaderProvider(goal.id).notifier).refresh());
                  }
                : null,
            child: Text(
              account.name,
              style: AppText.sectionTitle.copyWith(color: seesAccounts ? AppColors.primary : AppColors.ink),
            ),
          ),
      ],
    );
  }
}
