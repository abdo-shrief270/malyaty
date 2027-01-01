import 'dart:async';

import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:lucide_icons_flutter/lucide_icons.dart';
import 'package:material_ui/material_ui.dart';

import '../../../app/app_strings.dart';
import '../../../core/api/api_failure.dart';
import '../../../core/money/money_formatter.dart';
import '../../../core/session/session_providers.dart';
import '../../../core/widgets/widgets.dart';
import '../../contacts/contacts_feature.dart' show ContactRole, ContactSummary, pickContact;
import '../../currency/currency_feature.dart' show AmountField, amountToType, currenciesProvider, pickCurrency, pickDay;
import '../../projects/projects_feature.dart'
    show Milestone, Project, duration, isolate, pickProject, workOwnerProvider;
import '../../time_tracking/time_tracking_feature.dart' show TimeEntry;
import '../../transactions/transactions_feature.dart'
    show
        EyeAction,
        FieldProblem,
        LoadError,
        OnceKey,
        OwnerGuard,
        PickRow,
        RecordRow,
        Segments,
        UnsureNotice,
        baseCurrencyProvider,
        firstEntryDay,
        isLost,
        lastEntryDay,
        mayBeRecorded,
        partError,
        todayOnPhone;
import '../data/invoicing_api.dart';
import '../domain/amounts.dart';
import '../domain/draft.dart';
import '../domain/invoice.dart';
import '../domain/settings.dart';
import '../domain/sheet.dart';
import 'invoice_screen.dart';
import 'invoice_sheet.dart';
import 'invoices_screen.dart';
import 'invoicing_providers.dart';
import 'line_sheets.dart';
import 'parts.dart';
import 'send_screen.dart';

/// What somebody wanted after a draft was saved.
enum Next { keep, send }

typedef SavedDraft = ({FullInvoice invoice, Next next});

/// Opens a new invoice, for [project] when there is one: with its stages [milestoneIds], and with all its hours that are
/// on no invoice yet when [withTime]. It needs `invoicing.create`.
Future<void> writeInvoice(
  BuildContext context, {
  Project? project,
  List<String> milestoneIds = const [],
  bool withTime = false,
}) async {
  final navigator = Navigator.of(context);
  final saved = await navigator.push(
    MaterialPageRoute<SavedDraft>(
      builder: (_) => OwnerGuard(
        child: _FormPage(project: project, milestoneIds: milestoneIds, withTime: withTime),
      ),
    ),
  );
  if (saved == null || saved.next == Next.keep || !navigator.mounted) return;
  final sent = await sendInvoice(navigator.context, saved.invoice.id);
  // Left without sending, the draft is there to look at.
  if (navigator.mounted) await openInvoice(navigator.context, saved.invoice.id, isReady: sent == Sent.byHand);
}

/// Opens the draft [invoice] to change it. Null when nothing was saved.
Future<Next?> changeInvoice(BuildContext context, FullInvoice invoice) async => (await Navigator.of(context).push(
  MaterialPageRoute<SavedDraft>(
    builder: (_) => OwnerGuard(child: _FormPage(invoice: invoice)),
  ),
))?.next;

/// Waits for what the settings say a new invoice starts with.
class _FormPage extends ConsumerWidget {
  const _FormPage({this.invoice, this.project, this.milestoneIds = const [], this.withTime = false});

  final FullInvoice? invoice;
  final Project? project;
  final List<String> milestoneIds;
  final bool withTime;

  @override
  Widget build(BuildContext context, WidgetRef ref) => switch (ref.watch(invoiceSettingsProvider)) {
    AsyncValue(value: (value: final settings, stale: _)) => _Form(settings: settings, page: this),
    final loading => AppPage(
      title: context.t(invoice == null ? 'invoices.add' : 'invoices.form.edit_title'),
      children: [
        if (loading.error case final error?)
          LoadError(error, onRetry: () => ref.invalidate(settingsLoaderProvider))
        else
          const LoadingBlocks(rows: 3, rowHeight: 96),
      ],
    ),
  };
}

class _Form extends ConsumerStatefulWidget {
  const _Form({required this.settings, required this.page});

  final InvoiceSettings settings;
  final _FormPage page;

  @override
  ConsumerState<_Form> createState() => _FormState();
}

class _FormState extends ConsumerState<_Form> {
  /// The newest version of the draft that is changed: what was typed is compared with it.
  late FullInvoice? _invoice = widget.page.invoice;
  late final InvoiceDraft _draft;
  late final TextEditingController _notes;

  /// What was filled in before anybody typed.
  late String _filled;

  /// The client of the project: another one means that the invoice is not for this project.
  String? _projectClient;

  /// Its stages and hours still have to go on it.
  late bool _isStarting = widget.page.project != null && (widget.page.milestoneIds.isNotEmpty || widget.page.withTime);

  /// The client with what is printed of them.
  InvoiceClient? _client;
  bool _discountIsWrong = false;

  /// What was typed as a discount and is none in the currency it is in now.
  String? _discountText;

  /// Counts the discounts that came from somewhere else than its field, which starts over with each.
  int _discounts = 0;
  bool _takenOff = false;

  /// The API said that some of the work is on another invoice.
  bool _isTaken = false;

  /// What was tried: from then on what is missing is said.
  Next? _tried;
  late bool _more = _draft.discount != 0;
  final _once = OnceKey();
  ({ApiFailure failure, bool isStuck})? _unsure;
  Next? _busy;
  Object? _error;

  static const _fields = [
    'contact_id', 'project_id', 'issued_on', 'due_on', 'language', 'currency', 'discount', 'notes', 'items', //
  ];

  @override
  void initState() {
    super.initState();
    final invoice = _invoice;
    if (invoice != null) {
      _draft = InvoiceDraft.of(invoice);
      _client = invoice.to;
      _projectClient = invoice.project == null ? null : invoice.contact.id;
    } else {
      _draft = InvoiceDraft.start(widget.settings, currency: ref.read(baseCurrencyProvider));
      if (widget.page.project case final project?) _setProject(project);
    }
    _notes = TextEditingController(text: _draft.notes);
    _filled = _draft.content;
  }

  @override
  void dispose() {
    _notes.dispose();
    super.dispose();
  }

  int _exponent(String currency) => ref.read(moneyFormatterProvider).exponentOf(currency);

  // -------------------------------------------------------------------------------------------------------------
  // Who it is for

  void _setProject(Project project) {
    _draft
      ..project = (id: project.id, name: project.name)
      ..contact = (id: project.contact.id, name: project.contact.name);
    _projectClient = project.contact.id;
    _setCurrency(project.currency);
    unawaited(_askClient());
  }

  /// The digits that were typed stay as they are.
  void _setCurrency(String currency) {
    if (currency == _draft.currency) return;
    final (from, to) = (_exponent(_draft.currency), _exponent(currency));
    final discount = _draft.discount;
    if (_draft.moveTo(currency, from: from, to: to)) return;
    // It is not taken away without a word: it is shown as it was typed, with what is wrong about it.
    _discountText = amountToType(discount, exponent: from);
    _discountIsWrong = true;
    _more = true;
  }

  /// Takes over what somebody else changed in the meantime. What was entered here stays.
  void _follow(FullInvoice invoice) {
    final last = _invoice;
    if (last == null || identical(last, invoice)) return;
    final (before, now) = (InvoiceDraft.of(last), InvoiceDraft.of(invoice));
    _invoice = invoice;
    _filled = now.content;
    _draft.notes = _notes.text;
    final (contact, project, discount) = (_draft.contact?.id, _draft.project?.id, _draft.discount);
    if (_draft.currency == before.currency && contact == before.contact?.id && project == before.project?.id) {
      // Amounts are compared in one currency.
      if (now.currency != before.currency) {
        before.moveTo(now.currency, from: _exponent(before.currency), to: _exponent(now.currency));
        _setCurrency(now.currency);
      }
      _projectClient = now.project == null ? null : now.contact?.id;
    }
    _draft.follow(before, now);
    // What is typed there is no amount yet, but it is typed.
    if (_discountIsWrong) _draft.discount = 0;
    if (_draft.discount != discount) _discounts++;
    if (_draft.project?.id != project && !identical(_draft.lines, now.lines)) _dropWork();
    if (_notes.text != _draft.notes) _notes.text = _draft.notes;
    if (_draft.contact?.id == invoice.contact.id) _client = invoice.to;
  }

  /// Lines of one project cannot go on an invoice for another, also not those it was opened for.
  void _dropWork() {
    _isStarting = false;
    final kept = [
      for (final line in _draft.lines)
        if (!line.isWork) line,
    ];
    _takenOff = kept.length < _draft.lines.length;
    _draft.lines = kept;
  }

  Future<void> _askClient() async {
    final contact = _draft.contact;
    if (contact == null) return setState(() => _client = null);
    if (contact.id == _invoice?.contact.id) return setState(() => _client = _invoice!.to);
    _client = InvoiceClient(name: contact.name);
    if (!ref.read(canProvider('contacts.view'))) return;
    try {
      final client = await ref.read(invoicingApiProvider).client(contact.id);
      if (mounted && _draft.contact?.id == contact.id) setState(() => _client = client);
    } on ApiFailure {
      // How it looks does without them.
    }
  }

  Future<void> _pickClient() async {
    final now = _draft.contact;
    final picked = await pickContact(
      context,
      current: now == null ? null : ContactSummary(id: now.id, name: now.name),
      role: ContactRole.client,
      moneyIn: true,
    );
    final contact = picked?.contact;
    if (contact == null || contact.id == now?.id || !mounted) return;
    setState(() {
      _draft.contact = (id: contact.id, name: contact.name);
      if (_draft.project != null && contact.id != _projectClient) _leaveProject();
      _clear();
    });
    unawaited(_askClient());
  }

  Future<void> _pickProject() async {
    final picked = await pickProject(context, currentId: _draft.project?.id);
    if (picked == null || picked.id == _draft.project?.id || !mounted) return;
    setState(() {
      _dropWork();
      _setProject(picked);
      _clear();
    });
  }

  void _leaveProject() {
    _dropWork();
    _draft.project = null;
    _projectClient = null;
  }

  Future<void> _pickCurrency() async {
    final picked = await pickCurrency(context, current: _draft.currency);
    if (picked != null && mounted) setState(() => _setCurrency(picked.code));
  }

  Future<void> _pickDay({required bool isDue}) async {
    final today = todayOnPhone(ref);
    final picked = await pickDay(
      context,
      current: (isDue ? _draft.dueOn ?? _usualDue(today) : _draft.issuedOn) ?? today,
      first: firstEntryDay,
      last: lastEntryDay,
      today: today,
    );
    if (picked == null || !mounted) return;
    setState(() {
      if (isDue) {
        _draft.dueOn = picked;
      } else {
        _draft.issuedOn = picked;
      }
      _clear();
    });
  }

  String _usualDue(String today) => daysAfter(_draft.issuedOn ?? today, widget.settings.dueDays);

  // -------------------------------------------------------------------------------------------------------------
  // The lines

  WorkQuery? get _workQuery => _draft.project == null ? null : (projectId: _draft.project!.id, invoiceId: _invoice?.id);

  /// What the API said is about the form before: its third line can be another one now.
  void _clear() => _error = null;

  void _add(DraftLine line) => setState(() {
    _draft.lines = [..._draft.lines, line];
    _clear();
  });

  static DraftLine _stageLine(Milestone stage) =>
      DraftLine(description: stage.title, price: stage.amount.amount, milestoneId: stage.id);

  /// One line for hours: the oldest that still fit. What is left over is still offered, with the reason.
  DraftLine? _timeLine(List<TimeEntry> entries, Project? project) {
    final part = entries.take(_draft.timeRoom).toList();
    if (part.isEmpty) return null;
    final words = wordsOf(ref, _draft.language);
    final (from, to) = (formatIsoDay(words, part.first.workedOn), formatIsoDay(words, part.last.workedOn));
    return DraftLine(
      description: [
        words.t('invoices.form.hours_name', {'project': part.first.project.name}),
        if (from == to) from else words.t('invoices.form.hours_days', {'from': from, 'to': to}),
      ].join('\n'),
      quantity: quantityText(hoursOf(part.fold(0, (sum, entry) => sum + entry.minutes))),
      price: project?.hourlyRate?.amount,
      timeEntryIds: [for (final entry in part) entry.id],
    );
  }

  Future<void> _edit(int at) async {
    final line = _draft.lines[at];
    final edited = await editLine(
      context,
      line: line,
      number: at + 1,
      currency: _draft.currency,
      isNew: false,
      problem: _lineProblem(at),
    );
    if (edited == null || !mounted) return;
    setState(() {
      // Somebody else may have changed the lines since: what was written here is not put over another one.
      final isThere = _draft.lines.any((other) => identical(other, line));
      _draft.lines = [
        for (final other in _draft.lines)
          if (!identical(other, line)) other else ?edited.line,
        if (!isThere) ?edited.line,
      ];
      _clear();
    });
  }

  Future<void> _write() async {
    final edited = await editLine(
      context,
      line: const DraftLine(),
      number: _draft.lines.length + 1,
      currency: _draft.currency,
      isNew: true,
    );
    if (edited?.line case final line? when mounted) _add(line);
  }

  Future<void> _addTime(List<TimeEntry> entries, Project? project) async {
    final line = _timeLine(entries, project);
    if (line == null) return;
    _add(line);
    // Nobody agreed on the price of an hour yet.
    if (line.price == null) await _edit(_draft.lines.length - 1);
  }

  List<Milestone> _stagesLeft(WorkToBill work) {
    final used = {for (final line in _draft.lines) line.milestoneId};
    return [
      for (final stage in work.stages)
        if (!used.contains(stage.id)) stage,
    ];
  }

  List<TimeEntry> _hoursLeft(WorkToBill work) {
    final used = {for (final line in _draft.lines) ...line.timeEntryIds};
    return [
      for (final entry in work.hours)
        if (!used.contains(entry.id)) entry,
    ];
  }

  /// Puts on it what it was opened for. Nobody typed that.
  void _start(WorkToBill work) {
    if (!_isStarting) return;
    setState(() {
      _isStarting = false;
      final wasClean = _draft.content == _filled;
      _draft.lines = [
        ..._draft.lines,
        if (work.mayAddStage)
          for (final stage in work.stages)
            if (widget.page.milestoneIds.contains(stage.id)) _stageLine(stage),
        if (widget.page.withTime) ?_timeLine(work.hours, work.project),
      ];
      if (wasClean) _filled = _draft.content;
    });
  }

  String? _lineProblem(int at) {
    final line = _draft.lines[at];
    if (_isTaken) {
      final work = _workQuery == null ? null : ref.read(workToBillProvider(_workQuery!)).value?.value;
      if (work?.isTaken(line) ?? false) {
        return context.t(line.isTime ? 'invoices.form.taken.hours' : 'invoices.form.taken.stage');
      }
    }
    if (_error case ValidationFailure(:final fields) && final failure) {
      final key = fields.keys.where((key) => key.startsWith('items.$at.')).firstOrNull;
      if (key != null) return failure.first(key);
    }
    return line.isComplete ? null : context.t('invoices.form.incomplete');
  }

  // -------------------------------------------------------------------------------------------------------------
  // Saving

  String? get _discountProblem =>
      _draft.discount > (_draft.subtotal ?? 0) ? context.t('invoices.form.missing.discount') : null;

  String? _missing(Next next) {
    if (_draft.lines.isEmpty) return context.t('invoices.form.missing.line');
    if (_draft.subtotal == null) return context.t('invoices.form.missing.large');
    if (next == Next.send && _draft.total == 0) return context.t('invoices.form.missing.zero');
    return null;
  }

  Map<String, String> _problems(Next next) => {
    if (_draft.contact == null) 'contact_id': context.t('invoices.form.missing.client'),
    if ((_draft.issuedOn, _draft.dueOn) case (final issued?, final due?) when due.compareTo(issued) < 0)
      'due_on': context.t('invoices.form.missing.before'),
    if (_discountIsWrong) 'discount': context.t('amount.number') else 'discount': ?_discountProblem,
    'items': ?_missing(next),
    if (_draft.lines.any((line) => !line.isComplete)) 'items': context.t('invoices.form.incomplete'),
  };

  void _show(Object error) {
    setState(() {
      _error = error;
      // Nothing that is wrong may be folded away.
      if (const ['issued_on', 'language', 'currency', 'discount', 'notes'].any((f) => partError(error, f) != null)) {
        _more = true;
      }
    });
    if (partError(error, 'contact_id') != null || partError(error, 'project_id') != null) scrollToTop(context);
  }

  /// Somebody looked, and it is not there: it is saved as something new.
  void _saveAsNew() {
    _once.forget();
    unawaited(_save(_tried ?? Next.keep));
  }

  /// The stages and hours it was opened for are on their way. When they do not come, it is written by hand.
  bool get _isWaiting => _isStarting && _workQuery != null && !ref.read(workToBillProvider(_workQuery!)).hasError;

  Future<void> _save(Next next) async {
    if (_busy != null || _isWaiting) return;
    _draft.notes = _notes.text;
    _tried = next;
    final problems = _problems(next);
    if (problems.isNotEmpty) return _show(localValidation(problems));
    setState(() {
      _busy = next;
      _error = null;
      _isTaken = false;
    });
    // The answer may come after the user left the form or the workspace.
    final messages = LateMessages(context);
    final container = ProviderScope.containerOf(context, listen: false);
    final owner = container.read(workOwnerProvider);
    bool isHere() => container.read(workOwnerProvider) == owner;
    final changes = ref.read(invoicesChangesProvider.notifier);
    final invoice = _invoice;
    void done(FullInvoice saved) {
      final stays = mounted && isPageOpen(context);
      messages.say(messages.strings.t(stays && next == Next.send ? 'invoices.saved_unsent' : 'invoices.saved'));
      if (stays) closePage<SavedDraft>(context, (invoice: saved, next: next));
    }

    try {
      final FullInvoice saved;
      if (invoice == null) {
        saved = await changes.create(_draft.toJson(), once: _once);
      } else {
        final different = _draft.changesFrom(invoice);
        saved = different.isEmpty ? invoice : await changes.save(invoice.id, different);
      }
      if (isHere()) done(saved);
    } on ApiFailure catch (failure) {
      if (!mounted || !isPageOpen(context)) {
        if (isHere() && failure is! UnauthenticatedFailure) messages.say(leftMessage(messages.strings, failure));
        return;
      }
      if (invoice != null) {
        // It was saved after all, or it cannot be changed any more.
        final now = failure is ValidationFailure
            ? null
            : await ref.read(invoiceLoaderProvider(invoice.id).notifier).look();
        if (!mounted || !isPageOpen(context)) return;
        if (now != null && isLost(failure) && _draft.changesFrom(now).isEmpty) return done(now);
        if ((now != null && !now.canUpdate) || failure is NotFoundFailure) {
          messages.say(
            failure is NotFoundFailure
                ? messages.strings.t('invoices.gone')
                : invoiceFailureMessage(messages.strings, failure),
          );
          return closePage(context);
        }
        if (now != null) _follow(now);
      }
      setState(() => _busy = null);
      if (invoice == null && mayBeRecorded(failure)) {
        final isStuck = _once.isStuck(failure, ref.read(clockProvider)());
        setState(() => _unsure = (failure: failure, isStuck: isStuck));
        return scrollToTop(context);
      }
      _isTaken = const {'work_already_invoiced', 'milestone_has_payments'}.contains(failure.code);
      _show(failure);
    }
  }

  String? _sentence(AppStrings strings) => switch (_error) {
    ForbiddenFailure(code: 'forbidden') when _draft.lines.any((line) => line.milestoneId != null) => strings.t(
      'invoices.form.stage_forbidden',
    ),
    // What is missing on the invoice as a whole is said over the buttons: it has no field.
    ValidationFailure() && final failure when partError(failure, 'items') != null => partError(failure, 'items'),
    _ => null,
  };

  void _look() {
    _draft.notes = _notes.text;
    unawaited(
      showInvoiceSheet(
        context,
        SheetData.draft(
          _draft,
          today: todayOnPhone(ref),
          settings: widget.settings,
          from: _invoice?.from ?? senderOf(widget.settings, ref.read(currentWorkspaceProvider)?.name ?? ''),
          to: _client,
          number: _invoice?.number,
        ),
      ),
    );
  }

  // -------------------------------------------------------------------------------------------------------------

  @override
  Widget build(BuildContext context) {
    // The fields learn from it how many decimals a currency has.
    ref.watch(currenciesProvider);
    final query = _workQuery;
    final loaded = query == null ? null : ref.watch(workToBillProvider(query));
    if (query != null) {
      ref.listen(workToBillProvider(query), (_, now) {
        if (now.value case final work?) _start(work.value);
      });
    }
    if (_invoice case final invoice?) {
      ref.listen(invoiceProvider(invoice.id), (_, now) {
        if (now.value case final newest?) setState(() => _follow(newest.value));
      });
    }
    _draft.notes = _notes.text;
    return LeaveGuard(
      unsaved: _discountIsWrong || _draft.content != _filled,
      saving: _busy != null,
      child: AppPage(
        title: context.t(_invoice == null ? 'invoices.add' : 'invoices.form.edit_title'),
        actions: const [EyeAction()],
        bottom: _bottom(context),
        // In one piece: a list would forget what is typed in a field that is scrolled away.
        children: [
          Column(
            crossAxisAlignment: CrossAxisAlignment.stretch,
            children: _content(context, loaded?.value?.value, loaded),
          ),
        ],
      ),
    );
  }

  /// What it comes to is always in sight, over the two ways to save it.
  Widget _bottom(BuildContext context) => Column(
    mainAxisSize: MainAxisSize.min,
    crossAxisAlignment: CrossAxisAlignment.stretch,
    children: [
      InvoiceError(_error, fields: _fields, message: _sentence(context.strings)),
      Row(
        children: [
          Expanded(
            child: MergeSemantics(
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.start,
                children: [
                  Text(context.t('invoices.form.total'), style: AppText.caption),
                  FittedBox(
                    fit: BoxFit.scaleDown,
                    child: MoneyText(
                      Money(_draft.total, _draft.currency),
                      key: const Key('form-total'),
                      sign: MoneySign.none,
                      style: AppText.statFigure,
                    ),
                  ),
                ],
              ),
            ),
          ),
          Expanded(
            child: Align(
              alignment: AlignmentDirectional.centerEnd,
              child: AppButton(
                key: const Key('form-look'),
                label: context.t('invoices.see'),
                kind: AppButtonKind.text,
                icon: LucideIcons.eye,
                expand: false,
                onPressed: _look,
              ),
            ),
          ),
        ],
      ),
      const SizedBox(height: AppSpacing.sm),
      SideBySide(
        children: [
          AppButton(
            key: const Key('form-save'),
            label: context.t('invoices.form.save'),
            kind: AppButtonKind.secondary,
            loading: _busy == Next.keep,
            onPressed: _busy == Next.send ? null : () => _save(Next.keep),
          ),
          AppButton(
            key: const Key('form-send'),
            label: context.t('invoices.form.review'),
            loading: _busy == Next.send,
            onPressed: _busy == Next.keep ? null : () => _save(Next.send),
          ),
        ],
      ),
    ],
  );

  List<Widget> _content(BuildContext context, WorkToBill? work, AsyncValue<Object>? loaded) {
    final strings = context.strings;
    final today = todayOnPhone(ref);
    final seesProjects = ref.watch(canProvider('projects.view'));
    final project = _draft.project;
    final due = _draft.dueOn;
    return [
      if (_unsure case (:final failure, :final isStuck)) ...[
        UnsureNotice(
          failure,
          isStuck: isStuck,
          message: context.t(unsureKey('invoices.unsure.new', failure, isStuck: isStuck)),
          lookLabel: context.t('invoices.unsure.new.look'),
          lookPermission: 'invoicing.view',
          onLook: () => openInvoices(context, show: InvoiceShow.drafts),
          againLabel: context.t('invoices.unsure.new.again'),
          onAgain: _busy == null ? _saveAsNew : null,
        ),
        const SectionGap(),
      ],
      SectionTitle(title: context.t('invoices.form.who')),
      const SizedBox(height: AppSpacing.sm),
      AppListCard(
        children: [
          PickRow(
            key: const Key('form-client'),
            title: context.t('invoices.form.client'),
            value: _draft.contact?.name,
            none: context.t('invoices.form.missing.client'),
            error: partError(_error, 'contact_id'),
            onPick: ref.watch(canProvider('contacts.view')) ? _pickClient : null,
          ),
          if (seesProjects || project != null)
            PickRow(
              key: const Key('form-project'),
              title: context.t('invoices.form.project'),
              value: project?.name,
              none: context.t('projects.picker.title'),
              error: partError(_error, 'project_id'),
              onPick: seesProjects ? _pickProject : null,
              onClear: () => setState(() {
                _leaveProject();
                _clear();
              }),
              clearLabel: context.t('invoices.form.no_project'),
            ),
          PickRow(
            key: const Key('form-due'),
            title: context.t('invoices.form.pay_by'),
            value: due == null ? null : formatIsoDay(strings, due),
            none: _draft.issuedOn == null
                ? context.t('invoices.form.pay_by_open', {'date': formatIsoDay(strings, _usualDue(today))})
                : formatIsoDay(strings, _usualDue(today)),
            error: partError(_error, 'due_on'),
            onPick: () => _pickDay(isDue: true),
            onClear: () => setState(() {
              _draft.dueOn = null;
              _clear();
            }),
            clearLabel: context.t('invoices.form.usual_day'),
          ),
        ],
      ),
      const SectionGap(),
      ..._lines(context, work, loaded),
      const SizedBox(height: AppSpacing.sm),
      MoreDetails(
        key: const Key('form-more'),
        isOpen: _more,
        onTap: () => setState(() => _more = _discountIsWrong || !_more),
      ),
      if (_more) ..._rare(context),
    ];
  }

  List<Widget> _lines(BuildContext context, WorkToBill? work, AsyncValue<Object>? loaded) {
    final strings = context.strings;
    final isFull = _draft.lines.length >= maxInvoiceLines;
    final hours = work == null ? const <TimeEntry>[] : _hoursLeft(work);
    final seesTime = ref.watch(canProvider('time_tracking.view'));
    final room = _draft.timeRoom;
    return [
      SectionTitle(title: context.t('invoices.form.what')),
      const SizedBox(height: AppSpacing.sm),
      if (_takenOff) ...[
        NoticeCard(key: const Key('taken-off'), message: context.t('invoices.form.taken_off')),
        const SizedBox(height: AppSpacing.md),
      ],
      if (_isStarting && !(loaded?.hasError ?? false)) ...[
        const LoadingBlocks(rows: 1),
        const SizedBox(height: AppSpacing.md),
      ],
      if (_draft.lines.isNotEmpty) ...[
        AppListCard(
          children: [
            for (final (at, line) in _draft.lines.indexed)
              _LineRow(
                key: ValueKey('line-$at'),
                line: line,
                currency: _draft.currency,
                problem: _tried == null && line.isComplete ? null : _lineProblem(at),
                onTap: () => _edit(at),
              ),
          ],
        ),
        const SizedBox(height: AppSpacing.md),
      ],
      if (hours.isNotEmpty && !isFull) ...[
        _Ready(
          minutes: hours.fold(0, (sum, entry) => sum + entry.minutes),
          project: _draft.project!.name,
          rate: work!.project?.hourlyRate,
          hasRoom: room > 0,
          onAdd: () => _addTime(hours, work.project),
        ),
        const SizedBox(height: AppSpacing.md),
      ],
      if (loaded != null && !loaded.hasValue && loaded.hasError) ...[
        NoticeCard(
          key: const Key('work-failed'),
          message: context.t('invoices.form.work_failed'),
          actionLabel: context.t('common.try_again'),
          onAction: () => ref.invalidate(workToBillLoaderProvider(_workQuery!)),
        ),
        const SizedBox(height: AppSpacing.md),
      ],
      Wrap(
        spacing: AppSpacing.sm,
        runSpacing: AppSpacing.sm,
        children: [
          AppButton(
            key: const Key('add-line'),
            label: strings.t('invoices.form.add_line'),
            kind: AppButtonKind.secondary,
            icon: LucideIcons.plus,
            expand: false,
            onPressed: isFull ? null : _write,
          ),
          if (work?.mayAddStage ?? false)
            AppButton(
              key: const Key('add-stage'),
              label: strings.t('invoices.form.add_stage'),
              kind: AppButtonKind.secondary,
              icon: LucideIcons.flag,
              expand: false,
              onPressed: isFull
                  ? null
                  : () async {
                      final stage = await chooseStage(context, _stagesLeft(work!));
                      if (stage != null && mounted) _add(_stageLine(stage));
                    },
            ),
          if (work != null && seesTime)
            AppButton(
              key: const Key('add-hours'),
              label: strings.t('invoices.form.add_hours'),
              kind: AppButtonKind.secondary,
              icon: LucideIcons.clock,
              expand: false,
              onPressed: isFull || room == 0
                  ? null
                  : () async {
                      final chosen = await chooseHours(context, hours, room: room);
                      if (chosen != null && mounted) await _addTime(chosen, work.project);
                    },
            ),
        ],
      ),
      if (isFull) FieldProblem(strings.t('invoices.form.missing.many')),
    ];
  }

  /// What most invoices leave as it is.
  List<Widget> _rare(BuildContext context) => [
    const SizedBox(height: AppSpacing.sm),
    AppListCard(
      children: [
        PickRow(
          key: const Key('form-issued'),
          title: context.t('invoices.form.date'),
          value: _draft.issuedOn == null ? null : formatIsoDay(context.strings, _draft.issuedOn!),
          none: context.t('invoices.form.date_open'),
          error: partError(_error, 'issued_on'),
          onPick: () => _pickDay(isDue: false),
          onClear: () => setState(() {
            _draft.issuedOn = null;
            _clear();
          }),
          clearLabel: context.t('invoices.form.usual_day'),
        ),
        // It is the one of the project otherwise.
        if (_draft.project == null)
          PickRow(
            key: const Key('form-currency'),
            title: context.t('invoices.form.currency'),
            value: ref.watch(moneyFormatterProvider).currencyLabel(_draft.currency),
            error: partError(_error, 'currency'),
            onPick: _pickCurrency,
          ),
      ],
    ),
    const SizedBox(height: AppSpacing.lg),
    LanguageChoice(
      label: context.t('invoices.form.language'),
      value: _draft.language,
      onChanged: (language) => setState(() => _draft.language = language),
    ),
    FieldProblem(partError(_error, 'language')),
    const SizedBox(height: AppSpacing.lg),
    KeyedSubtree(
      key: ValueKey(_discounts),
      child: AmountField(
        key: const Key('form-discount'),
        label: context.t('invoices.form.discount'),
        currency: _draft.currency,
        initialAmount: _draft.discount == 0 ? null : _draft.discount,
        initialText: _discountIsWrong ? _discountText : null,
        emptyIsZero: true,
        error: partError(_error, 'discount'),
        onChanged: (amount) => setState(() {
          _draft.discount = amount?.amount ?? 0;
          _discountIsWrong = amount == null;
          if (partError(_error, 'discount') != null) _clear();
        }),
      ),
    ),
    const SizedBox(height: AppSpacing.lg),
    LongField(
      key: const Key('form-notes'),
      controller: _notes,
      label: context.t('invoices.form.note'),
      maxLength: maxInvoiceNotes,
      error: partError(_error, 'notes'),
      onChanged: (_) => setState(() {}),
    ),
  ];
}

/// One line of the invoice, which opens to be changed.
class _LineRow extends ConsumerWidget {
  const _LineRow({super.key, required this.line, required this.currency, required this.problem, required this.onTap});

  final DraftLine line;
  final String currency;
  final String? problem;
  final VoidCallback onTap;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final words = linesOf(line.description);
    final amount = line.amount;
    final price = line.price;
    final each = price == null ? null : ref.watch(moneyFormatterProvider).parts(Money(price, currency)).number;
    return RecordRow(
      title: words.firstOrNull ?? context.t('invoices.form.missing.description'),
      onTap: onTap,
      amount: amount == null ? null : MoneyText(Money(amount, currency), sign: MoneySign.none),
      lines: [
        for (final word in words.skip(1)) Text(word, style: AppText.caption),
        if (each != null && (line.isTime || line.quantity != '1'))
          Text('\u2066${line.quantity} × $each\u2069', style: AppText.caption),
        if (problem != null) Text(problem!, style: AppText.caption.copyWith(color: AppColors.danger)),
      ],
    );
  }
}

/// The hours that wait to be invoiced, and one tap that puts all of them on it.
class _Ready extends ConsumerWidget {
  const _Ready({
    required this.minutes,
    required this.project,
    required this.rate,
    required this.hasRoom,
    required this.onAdd,
  });

  final int minutes;
  final String project;
  final Money? rate;
  final bool hasRoom;
  final VoidCallback onAdd;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final strings = context.strings;
    final rate = this.rate;
    final worth = rate == null ? null : lineAmount(hoursOf(minutes), rate.amount);
    return Container(
      key: const Key('form-ready'),
      padding: const EdgeInsetsDirectional.all(AppSpacing.lg),
      decoration: BoxDecoration(color: AppColors.primarySoft, borderRadius: BorderRadius.circular(AppRadius.tile)),
      child: Row(
        children: [
          Expanded(
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                Text(strings.t('invoices.form.ready', {'time': duration(strings, minutes)}), style: AppText.rowTitle),
                Text(
                  !hasRoom
                      ? strings.t('invoices.form.time_full')
                      : worth == null || worth == 0
                      ? project
                      : strings.t('invoices.form.ready_worth', {
                          'project': isolate(project),
                          'amount': ref.watch(moneyFormatterProvider).format(Money(worth, rate!.currency)),
                        }),
                  style: AppText.caption.copyWith(color: AppColors.ink),
                ),
              ],
            ),
          ),
          if (hasRoom) ...[
            const SizedBox(width: AppSpacing.md),
            AppButton(
              key: const Key('add-ready'),
              label: strings.t('invoices.form.add_ready'),
              expand: false,
              onPressed: onAdd,
            ),
          ],
        ],
      ),
    );
  }
}

/// Which language an invoice is written in.
class LanguageChoice extends StatelessWidget {
  const LanguageChoice({super.key, required this.label, required this.value, required this.onChanged});

  final String label;
  final InvoiceLanguage value;
  final ValueChanged<InvoiceLanguage> onChanged;

  @override
  Widget build(BuildContext context) => Column(
    crossAxisAlignment: CrossAxisAlignment.start,
    children: [
      Padding(
        padding: const EdgeInsetsDirectional.only(start: AppSpacing.xs, bottom: 6),
        child: Text(
          label,
          style: AppText.caption.copyWith(color: AppColors.ink, fontWeight: FontWeight.w600),
        ),
      ),
      Segments<InvoiceLanguage>(
        choices: {
          for (final language in InvoiceLanguage.values)
            language: (key: 'language-${language.name}', label: context.t('invoices.languages.${language.name}')),
        },
        selected: value,
        onChanged: onChanged,
      ),
    ],
  );
}
