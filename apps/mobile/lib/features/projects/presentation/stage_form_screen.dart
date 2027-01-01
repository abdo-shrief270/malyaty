import 'package:flutter/foundation.dart' show mapEquals;
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:lucide_icons_flutter/lucide_icons.dart';
import 'package:material_ui/material_ui.dart';

import '../../../app/app_strings.dart';
import '../../../core/api/api_failure.dart';
import '../../../core/api/json.dart';
import '../../../core/privacy/balance_visibility.dart';
import '../../../core/widgets/widgets.dart';
import '../../currency/currency_feature.dart' show AmountField, currenciesProvider, pickDay;
import '../../transactions/transactions_feature.dart'
    show OwnerGuard, PickRow, RecordRow, UnsureNotice, isLost, partError, todayOnPhone;
import '../domain/project.dart';
import 'parts.dart';
import 'projects_providers.dart';
import 'work_loading.dart';
import 'work_words.dart';

/// Adds a stage to [project]. It needs its `canUpdate`.
Future<void> addStage(BuildContext context, Project project) => _open(context, project, null);

/// Changes [stage] of [project] or deletes it, as far as its `can` allows.
Future<void> changeStage(BuildContext context, Project project, Milestone stage) => _open(context, project, stage);

Future<void> _open(BuildContext context, Project project, Milestone? stage) => Navigator.of(context).push(
  MaterialPageRoute<void>(
    builder: (_) => OwnerGuard(
      child: _StageForm(project: project, stage: stage),
    ),
  ),
);

class _StageForm extends ConsumerStatefulWidget {
  const _StageForm({required this.project, required this.stage});

  final Project project;

  /// Null for a new one.
  final Milestone? stage;

  @override
  ConsumerState<_StageForm> createState() => _StageFormState();
}

class _StageFormState extends ConsumerState<_StageForm> {
  late final _title = TextEditingController(text: widget.stage?.title);
  late Money? _amount = widget.stage?.amount;
  late String? _dueOn = widget.stage?.dueOn;

  /// The amount of a stage that exists stays hidden here too, until the person wants to change it.
  late bool _amountShown = widget.stage == null || !ref.read(balanceHiddenProvider);
  bool _touched = false;

  /// Which button is working.
  String? _busy;
  Object? _error;

  /// Nobody knows whether the new stage was added, and nothing keeps the API from adding it twice: it is sent again only
  /// on purpose.
  ApiFailure? _unsure;
  WorkTried _tried = WorkTried.save;
  late final Json _before = _now();

  static const _fields = ['title', 'amount', 'due_on'];

  @override
  void initState() {
    super.initState();
    _before;
  }

  @override
  void dispose() {
    _title.dispose();
    super.dispose();
  }

  Json _now() => {'title': _title.text.trim(), 'amount': _amount, 'due_on': _dueOn};

  /// Runs a write and closes the form. What was tried decides what a lost answer means.
  Future<void> _run(
    String button,
    WorkTried tried,
    Future<void> Function(ProjectChanges changes) write,
    String done,
  ) async {
    setState(() {
      _busy = button;
      _error = null;
      _unsure = null;
      _tried = tried;
    });
    // The answer may come after the user left the form or the workspace.
    final messages = LateMessages(context);
    final container = ProviderScope.containerOf(context, listen: false);
    final owner = container.read(workOwnerProvider);
    bool isHere() => container.read(workOwnerProvider) == owner;
    try {
      await write(ref.read(projectChangesProvider.notifier));
      if (!isHere()) return;
      messages.say(messages.strings.t(done));
      if (mounted) closePage<void>(context);
    } on ApiFailure catch (failure) {
      if (mounted && isPageOpen(context)) {
        setState(() {
          _busy = null;
          tried == WorkTried.addStage && isLost(failure) ? _unsure = failure : _error = failure;
        });
      } else if (isHere() && failure is! UnauthenticatedFailure) {
        messages.say(leftWorkMessage(messages.strings, failure, tried: tried));
      }
    }
  }

  Future<void> _save() async {
    final amount = _amount;
    final missing = {
      if (_title.text.trim().isEmpty) 'title': context.t('projects.stage.missing_title'),
      if (amount == null)
        'amount': context.t('validation.required')
      else if (amount.amount <= 0)
        'amount': context.t('transactions.error.amount'),
    };
    if (missing.isNotEmpty) return setState(() => _error = localValidation(missing));
    final stage = widget.stage;
    final Json body = {
      for (final MapEntry(:key, :value) in _now().entries)
        if (stage == null ? value != null : value != _before[key]) key: value is Money ? value.toJson() : value,
    };
    if (body.isEmpty) return closePage<void>(context);
    final projectId = widget.project.id;
    await (stage == null
        ? _run('save', WorkTried.addStage, (changes) => changes.addMilestone(projectId, body), 'projects.stage.added')
        : _run('save', WorkTried.save, (changes) => changes.saveMilestone(projectId, stage.id, body), 'common.saved'));
  }

  Future<void> _delete(Milestone stage) async {
    final confirmed = await showAppConfirm(
      context,
      title: context.t('projects.stage.remove_title', {'title': isolate(stage.title)}),
      message: context.t('projects.stage.remove_text'),
      confirmLabel: context.t('projects.stage.remove'),
      danger: true,
    );
    if (!confirmed || !mounted) return;
    await _run(
      'delete',
      WorkTried.act,
      (changes) => changes.deleteMilestone(widget.project.id, stage.id),
      'projects.stage.removed',
    );
  }

  Future<void> _pickDay() async {
    final today = todayOnPhone(ref);
    final picked = await pickDay(
      context,
      current: _dueOn ?? today,
      first: firstWorkDay,
      last: lastWorkDay,
      today: today,
    );
    if (picked != null && mounted) setState(() => _dueOn = picked);
  }

  @override
  Widget build(BuildContext context) {
    // The field learns from it how many decimals a currency has.
    ref.watch(currenciesProvider);
    final stage = widget.stage;
    final day = _dueOn;
    return LeaveGuard(
      unsaved: _touched || !mapEquals(_now(), _before),
      saving: _busy != null,
      child: AppPage(
        title: context.t(stage == null ? 'projects.stage.add_title' : 'projects.stage.edit_title'),
        bottom: Column(
          mainAxisSize: MainAxisSize.min,
          crossAxisAlignment: CrossAxisAlignment.stretch,
          children: [
            WorkError(_error, fields: _fields, tried: _tried),
            if (stage == null || stage.canUpdate)
              AppButton(
                key: const Key('stage-save'),
                label: context.t(stage == null ? 'projects.stage.add_title' : 'common.save'),
                loading: _busy == 'save',
                onPressed: _busy == null && _unsure == null ? _save : null,
              ),
          ],
        ),
        children: [
          if (_unsure case final failure?) ...[
            UnsureNotice(
              failure,
              isStuck: true,
              message: context.t('projects.stage.unsure_new'),
              lookLabel: context.t('projects.stage.unsure_look'),
              againLabel: context.t('projects.unsure.again'),
              lookPermission: 'projects.view',
              // The stages are on the page behind this one.
              onLook: () => Navigator.of(context).maybePop(),
              onAgain: _busy == null ? _save : null,
            ),
            const SectionGap(),
          ] else if (stage == null) ...[
            Text(context.t('projects.stage.text'), style: AppText.body.copyWith(color: AppColors.muted)),
            const SectionGap(),
          ],
          AppTextField(
            key: const Key('stage-title'),
            controller: _title,
            label: context.t('projects.stage.title'),
            hint: context.t('projects.stage.title_hint'),
            error: partError(_error, 'title'),
            maxLength: 150,
            autofocus: stage == null,
            textInputAction: TextInputAction.next,
            onChanged: (_) => setState(() {}),
          ),
          const SectionGap(),
          if (_amountShown)
            AmountField(
              key: const Key('stage-amount'),
              label: context.t('projects.stage.amount'),
              currency: widget.project.currency,
              initialAmount: _amount?.amount,
              error: partError(_error, 'amount'),
              onChanged: (amount) => setState(() {
                _amount = amount;
                _touched = true;
              }),
            )
          else
            AppListCard(
              children: [
                RecordRow(
                  key: const Key('stage-amount-hidden'),
                  title: context.t('projects.stage.amount'),
                  lines: [Text(context.t('transactions.amount_show'), style: AppText.caption)],
                  amount: MoneyText(_amount!, sign: MoneySign.none),
                  onTap: () => setState(() => _amountShown = true),
                ),
              ],
            ),
          const SectionGap(),
          AppListCard(
            children: [
              PickRow(
                key: const Key('stage-day'),
                title: context.t(
                  stage?.status == MilestoneStatus.due ? 'projects.stage.day_due' : 'projects.stage.day',
                ),
                value: day == null ? null : formatIsoDay(context.strings, day),
                none: context.t('projects.form.no_day'),
                clearLabel: context.t('projects.form.clear_day'),
                error: partError(_error, 'due_on'),
                onPick: _pickDay,
                onClear: () => setState(() => _dueOn = null),
              ),
            ],
          ),
          if (stage != null && stage.canDelete) ...[
            const SectionGap(factor: 1.5),
            AppButton(
              key: const Key('stage-delete'),
              label: context.t('projects.stage.remove'),
              kind: AppButtonKind.danger,
              icon: LucideIcons.trash2,
              loading: _busy == 'delete',
              onPressed: _busy == null ? () => _delete(stage) : null,
            ),
          ],
        ],
      ),
    );
  }
}
