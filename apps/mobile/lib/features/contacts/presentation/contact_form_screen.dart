import 'package:flutter/foundation.dart' show mapEquals;
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:lucide_icons_flutter/lucide_icons.dart';
import 'package:material_ui/material_ui.dart';

import '../../../app/app_strings.dart';
import '../../../core/api/api_failure.dart';
import '../../../core/api/json.dart';
import '../../../core/session/session_providers.dart';
import '../../../core/widgets/widgets.dart';
import '../data/contacts_api.dart';
import '../domain/contact.dart';
import 'contacts_providers.dart';
import 'parts.dart';

/// Opens the form for a new contact and returns it once it is saved, or null.
Future<Contact?> addContact(BuildContext context, {ContactRole? role, bool moneyIn = false, String name = ''}) =>
    Navigator.of(context).push(
      MaterialPageRoute<Contact>(
        builder: (_) => ContactFormScreen(role: role, moneyIn: moneyIn, name: name),
      ),
    );

/// A new contact, or changing [contact]: the name, what they are to the workspace, how to reach them, notes, and the
/// member they are.
class ContactFormScreen extends StatelessWidget {
  const ContactFormScreen({super.key, this.contact, this.role, this.moneyIn = false, this.name = ''});

  /// Null for a new one.
  final Contact? contact;

  /// What a new one is until the person says otherwise. Null for what is most likely ([usualRole]).
  final ContactRole? role;

  /// It is somebody who pays the user.
  final bool moneyIn;
  final String name;

  @override
  Widget build(BuildContext context) => OwnerGuard(
    child: _Form(contact: contact, role: role, moneyIn: moneyIn, name: name),
  );
}

class _Form extends ConsumerStatefulWidget {
  const _Form({required this.contact, required this.role, required this.moneyIn, required this.name});

  final Contact? contact;
  final ContactRole? role;
  final bool moneyIn;
  final String name;

  @override
  ConsumerState<_Form> createState() => _FormState();
}

class _FormState extends ConsumerState<_Form> {
  late final _name = TextEditingController(text: widget.contact?.name ?? widget.name);
  late final _phone = TextEditingController(text: widget.contact?.phone);
  late final _email = TextEditingController(text: widget.contact?.email);
  late final _notes = TextEditingController(text: widget.contact?.notes);
  late final Set<ContactRole> _roles = {...?widget.contact?.roles, ?widget.role};
  late String? _linkedUserId = widget.contact?.linkedUserId;
  late final Map<String, Object?> _before = _now();
  bool _busy = false;
  Object? _error;

  static const _fields = ['name', 'phone', 'email', 'notes', 'is_client', 'linked_user_id'];

  @override
  void initState() {
    super.initState();
    if (widget.contact == null && _roles.isEmpty) {
      final likely = usualRole(ref.read(currentWorkspaceProvider)?.persona, moneyIn: widget.moneyIn);
      if (likely != null) _roles.add(likely);
    }
    _before;
  }

  @override
  void dispose() {
    for (final field in [_name, _phone, _email, _notes]) {
      field.dispose();
    }
    super.dispose();
  }

  /// The form as the API takes it.
  Map<String, Object?> _now() {
    String? text(TextEditingController field) {
      final typed = field.text.trim();
      return typed.isEmpty ? null : typed;
    }

    return {
      'name': _name.text.trim(),
      'phone': text(_phone),
      'email': text(_email),
      'notes': text(_notes),
      for (final role in ContactRole.values) role.field: _roles.contains(role),
      'linked_user_id': _linkedUserId,
    };
  }

  void _show(Object error) {
    setState(() => _error = error);
    // The fields a message can stand at are above, and the button is always in reach.
    final scroll = PrimaryScrollController.maybeOf(context);
    if (error is ValidationFailure && (scroll?.hasClients ?? false)) {
      scroll!.animateTo(0, duration: const Duration(milliseconds: 200), curve: Curves.easeOut);
    }
  }

  Future<void> _save() async {
    final now = _now();
    final missing = {
      if (now['name'] == '') 'name': context.t('validation.required'),
      if (_roles.isEmpty) 'is_client': context.t('contacts.pick_role'),
    };
    if (missing.isNotEmpty) return _show(localValidation(missing));

    final contact = widget.contact;
    final Json body = {
      for (final MapEntry(:key, :value) in now.entries)
        if (contact == null || value != _before[key]) key: value,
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
    final changes = ref.read(contactsChangesProvider.notifier);
    try {
      final saved = contact == null ? await changes.createContact(body) : await changes.saveContact(contact.id, body);
      if (!isHere()) return;
      messages.say(
        contact == null
            ? messages.strings.t('contacts.added', {'name': saved.name})
            : messages.strings.t('common.saved'),
      );
      if (mounted) closePage(context, saved);
    } on ApiFailure catch (failure) {
      if (mounted && isPageOpen(context)) {
        setState(() => _busy = false);
        _show(failure);
      } else if (isHere() && failure is! UnauthenticatedFailure) {
        messages.say(leftFormMessage(messages.strings, failure, contact == null ? Tried.addContact : Tried.change));
      }
    }
  }

  Future<void> _pickMember() async {
    final picked = await showAppSheet<({String? id})>(
      context,
      title: context.t('contacts.member_link'),
      builder: (_) => OwnerGuard(isSheet: true, child: _MemberChoice(current: _linkedUserId)),
    );
    if (picked != null && mounted) setState(() => _linkedUserId = picked.id);
  }

  @override
  Widget build(BuildContext context) {
    final contact = widget.contact;
    void changed([String? _]) => setState(() {});
    return LeaveGuard(
      unsaved: !mapEquals(_now(), _before),
      saving: _busy,
      child: AppPage(
        title: context.t(contact == null ? 'contacts.add' : 'contacts.edit'),
        bottom: Column(
          mainAxisSize: MainAxisSize.min,
          crossAxisAlignment: CrossAxisAlignment.stretch,
          children: [
            ContactsError(_error, fields: _fields, tried: contact == null ? Tried.addContact : Tried.change),
            AppButton(
              key: const Key('contact-save'),
              label: context.t('common.save'),
              loading: _busy,
              onPressed: _save,
            ),
          ],
        ),
        children: [
          AppTextField(
            key: const Key('contact-name'),
            controller: _name,
            label: context.t('contacts.name'),
            error: partError(_error, 'name'),
            maxLength: 150,
            textInputAction: TextInputAction.next,
            onChanged: changed,
          ),
          const SectionGap(),
          FieldLabel(context.t('contacts.roles')),
          AppListCard(
            children: [
              for (final role in ContactRole.values)
                MergeSemantics(
                  child: AppListRow(
                    key: ValueKey('contact-role-${role.name}'),
                    title: context.t('contacts.role.${role.name}'),
                    trailing: Checkbox(value: _roles.contains(role), onChanged: (_) => _toggle(role)),
                    onTap: () => _toggle(role),
                  ),
                ),
            ],
          ),
          FieldProblem(partError(_error, 'is_client')),
          Padding(
            padding: const EdgeInsetsDirectional.only(top: 6, start: AppSpacing.xs),
            child: Text(context.t('contacts.roles_help'), style: AppText.caption),
          ),
          const SectionGap(),
          AppTextField(
            key: const Key('contact-phone'),
            controller: _phone,
            label: context.t('contacts.phone'),
            hint: context.t('contacts.optional'),
            error: partError(_error, 'phone'),
            keyboardType: TextInputType.phone,
            maxLength: 40,
            leftToRight: true,
            textInputAction: TextInputAction.next,
            onChanged: changed,
          ),
          const SectionGap(),
          AppTextField(
            key: const Key('contact-email'),
            controller: _email,
            label: context.t('contacts.email'),
            hint: context.t('contacts.optional'),
            error: partError(_error, 'email'),
            keyboardType: TextInputType.emailAddress,
            maxLength: 254,
            leftToRight: true,
            textInputAction: TextInputAction.next,
            onChanged: changed,
          ),
          const SectionGap(),
          NotesField(
            key: const Key('contact-notes'),
            label: context.t('contacts.notes'),
            controller: _notes,
            error: partError(_error, 'notes'),
            onChanged: changed,
          ),
          if (ref.watch(canProvider('tenancy.view'))) _member(context),
        ],
      ),
    );
  }

  void _toggle(ContactRole role) => setState(() => _roles.remove(role) || _roles.add(role));

  /// Which member this is. Not asked where there is nobody else.
  Widget _member(BuildContext context) {
    final members = ref.watch(linkableMembersProvider);
    final known = members.value;
    if (_linkedUserId == null && (known == null ? !members.hasError : known.length < 2)) {
      return const SizedBox.shrink();
    }
    return Padding(
      padding: const EdgeInsetsDirectional.only(top: AppSpacing.section),
      child: AppListCard(
        children: [
          AppListRow(
            key: const Key('contact-member'),
            title: context.t('contacts.member_link'),
            caption: _linkedUserId == null
                ? context.t('contacts.member_none')
                : memberName(context.strings, known, _linkedUserId!),
            status: partError(_error, 'linked_user_id'),
            statusColor: AppColors.danger,
            chevron: true,
            onTap: _pickMember,
          ),
        ],
      ),
    );
  }
}

/// The name of the member [userId], or that it is not known: they left, or the members did not load.
String memberName(AppStrings strings, List<LinkableMember>? members, String userId) {
  final member = members?.where((member) => member.userId == userId).firstOrNull;
  if (member == null) return strings.t('contacts.member_unknown');
  return member.isMe ? strings.t('contacts.member_you', {'name': member.name}) : member.name;
}

class _MemberChoice extends ConsumerWidget {
  const _MemberChoice({required this.current});

  final String? current;

  @override
  Widget build(BuildContext context, WidgetRef ref) => Loading<List<LinkableMember>>(
    value: ref.watch(linkableMembersProvider),
    onRetry: () => retryMembers(ref),
    rows: 3,
    builder: (context, members) => AppListCard(
      children: [
        AppListRow(
          key: const Key('member-none'),
          title: context.t('contacts.member_none'),
          trailing: current == null ? const ChosenMark() : null,
          onTap: () => Navigator.of(context).pop((id: null)),
        ),
        for (final member in members)
          AppListRow(
            key: ValueKey('member-${member.userId}'),
            leading: InitialsAvatar(name: member.name),
            title: memberName(context.strings, members, member.userId),
            trailing: member.userId == current ? const ChosenMark() : null,
            onTap: () => Navigator.of(context).pop((id: member.userId)),
          ),
      ],
    ),
  );
}

/// The button of a list that adds to it.
class AddContactButton extends StatelessWidget {
  const AddContactButton({super.key, required this.label, required this.onPressed, this.kind = AppButtonKind.primary});

  final String label;
  final VoidCallback onPressed;
  final AppButtonKind kind;

  @override
  Widget build(BuildContext context) =>
      AppButton(label: label, kind: kind, icon: LucideIcons.userPlus, onPressed: onPressed);
}
