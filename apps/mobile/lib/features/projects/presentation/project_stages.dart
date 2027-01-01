import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:lucide_icons_flutter/lucide_icons.dart';
import 'package:material_ui/material_ui.dart';

import '../../../app/app_strings.dart';
import '../../../core/api/api_failure.dart';
import '../../../core/money/money_formatter.dart';
import '../../../core/session/session_providers.dart';
import '../../../core/widgets/widgets.dart';
import '../../contacts/contacts_feature.dart' show openDue;
import '../../transactions/transactions_feature.dart' show OnceKey, RecordRow, isLost;
import '../domain/project.dart';
import 'parts.dart';
import 'project_extras.dart';
import 'projects_providers.dart';
import 'stage_form_screen.dart';
import 'work_loading.dart';
import 'work_words.dart';

/// The stages of a project: what each is worth, and whether the client was asked for it and paid.
class ProjectStages extends ConsumerStatefulWidget {
  const ProjectStages({super.key, required this.project});

  final Project project;

  @override
  ConsumerState<ProjectStages> createState() => _ProjectStagesState();
}

class _ProjectStagesState extends ConsumerState<ProjectStages> {
  /// The stage that is being changed.
  String? _running;

  /// Why the last change of a stage was refused. It stands at that stage.
  ({String id, Object error})? _refused;

  /// One key for the money of each stage, for as long as nobody knows whether it was asked for.
  final _once = <String, OnceKey>{};

  Project get _project => widget.project;

  /// It is done and the client owes it ([isDone]), or not after all.
  Future<void> _move(Milestone stage, {required bool isDone}) async {
    if (_running != null) return;
    setState(() {
      _running = stage.id;
      _refused = null;
    });
    // The answer may come after the user left the screen or the workspace.
    final messages = LateMessages(context);
    final container = ProviderScope.containerOf(context, listen: false);
    final owner = container.read(workOwnerProvider);
    bool isHere() => container.read(workOwnerProvider) == owner;
    final changes = ref.read(projectChangesProvider.notifier);
    final once = _once.putIfAbsent(stage.id, OnceKey.new);
    final format = ref.read(moneyFormatterProvider).format;
    final projectId = _project.id;
    final done = isDone
        ? messages.strings.t('projects.stage.done', {
            'name': isolate(_project.contact.name),
            'amount': format(stage.amount),
          })
        : messages.strings.t('projects.stage.undone');
    try {
      isDone ? await changes.markDue(projectId, stage.id, once: once) : await changes.undoDue(projectId, stage.id);
      _once.remove(stage.id);
      if (isHere()) messages.say(done);
    } on ApiFailure catch (failure) {
      once.forgetIfStuck(failure, container.read(clockProvider)());
      if (!isHere() || failure is UnauthenticatedFailure) return;
      if (mounted &&
          isLost(failure) &&
          await _isNow(stage.id, isDone ? MilestoneStatus.due : MilestoneStatus.planned)) {
        // It is as it was wanted, by this or by somebody else. What is asked for after it is undone is something new.
        _once.remove(stage.id);
        if (isHere()) messages.say(done);
      } else if (mounted && isPageOpen(context)) {
        setState(() => _refused = (id: stage.id, error: failure));
      } else if (isHere()) {
        messages.say(leftWorkMessage(messages.strings, failure));
      }
    } finally {
      if (mounted) setState(() => _running = null);
    }
  }

  /// Whether the stage [id] has [status] now, by the answer that is asked for after every write.
  Future<bool> _isNow(String id, MilestoneStatus status) async {
    try {
      final now = await ref.read(projectLoaderProvider(_project.id).future);
      return !now.value.stale &&
          (now.value.value.milestones ?? const []).any((stage) => stage.id == id && stage.status == status);
    } on ApiFailure {
      return false;
    }
  }

  @override
  Widget build(BuildContext context) {
    final stages = _project.milestones ?? const <Milestone>[];
    final canAdd = _project.canUpdate;
    return Column(
      key: const Key('project-stages'),
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        SectionTitle(
          title: context.t('projects.stage.list'),
          actionLabel: canAdd ? context.t('projects.stage.add_title') : null,
          onAction: canAdd ? () => addStage(context, _project) : null,
        ),
        const SizedBox(height: AppSpacing.sm),
        if (stages.isEmpty)
          Text(
            context.t(canAdd ? 'projects.stage.empty' : 'projects.stage.empty_viewer'),
            style: AppText.body.copyWith(color: AppColors.muted),
          )
        else
          AppListCard(children: [for (final stage in stages) _row(context, stage)]),
      ],
    );
  }

  Widget _row(BuildContext context, Milestone stage) {
    final Milestone(:id, :invoice, :status, :dueId) = stage;
    final isIdle = _running == null;
    // A draft without a number is only "On a draft", which stands under it.
    final caption = [
      if (invoice?.number != null) invoiceName(context.strings, invoice!),
      ?_day(context, stage),
    ].join(' · ');
    final word = _status(context, stage);
    final bill = ref.watch(mayBillWorkProvider);
    final openInvoice = ref.watch(maySeeInvoiceProvider);
    // The API puts a stage on an invoice as long as nothing of it is paid.
    final canBill =
        bill != null &&
        _project.canUpdate &&
        invoice == null &&
        (status == MilestoneStatus.planned || (status == MilestoneStatus.due && stage.paid.amount == 0));
    Widget button(String key, String label, VoidCallback onPressed, {bool isRunning = false}) => Semantics(
      // Which stage it is about.
      label: '${context.t(label)}: ${stage.title}',
      button: true,
      excludeSemantics: true,
      onTap: isIdle ? onPressed : null,
      child: AppButton(
        key: ValueKey('$key-$id'),
        label: context.t(label),
        kind: AppButtonKind.secondary,
        expand: false,
        loading: isRunning && _running == id,
        onPressed: isIdle ? onPressed : null,
      ),
    );
    final buttons = [
      if (stage.canMarkDue)
        button('stage-done', 'projects.stage.it_is_done', () => _move(stage, isDone: true), isRunning: true),
      if (canBill)
        button('stage-bill', 'projects.actions.invoice', () => bill(context, project: _project, milestoneIds: [id])),
      if (status == MilestoneStatus.due && dueId != null && ref.watch(canProvider('dues.view')))
        button('stage-payments', 'projects.stage.payments', () => openDue(context, dueId)),
      if (stage.canUndo)
        button('stage-undo', 'projects.stage.undo', () => _move(stage, isDone: false), isRunning: true),
      if (invoice != null && openInvoice != null)
        button('stage-invoice', 'projects.stage.open_invoice', () => openInvoice(context, invoice.id)),
    ];
    final refused = _refused;
    return Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        RecordRow(
          key: ValueKey('stage-$id'),
          leading: _StageIcon(status),
          title: stage.title,
          amount: MoneyText(stage.amount, sign: MoneySign.none),
          lines: [
            if (caption.isNotEmpty) Text(caption, style: AppText.caption),
            if (word != null) StatusText(word.$1, color: word.$2),
            if (status == MilestoneStatus.due && stage.paid.amount > 0)
              Text(
                context.t('projects.stage.part_paid', {'amount': ref.watch(moneyFormatterProvider).format(stage.paid)}),
                style: AppText.caption,
              ),
          ],
          onTap: stage.canUpdate || stage.canDelete ? () => changeStage(context, _project, stage) : null,
        ),
        if (buttons.isNotEmpty)
          Padding(
            padding: const EdgeInsetsDirectional.fromSTEB(AppSpacing.cardPadding, 0, AppSpacing.cardPadding, 14),
            child: Wrap(spacing: AppSpacing.sm, runSpacing: AppSpacing.sm, children: buttons),
          ),
        if (refused != null && refused.id == id)
          Padding(
            padding: const EdgeInsetsDirectional.symmetric(horizontal: AppSpacing.cardPadding),
            child: WorkError(refused.error),
          ),
      ],
    );
  }

  String? _day(BuildContext context, Milestone stage) {
    final Milestone(:invoice, :dueOn, :status) = stage;
    String day(String date) => formatIsoDay(context.strings, date);
    if (invoice != null) {
      return invoice.isOpen && invoice.dueOn != null ? context.t('work.due_on', {'date': day(invoice.dueOn!)}) : null;
    }
    if (dueOn == null) return null;
    return switch (status) {
      MilestoneStatus.planned => context.t('projects.stage.planned_for', {'date': day(dueOn)}),
      MilestoneStatus.due => context.t(stage.isOverdue ? 'work.was_due_on' : 'work.due_on', {'date': day(dueOn)}),
      _ => day(dueOn),
    };
  }

  /// Where it stands, in a word. Nothing for one that is only planned.
  (String, Color)? _status(BuildContext context, Milestone stage) => switch (stage.status) {
    MilestoneStatus.paid => (context.t('projects.stage.status.paid'), AppColors.positive),
    MilestoneStatus.invoiced => (context.t('projects.stage.status.invoiced'), AppColors.primaryStrong),
    MilestoneStatus.due when stage.isOverdue => (context.t('projects.stage.status.late'), AppColors.attention),
    MilestoneStatus.due => (context.t('projects.stage.status.due'), AppColors.ink),
    MilestoneStatus.planned when stage.invoice != null => (context.t('projects.stage.status.draft'), AppColors.muted),
    MilestoneStatus.planned => null,
  };
}

class _StageIcon extends StatelessWidget {
  const _StageIcon(this.status);

  final MilestoneStatus status;

  @override
  Widget build(BuildContext context) {
    final (icon, color, ground) = switch (status) {
      MilestoneStatus.paid => (LucideIcons.check, AppColors.onPrimary, AppColors.positive),
      MilestoneStatus.invoiced => (LucideIcons.fileText, AppColors.primaryStrong, AppColors.primarySoft),
      MilestoneStatus.due => (LucideIcons.coins, AppColors.primaryStrong, AppColors.primarySoft),
      MilestoneStatus.planned => (LucideIcons.flag, AppColors.muted, AppColors.ground),
    };
    return ExcludeSemantics(
      child: Container(
        width: 40,
        height: 40,
        alignment: Alignment.center,
        decoration: BoxDecoration(color: ground, shape: BoxShape.circle),
        child: Icon(icon, size: 18, color: color),
      ),
    );
  }
}
