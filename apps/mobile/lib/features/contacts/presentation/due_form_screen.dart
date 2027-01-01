import 'package:flutter/foundation.dart' show mapEquals;
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';

import '../../../app/app_strings.dart';
import '../../../core/api/api_failure.dart';
import '../../../core/api/idempotency_key.dart';
import '../../../core/api/json.dart';
import '../../../core/money/money_formatter.dart';
import '../../../core/privacy/balance_visibility.dart';
import '../../../core/session/session_providers.dart';
import '../../../core/widgets/widgets.dart';
import '../../attachments/attachments_feature.dart';
import '../../currency/currency_feature.dart';
import '../data/contacts_api.dart';
import '../domain/contact.dart';
import '../domain/due.dart';
import 'contact_picker.dart';
import 'contacts_providers.dart';
import 'parts.dart';

/// The first and the last day the API takes.
const firstDueDay = '1900-01-01';
const lastDueDay = '2200-12-31';

/// Opens the form for a new due, with what is known already. It needs `dues.create`, and `contacts.view` to choose
/// somebody. Returns the due once it is saved, or null.
Future<Due?> addDue(
  BuildContext context, {
  DueDirection direction = DueDirection.receivable,
  ContactSummary? contact,
}) => Navigator.of(context).push(
  MaterialPageRoute<Due>(
    builder: (_) => DueFormScreen(direction: direction, contact: contact),
  ),
);

/// Opens the form that changes [due], as far as its `can.update` allows it. [fixed] says why the contact, who owes and the
/// currency stay as they are, where more than its payments holds them. Returns the due once it is saved, or null.
Future<Due?> changeDue(BuildContext context, Due due, {String? fixed}) => Navigator.of(context).push(
  MaterialPageRoute<Due>(
    builder: (_) => DueFormScreen(due: due, fixed: fixed),
  ),
);

/// The key of one due that is being recorded. The shell's key ends with every answer that could be read as JSON; this
/// one stays also after an answer without a due in it, so that "try again" can never record it twice. The form closes
/// after a success, and the next due has a key of its own.
class _DueKey extends IdempotencyKey {
  @override
  void renew() {}
}

/// A new due, or changing [due]. Once something is paid or waits, the contact, the currency and who owes are fixed.
class DueFormScreen extends StatelessWidget {
  const DueFormScreen({super.key, this.due, this.direction = DueDirection.receivable, this.contact, this.fixed});

  /// Null for a new one.
  final Due? due;

  /// What a new one starts with.
  final DueDirection direction;
  final ContactSummary? contact;

  /// Why the contact, who owes and the currency are fixed, where more than the payments holds them.
  final String? fixed;

  @override
  Widget build(BuildContext context) => OwnerGuard(
    child: _Form(due: due, direction: direction, contact: contact, fixed: fixed),
  );
}

class _Form extends ConsumerStatefulWidget {
  const _Form({required this.due, required this.direction, required this.contact, required this.fixed});

  final Due? due;
  final DueDirection direction;
  final ContactSummary? contact;
  final String? fixed;

  @override
  ConsumerState<_Form> createState() => _FormState();
}

class _FormState extends ConsumerState<_Form> {
  late DueDirection _direction = widget.due?.direction ?? widget.direction;
  late ContactSummary? _contact = widget.due?.contact ?? widget.contact;
  late final _title = TextEditingController(text: widget.due?.title);
  late final _notes = TextEditingController(text: widget.due?.notes);
  late Money? _amount = widget.due?.amount;
  late String _currency =
      widget.due?.amount.currency ?? ref.read(capabilitiesProvider).value?.baseCurrency ?? _workspaceCurrency;
  late String? _dueOn = widget.due?.dueOn;
  List<ChosenFile> _files = const [];
  final _once = _DueKey();

  /// The amount of a due that exists stays hidden here too, until the person wants to change it.
  late bool _amountShown = widget.due == null || !ref.read(balanceHiddenProvider);

  /// Something was typed as an amount, also when it is none yet.
  bool _amountTouched = false;
  bool _busy = false;
  Object? _error;
  late final Map<String, Object?> _before = _now();

  static const _fields = ['contact_id', 'direction', 'title', 'amount', 'due_on', 'notes'];

  String get _workspaceCurrency => ref.read(currentWorkspaceProvider)?.baseCurrency ?? 'EGP';

  @override
  void initState() {
    super.initState();
    _before;
  }

  @override
  void dispose() {
    _title.dispose();
    _notes.dispose();
    super.dispose();
  }

  /// The form as the API takes it, the amount as a value that can be compared.
  Map<String, Object?> _now() {
    final notes = _notes.text.trim();
    return {
      'contact_id': _contact?.id,
      'direction': _direction.name,
      'title': _title.text.trim(),
      'amount': _amount,
      'due_on': _dueOn,
      'notes': notes.isEmpty ? null : notes,
    };
  }

  /// Something of [field] is changed: what was wrong there is said no more.
  void _change(String field, [void Function()? change]) => setState(() {
    change?.call();
    _error = withoutFields(_error, {field});
  });

  void _show(Object error) {
    setState(() => _error = error);
    // The fields a message can stand at are above, and the button is always in reach.
    final scroll = PrimaryScrollController.maybeOf(context);
    if (error is ValidationFailure && (scroll?.hasClients ?? false)) {
      scroll!.animateTo(0, duration: const Duration(milliseconds: 200), curve: Curves.easeOut);
    }
  }

  Future<void> _save() async {
    final due = widget.due;
    final amount = _amount;
    final missing = {
      if (_contact == null) 'contact_id': context.t('dues.pick_contact'),
      if (_title.text.trim().isEmpty) 'title': context.t('validation.required'),
      if (amount == null || amount.amount <= 0)
        'amount': context.t(amount == null ? 'validation.required' : 'dues.amount_positive')
      else if (due != null && due.hasPayments && amount.amount < due.taken.amount)
        'amount': context.t('dues.amount_below', {'amount': ref.read(moneyFormatterProvider).format(due.taken)}),
    };
    if (missing.isNotEmpty) return _show(localValidation(missing));

    final Json body = {
      for (final MapEntry(:key, :value) in _now().entries)
        if (due == null ? value != null : value != _before[key]) key: value is Money ? value.toJson() : value,
    };
    if (body.isEmpty) return closePage<void>(context);

    setState(() {
      _busy = true;
      _error = null;
    });
    // The answer may come after the user left the form or the workspace.
    final messages = LateMessages(context);
    final container = ProviderScope.containerOf(context, listen: false);
    final owner = container.read(contactsOwnerProvider);
    bool isHere() => container.read(contactsOwnerProvider) == owner;
    final api = ref.read(contactsApiProvider);
    final changes = ref.read(contactsChangesProvider.notifier);
    try {
      final saved = due == null ? await changes.createDue(body, once: _once) : await changes.saveDue(due.id, body);
      // From here on the due exists: whatever happens to its files, the form is not sent again.
      if (!isHere()) return;
      final open = mounted && isPageOpen(context);
      final done = due != null
          ? 'common.saved'
          : open || _files.isEmpty
          ? 'dues.added'
          : 'dues.added_no_files';
      messages.say(messages.strings.t(done));
      if (!open || !mounted) return;
      if (_files.isNotEmpty) {
        // A question about leaving may still be open.
        closeAbove(context);
        await uploadChosenFiles(
          context,
          recordType: 'due',
          recordId: saved.id,
          files: _files,
          load: () async => (await api.due(saved.id)).attachments,
        );
        if (!mounted || !isHere()) return;
      }
      closePage(context, saved);
    } on ApiFailure catch (failure) {
      if (mounted && isPageOpen(context)) {
        setState(() => _busy = false);
        _show(failure);
      } else if (isHere() && failure is! UnauthenticatedFailure) {
        messages.say(leftFormMessage(messages.strings, failure, due == null ? Tried.addDue : Tried.change));
      }
    }
  }

  Future<void> _pickContact() async {
    final picked = await pickContact(context, current: _contact, moneyIn: _direction == DueDirection.receivable);
    if (picked != null && mounted) _change('contact_id', () => _contact = picked.contact);
  }

  Future<void> _pickCurrency() async {
    final picked = await pickCurrency(context, current: _currency);
    if (picked != null && mounted) _change('amount', () => _currency = picked.code);
  }

  Future<void> _pickDueDay() async {
    final today = isoDay(ref.read(clockProvider)().toLocal());
    final picked = await pickDay(context, current: _dueOn ?? today, first: firstDueDay, last: lastDueDay, today: today);
    if (picked != null && mounted) _change('due_on', () => _dueOn = picked);
  }

  @override
  Widget build(BuildContext context) {
    // The field learns from it how many decimals a currency has.
    ref.watch(currenciesProvider);
    final due = widget.due;
    final why = widget.fixed ?? ((due?.hasPayments ?? false) ? context.t('dues.fixed_help') : null);
    final fixed = why != null;
    return LeaveGuard(
      unsaved: _amountTouched || _files.isNotEmpty || !mapEquals(_now(), _before),
      saving: _busy,
      savingMessage: _files.isEmpty ? null : context.t('dues.leave_saving_files'),
      child: AppPage(
        title: context.t(due == null ? 'dues.add' : 'dues.edit'),
        bottom: Column(
          mainAxisSize: MainAxisSize.min,
          crossAxisAlignment: CrossAxisAlignment.stretch,
          children: [
            ContactsError(_error, fields: _fields, tried: due == null ? Tried.addDue : Tried.change),
            AppButton(key: const Key('due-save'), label: context.t('common.save'), loading: _busy, onPressed: _save),
          ],
        ),
        children: [
          if (fixed) ...[
            NoticeCard(message: why),
            const SizedBox(height: AppSpacing.md),
            Text(dueSentence(context.strings, due!), style: AppText.rowTitle),
          ] else ...[
            FieldLabel(context.t('dues.who_owes')),
            DirectionChoice(
              selected: _direction,
              onChanged: (direction) => _change('direction', () => _direction = direction),
            ),
            Padding(
              padding: const EdgeInsetsDirectional.only(top: 6, start: AppSpacing.xs),
              child: Text(context.t('dues.${_direction.name}_help'), style: AppText.caption),
            ),
            FieldProblem(partError(_error, 'direction')),
            const SectionGap(),
            _contactCard(context),
          ],
          const SectionGap(),
          AppTextField(
            key: const Key('due-title'),
            controller: _title,
            label: context.t('dues.for_what'),
            hint: context.t('dues.for_what_hint'),
            error: partError(_error, 'title'),
            maxLength: 150,
            textInputAction: TextInputAction.next,
            onChanged: (_) => _change('title'),
          ),
          const SectionGap(),
          if (_amountShown)
            AmountField(
              key: const Key('due-amount'),
              label: context.t('dues.how_much'),
              currency: _currency,
              initialAmount: due?.amount.amount,
              error: partError(_error, 'amount'),
              // Its own page says it in the notice.
              help: due?.kind == DueKind.loan && widget.fixed == null ? context.t('dues.loan_amount_help') : null,
              onCurrencyTap: fixed ? null : _pickCurrency,
              onChanged: (amount) => _change('amount', () {
                _amount = amount;
                _amountTouched = true;
              }),
            )
          else
            _hiddenAmount(context, due!),
          const SectionGap(),
          AppListCard(
            children: [
              DayRow(
                key: const Key('due-day'),
                title: context.t('dues.day'),
                day: _dueOn,
                none: context.t('dues.day_none'),
                clearLabel: context.t('dues.day_clear'),
                onPick: _pickDueDay,
                onClear: () => _change('due_on', () => _dueOn = null),
                error: partError(_error, 'due_on'),
              ),
            ],
          ),
          const SectionGap(),
          NotesField(
            key: const Key('due-notes'),
            label: context.t('dues.notes'),
            controller: _notes,
            error: partError(_error, 'notes'),
            onChanged: (_) => _change('notes'),
          ),
          // The files of a due that exists are on its own screen.
          if (due == null)
            Padding(
              padding: const EdgeInsetsDirectional.only(top: AppSpacing.section),
              child: AttachmentFilesField(files: _files, onChanged: (files) => setState(() => _files = files)),
            ),
          if (!ref.watch(isAloneProvider))
            Padding(
              padding: const EdgeInsetsDirectional.only(top: AppSpacing.md),
              child: Text(context.t('dues.shared_help'), key: const Key('due-shared'), style: AppText.caption),
            ),
        ],
      ),
    );
  }

  Widget _contactCard(BuildContext context) {
    final canPick = ref.watch(canProvider('contacts.view'));
    return AppListCard(
      children: [
        AppListRow(
          key: const Key('due-contact'),
          leading: _contact == null ? null : InitialsAvatar(name: _contact!.name),
          title: context.t('dues.contact'),
          caption: _contact?.name ?? context.t('dues.contact_pick'),
          status: partError(_error, 'contact_id'),
          statusColor: AppColors.danger,
          chevron: canPick,
          onTap: canPick ? _pickContact : null,
        ),
      ],
    );
  }

  Widget _hiddenAmount(BuildContext context, Due due) => AppListCard(
    children: [
      AppListRow(
        key: const Key('due-amount-hidden'),
        title: context.t('dues.how_much'),
        caption: context.t('dues.amount_change'),
        trailing: MoneyText(due.amount, sign: MoneySign.none),
        onTap: () => setState(() => _amountShown = true),
      ),
    ],
  );
}
