import 'dart:async';

import 'package:flutter/foundation.dart' show mapEquals;
import 'package:flutter/services.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:lucide_icons_flutter/lucide_icons.dart';
import 'package:material_ui/material_ui.dart';

import '../../../app/app_strings.dart';
import '../../../core/api/api_failure.dart';
import '../../../core/api/json.dart';
import '../../../core/privacy/balance_visibility.dart';
import '../../../core/session/session_providers.dart';
import '../../../core/widgets/widgets.dart';
import '../../contacts/contacts_feature.dart' show ContactRole, ContactSummary, pickContact;
import '../../currency/currency_feature.dart' show AmountField, currenciesProvider, pickCurrency, pickDay;
import '../../transactions/transactions_feature.dart'
    show
        FieldProblem,
        FilterChips,
        FilterChoice,
        OwnerGuard,
        PickRow,
        RecordRow,
        Segments,
        UnsureNotice,
        baseCurrencyProvider,
        isLost,
        partError,
        todayOnPhone;
import '../data/projects_api.dart';
import '../domain/project.dart';
import 'parts.dart';
import 'projects_providers.dart';
import 'projects_screen.dart';
import 'work_loading.dart';
import 'work_notices.dart';

/// Opens the form for a new project, with the client that is known already. It needs `projects.create`. Returns the
/// project once it is saved, or null.
Future<Project?> addProject(BuildContext context, {ContactSummary? contact}) =>
    _open(context, _Form(project: null, contact: contact));

/// Changes [project]. It needs its `canUpdate`.
Future<Project?> changeProject(BuildContext context, Project project) =>
    _open(context, _Form(project: project, contact: null));

Future<Project?> _open(BuildContext context, _Form form) =>
    Navigator.of(context).push(MaterialPageRoute<Project>(builder: (_) => OwnerGuard(child: form)));

class _Form extends ConsumerStatefulWidget {
  const _Form({required this.project, required this.contact});

  /// Null for a new one.
  final Project? project;
  final ContactSummary? contact;

  @override
  ConsumerState<_Form> createState() => _FormState();
}

/// The amounts of the form, by the field of the API.
const _price = 'contract_amount';
const _rate = 'hourly_rate';
const _budget = 'budget';

class _FormState extends ConsumerState<_Form> {
  Project? get _project => widget.project;

  late final _name = TextEditingController(text: _project?.name);
  late final _notes = TextEditingController(text: _project?.notes);
  late ContactSummary? _contact = _project?.contact ?? widget.contact;
  late BillingType _billing = _project?.billing ?? BillingType.fixed;
  late ProjectStatus _status = _project?.status ?? ProjectStatus.active;
  late String _currency = _project?.currency ?? ref.read(baseCurrencyProvider);
  late String? _startsOn = _project?.startsOn;
  late String? _endsOn = _project?.endsOn;

  /// Null for one that is not there.
  late final Map<String, Money?> _amounts = {
    _price: _project?.price,
    _rate: _project?.hourlyRate,
    _budget: _project?.budget,
  };

  /// The amounts whose field holds something that is no amount. The field says so itself.
  final _wrong = <String>{};

  /// The amounts of a project that exists stay hidden here too, until the person wants to change them.
  late bool _amountsShown = _project == null || !ref.read(balanceHiddenProvider);

  /// What few people need. It is open when something in it is filled in, or wrong.
  late bool _more =
      _project != null &&
      (_project!.budget != null ||
          _startsOn != null ||
          _endsOn != null ||
          _project!.notes != null ||
          (_project!.isFixed && _project!.hourlyRate != null));
  bool _busy = false;
  Object? _error;

  /// Nobody knows whether the new project was added, and nothing keeps the API from adding it twice: it is sent again
  /// only on purpose.
  ApiFailure? _unsure;
  late final Json _before = _now();

  static const _fields = [
    'name',
    'contact_id',
    'billing_type',
    _price,
    _rate,
    'currency',
    'status',
    'starts_on',
    'ends_on',
    _budget,
    'notes', //
  ];

  bool get _isFixed => _billing == BillingType.fixed;
  bool get _isBilled => _project?.isBilled ?? false;

  @override
  void initState() {
    super.initState();
    _before;
  }

  @override
  void dispose() {
    _name.dispose();
    _notes.dispose();
    super.dispose();
  }

  /// The form as the API takes it, the amounts as values that can be compared.
  Json _now() {
    final notes = _notes.text.trim();
    return {
      'contact_id': _contact?.id,
      'name': _name.text.trim(),
      'status': _status.name,
      'billing_type': _billing.name,
      'currency': _currency,
      _price: _isFixed ? _amounts[_price] : null,
      _rate: _amounts[_rate],
      _budget: _amounts[_budget],
      'starts_on': _startsOn,
      'ends_on': _endsOn,
      'notes': notes.isEmpty ? null : notes,
    };
  }

  Map<String, String> _missing() {
    String t(String key) => context.t('projects.form.missing.$key');
    return {
      if (_name.text.trim().isEmpty) 'name': t('name'),
      if (_contact == null) 'contact_id': t('contact'),
      for (final field in [if (_isFixed) _price, _rate, _budget])
        if (_wrong.contains(field)) field: context.t('amount.number'),
      if (!_isFixed && _amounts[_rate] == null && !_wrong.contains(_rate)) _rate: t('rate'),
      if (_startsOn != null && _endsOn != null && _endsOn!.compareTo(_startsOn!) < 0) 'ends_on': t('ends_before'),
    };
  }

  void _show(Object error) {
    setState(() {
      _error = error;
      final wrong = error is ValidationFailure ? error.fields.keys.map((key) => key.split('.').first).toSet() : null;
      // Nothing that is wrong may be folded away.
      if (wrong != null &&
          (wrong.any(const {'status', 'starts_on', 'ends_on', _budget, 'notes'}.contains) ||
              (_isFixed && wrong.contains(_rate)))) {
        _more = true;
      }
    });
    // The fields a message can stand at are above, and the button is always in reach.
    if (error is ValidationFailure || _unsure != null) _scrollUp();
  }

  void _scrollUp() {
    final scroll = PrimaryScrollController.maybeOf(context);
    if (scroll?.hasClients ?? false) {
      unawaited(scroll!.animateTo(0, duration: const Duration(milliseconds: 200), curve: Curves.easeOut));
    }
  }

  Future<void> _save() async {
    final missing = _missing();
    if (missing.isNotEmpty) return _show(localValidation(missing));
    final project = _project;
    final Json body = {
      for (final MapEntry(:key, :value) in _now().entries)
        if (project == null ? value != null : value != _before[key]) key: value is Money ? value.toJson() : value,
    };
    if (body.isEmpty) return closePage<void>(context);

    setState(() {
      _busy = true;
      _error = null;
      _unsure = null;
    });
    // The answer may come after the user left the form or the workspace.
    final notices = ProjectNotices(context);
    final container = ProviderScope.containerOf(context, listen: false);
    final owner = container.read(workOwnerProvider);
    bool isHere() => container.read(workOwnerProvider) == owner;
    final changes = ref.read(projectChangesProvider.notifier);
    final tried = project == null ? WorkTried.addProject : WorkTried.save;
    try {
      final SavedProject saved = project == null ? await changes.create(body) : await changes.save(project.id, body);
      if (!isHere()) return;
      notices.saved(notices.strings.t(project == null ? 'projects.added' : 'common.saved'), saved.modules);
      if (mounted) closePage(context, saved.project);
    } on ApiFailure catch (failure) {
      if (mounted && isPageOpen(context)) {
        setState(() {
          _busy = false;
          if (project == null && isLost(failure)) _unsure = failure;
        });
        _unsure == null ? _show(failure) : _scrollUp();
      } else if (isHere() && failure is! UnauthenticatedFailure) {
        notices.say(leftWorkMessage(notices.strings, failure, tried: tried));
      }
    }
  }

  Future<void> _pickContact() async {
    final picked = await pickContact(context, current: _contact, role: ContactRole.client, moneyIn: true);
    if (picked != null && mounted) setState(() => _contact = picked.contact);
  }

  Future<void> _pickCurrency() async {
    final picked = await pickCurrency(context, current: _currency);
    if (picked == null || picked.code == _currency || !mounted) return;
    setState(() {
      _currency = picked.code;
      // The digits mean another amount now, and only a field that is there reads them again.
      _amountsShown = true;
      if (!_isFixed) _amounts[_price] = null;
      if (_amounts[_budget] != null || _wrong.contains(_budget) || (_isFixed && _amounts[_rate] != null)) _more = true;
    });
  }

  Future<void> _pickDay({required bool isFirst}) async {
    final today = todayOnPhone(ref);
    final picked = await pickDay(
      context,
      current: (isFirst ? _startsOn : _endsOn ?? _startsOn) ?? today,
      first: firstWorkDay,
      last: lastWorkDay,
      today: today,
    );
    if (picked != null && mounted) setState(() => isFirst ? _startsOn = picked : _endsOn = picked);
  }

  @override
  Widget build(BuildContext context) {
    // The fields learn from it how many decimals a currency has.
    ref.watch(currenciesProvider);
    final isNew = _project == null;
    return LeaveGuard(
      unsaved: _wrong.isNotEmpty || !mapEquals(_now(), _before),
      saving: _busy,
      child: AppPage(
        title: context.t(isNew ? 'projects.form.add_title' : 'projects.form.edit_title'),
        bottom: Column(
          mainAxisSize: MainAxisSize.min,
          crossAxisAlignment: CrossAxisAlignment.stretch,
          children: [
            WorkError(_error, fields: _fields, tried: isNew ? WorkTried.addProject : WorkTried.save),
            AppButton(
              key: const Key('project-save'),
              label: context.t(isNew ? 'projects.form.add' : 'common.save'),
              loading: _busy,
              onPressed: _unsure == null ? _save : null,
            ),
          ],
        ),
        // In one piece: a list would forget what is typed in a field that is scrolled away.
        children: [Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: _content(context))],
      ),
    );
  }

  List<Widget> _content(BuildContext context) {
    final canPick = !_isBilled && ref.watch(canProvider('contacts.view'));
    return [
      if (_unsure case final failure?) ...[
        UnsureNotice(
          failure,
          isStuck: true,
          message: context.t('projects.unsure.new'),
          againLabel: context.t('projects.unsure.again'),
          lookPermission: 'projects.view',
          onLook: () => openProjects(context, show: ProjectShow.all),
          onAgain: _busy ? null : _save,
        ),
        const SectionGap(),
      ],
      if (_isBilled) ...[
        NoticeCard(key: const Key('project-billed'), message: context.t('projects.form.billed')),
        const SectionGap(),
      ],
      AppTextField(
        key: const Key('project-name'),
        controller: _name,
        label: context.t('projects.form.name'),
        hint: context.t('projects.form.name_hint'),
        error: partError(_error, 'name'),
        maxLength: 150,
        autofocus: _project == null,
        textInputAction: TextInputAction.done,
        onChanged: (_) => setState(() {}),
      ),
      const SectionGap(),
      AppListCard(
        children: [
          PickRow(
            key: const Key('project-contact'),
            title: context.t('projects.form.contact'),
            leading: _contact == null ? null : InitialsAvatar(name: _contact!.name),
            value: _contact?.name,
            none: context.t('projects.form.missing.contact'),
            error: partError(_error, 'contact_id'),
            onPick: canPick ? _pickContact : null,
          ),
        ],
      ),
      const SectionGap(),
      FieldLabel(context.t('projects.form.billing')),
      Segments(
        choices: {
          for (final billing in BillingType.values)
            billing: (key: 'billing-${billing.name}', label: context.t('projects.form.${billing.name}')),
        },
        selected: _billing,
        onChanged: (billing) => setState(() => _billing = billing),
      ),
      Padding(
        padding: const EdgeInsetsDirectional.only(top: 6, start: AppSpacing.xs),
        child: Text(context.t('projects.form.${_billing.name}_hint'), style: AppText.caption),
      ),
      FieldProblem(partError(_error, 'billing_type')),
      const SectionGap(),
      _isFixed
          ? _amount(context, _price, 'projects.form.price', help: 'projects.form.price_hint', picksCurrency: true)
          : _amount(context, _rate, 'projects.form.rate', picksCurrency: true),
      FieldProblem(partError(_error, 'currency')),
      const SizedBox(height: AppSpacing.sm),
      Align(
        alignment: AlignmentDirectional.centerStart,
        child: AppButton(
          key: const Key('project-more'),
          label: context.t(_more ? 'projects.form.less' : 'projects.form.more'),
          kind: AppButtonKind.text,
          icon: _more ? LucideIcons.chevronUp : LucideIcons.chevronDown,
          expand: false,
          onPressed: () => setState(() => _more = !_more),
        ),
      ),
      if (_more) ..._folded(context),
    ];
  }

  List<Widget> _folded(BuildContext context) => [
    const SizedBox(height: AppSpacing.sm),
    FieldLabel(context.t('projects.form.status')),
    FilterChips(
      label: context.t('projects.form.status'),
      children: [
        for (final status in ProjectStatus.values)
          FilterChoice(
            key: ValueKey('status-${status.name}'),
            label: context.t('projects.status.${status.name}'),
            selected: status == _status,
            onTap: () => setState(() => _status = status),
          ),
      ],
    ),
    FieldProblem(partError(_error, 'status')),
    const SectionGap(),
    AppListCard(
      children: [
        for (final (field, day, isFirst) in [('starts_on', _startsOn, true), ('ends_on', _endsOn, false)])
          PickRow(
            key: Key('project-$field'),
            title: context.t('projects.form.$field'),
            value: day == null ? null : formatIsoDay(context.strings, day),
            none: context.t('projects.form.no_day'),
            clearLabel: context.t('projects.form.clear_day'),
            error: partError(_error, field),
            onPick: () => _pickDay(isFirst: isFirst),
            onClear: () => setState(() => isFirst ? _startsOn = null : _endsOn = null),
          ),
      ],
    ),
    const SectionGap(),
    if (_isFixed) ...[
      _amount(context, _rate, 'projects.form.extra_rate', help: 'projects.form.extra_rate_hint'),
      const SectionGap(),
    ],
    _amount(context, _budget, 'projects.form.budget', help: 'projects.form.budget_hint'),
    const SectionGap(),
    FieldLabel(context.t('projects.form.notes')),
    KeyedSubtree(
      key: const Key('project-notes'),
      child: TextField(
        controller: _notes,
        minLines: 2,
        maxLines: 6,
        keyboardType: TextInputType.multiline,
        inputFormatters: [LengthLimitingTextInputFormatter(2000)],
        onChanged: (_) => setState(() {}),
        style: AppText.body,
        decoration: InputDecoration(
          helperText: context.t('projects.form.notes_hint'),
          helperStyle: AppText.caption,
          errorText: partError(_error, 'notes'),
        ),
      ),
    ),
  ];

  Widget _amount(BuildContext context, String field, String label, {String? help, bool picksCurrency = false}) {
    final now = _amounts[field];
    if (!_amountsShown) {
      return AppListCard(
        children: [
          RecordRow(
            key: Key('$field-hidden'),
            title: context.t(label),
            lines: [Text(context.t('transactions.amount_show'), style: AppText.caption)],
            amount: now == null ? null : MoneyText(now, sign: MoneySign.none),
            onTap: () => setState(() => _amountsShown = true),
          ),
        ],
      );
    }
    return AmountField(
      key: Key(field),
      label: context.t(label),
      currency: _currency,
      initialAmount: now?.amount,
      emptyIsZero: true,
      help: help == null ? null : context.t(help),
      error: partError(_error, field),
      onCurrencyTap: picksCurrency && !_isBilled ? _pickCurrency : null,
      onChanged: (amount) => setState(() {
        amount == null ? _wrong.add(field) : _wrong.remove(field);
        // Nothing typed, or 0, is none.
        _amounts[field] = (amount?.amount ?? 0) == 0 ? null : amount;
      }),
    );
  }
}
