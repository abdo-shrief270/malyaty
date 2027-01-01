import 'package:flutter/services.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:lucide_icons_flutter/lucide_icons.dart';
import 'package:material_ui/material_ui.dart';

import '../../../app/app_strings.dart';
import '../../../core/api/api_failure.dart';
import '../../../core/api/json.dart';
import '../../../core/session/session_providers.dart';
import '../../../core/widgets/widgets.dart';
import '../../currency/currency_feature.dart' show pickDay;
import '../../projects/projects_feature.dart';
import '../../transactions/transactions_feature.dart'
    show FieldProblem, OwnerGuard, PickRow, UnsureNotice, isLost, partError, todayOnPhone;
import '../domain/time_entry.dart';
import '../domain/worked.dart';
import 'parts.dart';
import 'time_providers.dart';
import 'time_screen.dart';

/// Opens the form for time the user worked: on [project], or on the one time was added to last. It needs
/// `time_tracking.create` and `projects.view`.
Future<void> addTime(BuildContext context, {Project? project}) => _open(context, _Form(entry: null, project: project));

/// Changes [entry] or deletes it, as far as its `can` allows.
Future<void> changeTime(BuildContext context, TimeEntry entry) => _open(context, _Form(entry: entry, project: null));

Future<void> _open(BuildContext context, _Form form) =>
    Navigator.of(context).push(MaterialPageRoute<void>(builder: (_) => OwnerGuard(child: form)));

class _Form extends ConsumerStatefulWidget {
  const _Form({required this.entry, required this.project});

  /// Null for a new one.
  final TimeEntry? entry;
  final Project? project;

  @override
  ConsumerState<_Form> createState() => _FormState();
}

class _FormState extends ConsumerState<_Form> {
  TimeEntry? get _entry => widget.entry;

  late final _hours = TextEditingController(text: _entry == null ? null : '${_entry!.minutes ~/ 60}');
  late final _minutes = TextEditingController(text: _entry == null ? null : '${_entry!.minutes % 60}');
  late final _note = TextEditingController(text: _entry?.note);

  late NamedOne? _project;

  /// Null for a new one that nobody chose a day for: that is today, and the API knows which day it is in the workspace.
  late String? _day = _entry?.workedOn;
  late bool _isBillable;

  /// Whether the person set the switch: then another project does not move it.
  bool _billableChosen = false;

  /// The button that is working.
  String? _busy;
  Object? _error;
  WorkTried _tried = WorkTried.save;

  /// Nobody knows whether the new time was added, and nothing keeps the API from adding it twice: it is sent again only
  /// on purpose.
  ApiFailure? _unsure;

  static const _fields = ['project_id', 'worked_on', 'hours', 'minutes', 'note', 'billable'];

  bool get _mayChange => _entry?.canUpdate ?? true;

  @override
  void initState() {
    super.initState();
    final entry = _entry;
    if (entry != null) {
      _project = entry.project;
      _isBillable = entry.isBillable;
      return;
    }
    final last = ref.read(lastProjectProvider).value;
    final start = widget.project == null ? last : timedProject(widget.project!);
    _project = start == null ? null : (id: start.id, name: start.name);
    _isBillable = start?.isPaid ?? true;
    if (widget.project == null && last != null) _checkLast(last.id);
  }

  /// The project of last time may have another name by now, another way to be paid, or be gone.
  Future<void> _checkLast(String id) async {
    final owner = ref.read(workOwnerProvider);
    bool isStillLast() => mounted && _project?.id == id && ref.read(workOwnerProvider) == owner;
    try {
      final project = await ref.read(projectsApiProvider).project(id);
      if (isStillLast()) {
        setState(() {
          _project = (id: id, name: project.name);
          if (!_billableChosen) _isBillable = timedProject(project).isPaid;
        });
      }
    } on NotFoundFailure {
      if (!isStillLast()) return;
      ref.read(lastProjectProvider).remember(null);
      setState(() => _project = null);
    } on ApiFailure {
      // It stays what it was: the API says it when the time is saved.
    }
  }

  @override
  void dispose() {
    _hours.dispose();
    _minutes.dispose();
    _note.dispose();
    super.dispose();
  }

  String? get _noteText => _note.text.trim().isEmpty ? null : _note.text.trim();

  bool get _isUnsaved {
    final entry = _entry;
    if (entry == null) {
      return _day != null || [_hours, _minutes, _note].any((field) => field.text.trim().isNotEmpty);
    }
    return _changes(entry).isNotEmpty || readDuration(_hours.text, _minutes.text).minutes != entry.minutes;
  }

  /// What is different from [entry]. A time that cannot be read is not in it.
  Json _changes(TimeEntry entry) {
    final minutes = readDuration(_hours.text, _minutes.text).minutes;
    return {
      if (_project!.id != entry.project.id) 'project_id': _project!.id,
      if (_day != entry.workedOn) 'worked_on': _day,
      if (minutes != null && minutes != entry.minutes) 'minutes': minutes,
      if (_noteText != entry.note) 'note': _noteText,
      if (_isBillable != entry.isBillable) 'billable': _isBillable,
    };
  }

  /// Runs a write and closes the form.
  Future<void> _run(
    String button,
    WorkTried tried,
    Future<void> Function(TimeChanges changes) write,
    String done, {
    TimedProject? remember,
  }) async {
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
    final isNew = _entry == null;
    try {
      await write(ref.read(timeChangesProvider.notifier));
      if (!isHere()) return;
      // Only now: what is read then says for whom and in which workspace it is kept.
      if (remember != null) container.read(lastProjectProvider).remember(remember);
      messages.say(messages.strings.t(done));
      if (mounted) closePage<void>(context);
    } on ApiFailure catch (failure) {
      if (mounted && isPageOpen(context)) {
        setState(() {
          _busy = null;
          isNew && isLost(failure) ? _unsure = failure : _error = failure;
        });
      } else if (isHere() && failure is! UnauthenticatedFailure) {
        messages.say(
          isNew && isLost(failure)
              ? messages.strings.t('time.unsure.new')
              : leftWorkMessage(messages.strings, failure, tried: tried, codes: timeCodes),
        );
      }
    }
  }

  Future<void> _save() async {
    final (:minutes, :problem) = readDuration(_hours.text, _minutes.text);
    final wrong = {
      if (_project == null) 'project_id': context.t('time.form.missing.project'),
      if (problem != null)
        problem == DurationProblem.minutes ? 'minutes' : 'hours': context.t('time.form.missing.${problem.name}'),
    };
    if (wrong.isNotEmpty) return setState(() => _error = localValidation(wrong));
    final entry = _entry;
    if (entry != null) {
      final changes = _changes(entry);
      if (changes.isEmpty) return closePage<void>(context);
      return _run('save', WorkTried.save, (time) => time.save(entry.id, changes), 'common.saved');
    }
    final project = _project!;
    final body = {
      'project_id': project.id,
      'worked_on': ?_day,
      'minutes': minutes,
      'note': ?_noteText,
      'billable': _isBillable,
    };
    await _run(
      'save',
      WorkTried.act,
      (time) => time.create(body),
      'time.added',
      remember: (id: project.id, name: project.name, isPaid: _isBillable),
    );
  }

  Future<void> _delete(TimeEntry entry) async {
    final confirmed = await showAppConfirm(
      context,
      title: context.t('time.remove.title'),
      message: context.t('time.remove.text', {
        'time': duration(context.strings, entry.minutes),
        'project': isolate(entry.project.name),
      }),
      confirmLabel: context.t('time.remove.action'),
      danger: true,
    );
    if (!confirmed || !mounted) return;
    await _run('delete', WorkTried.act, (time) => time.delete(entry.id), 'time.removed');
  }

  Future<void> _pickProject() async {
    final picked = await pickProject(context, currentId: _project?.id);
    if (picked == null || !mounted) return;
    setState(() {
      _project = (id: picked.id, name: picked.name);
      // Hours of a fixed price are not paid for one by one, unless the project has a price for them.
      if (!_billableChosen && _entry == null) _isBillable = timedProject(picked).isPaid;
    });
  }

  Future<void> _pickDay() async {
    final today = todayOnPhone(ref);
    final picked = await pickDay(context, current: _day ?? today, first: firstWorkDay, last: today, today: today);
    if (picked != null && mounted) setState(() => _day = picked);
  }

  @override
  Widget build(BuildContext context) {
    final entry = _entry;
    final isIdle = _busy == null;
    return LeaveGuard(
      unsaved: _isUnsaved,
      saving: !isIdle,
      child: AppPage(
        title: context.t(entry == null ? 'time.form.title' : 'time.form.edit_title'),
        bottom: Column(
          mainAxisSize: MainAxisSize.min,
          crossAxisAlignment: CrossAxisAlignment.stretch,
          children: [
            WorkError(_error, fields: _fields, tried: _tried, codes: timeCodes),
            if (_mayChange)
              AppButton(
                key: const Key('time-save'),
                label: context.t(entry == null ? 'time.quick' : 'common.save'),
                loading: _busy == 'save',
                onPressed: isIdle && _unsure == null ? _save : null,
              ),
          ],
        ),
        // In one piece: a list would forget what is typed in a field that is scrolled away.
        children: [Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: _content(context))],
      ),
    );
  }

  List<Widget> _content(BuildContext context) {
    final entry = _entry;
    final day = _day;
    final canPick = _mayChange && ref.watch(canProvider('projects.view'));
    return [
      if (_unsure case final failure?) ...[
        UnsureNotice(
          failure,
          isStuck: true,
          message: context.t('time.unsure.new'),
          lookLabel: context.t('time.unsure.look'),
          againLabel: context.t('projects.unsure.again'),
          lookPermission: 'time_tracking.view',
          onLook: () => openTime(context),
          onAgain: _busy == null ? _save : null,
        ),
        const SectionGap(),
      ],
      AppListCard(
        children: [
          PickRow(
            key: const Key('time-project'),
            title: context.t('time.form.project'),
            value: _project?.name,
            none: context.t('projects.picker.title'),
            error: partError(_error, 'project_id'),
            onPick: canPick ? _pickProject : null,
          ),
          PickRow(
            key: const Key('time-day'),
            title: context.t('time.form.day'),
            value: workDayName(context, day ?? todayOnPhone(ref), todayOnPhone(ref)),
            error: partError(_error, 'worked_on'),
            onPick: _mayChange ? _pickDay : null,
          ),
          if (!_mayChange)
            PickRow(
              title: context.t('time.of_project.title'),
              value: [duration(context.strings, entry!.minutes), ?entry.note].join(' · '),
              onPick: null,
            ),
        ],
      ),
      const SectionGap(),
      if (_mayChange) ...[
        Row(
          crossAxisAlignment: CrossAxisAlignment.start,
          spacing: AppSpacing.md,
          children: [
            Expanded(child: _number('hours', _hours, autofocus: entry == null && _project != null)),
            Expanded(child: _number('minutes', _minutes)),
          ],
        ),
        const SectionGap(),
        AppTextField(
          key: const Key('time-note'),
          controller: _note,
          label: context.t('time.form.note'),
          error: partError(_error, 'note'),
          maxLength: 500,
          textInputAction: TextInputAction.done,
          onChanged: (_) => setState(() {}),
        ),
        const SectionGap(),
        AppListCard(
          children: [
            AppSwitchRow(
              key: const Key('time-billable'),
              title: context.t('time.form.billable'),
              value: _isBillable,
              onChanged: (value) => setState(() {
                _isBillable = value;
                _billableChosen = true;
              }),
            ),
          ],
        ),
        FieldProblem(partError(_error, 'billable')),
      ],
      if (entry != null && entry.canDelete) ...[
        const SectionGap(factor: 1.5),
        AppButton(
          key: const Key('time-delete'),
          label: context.t('time.remove.action'),
          kind: AppButtonKind.danger,
          icon: LucideIcons.trash2,
          loading: _busy == 'delete',
          onPressed: _busy == null ? () => _delete(entry) : null,
        ),
      ],
    ];
  }

  Widget _number(String field, TextEditingController controller, {bool autofocus = false}) => AppTextField(
    key: Key('time-$field'),
    controller: controller,
    label: context.t('time.form.$field'),
    hint: '0',
    error: partError(_error, field),
    keyboardType: TextInputType.number,
    textInputAction: TextInputAction.next,
    // No digit is dropped in silence: "1.5" would be 15.
    inputFormatters: [LengthLimitingTextInputFormatter(6)],
    autofocus: autofocus,
    onChanged: (_) => setState(() {}),
  );
}
