import 'dart:async';

import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';

import '../../../app/app_strings.dart';
import '../../../core/session/session_providers.dart';
import '../../../core/widgets/widgets.dart';
import '../domain/contact.dart';
import 'contact_form_screen.dart';
import 'contacts_providers.dart';
import 'parts.dart';

/// What was picked. [contact] is null for "no contact", which is offered only when asked for.
typedef ContactPick = ({ContactSummary? contact});

/// Picks one contact in a sheet: the API searches names, phone numbers and email addresses, and whoever may add contacts
/// makes a new one from what was typed. [current] is the one the record has already: it stands first and is marked, also
/// when it is in the archive; other archived ones are not offered. [role] keeps only clients, vendors... and is what a
/// new one becomes; without it [moneyIn] says that the contact pays the user, which makes a client likely ([usualRole]).
/// Returns null when the sheet was closed without a choice, and when the workspace changed.
///
/// It needs `contacts.view`: ask `canProvider` before offering it.
Future<ContactPick?> pickContact(
  BuildContext context, {
  ContactSummary? current,
  ContactRole? role,
  bool allowNone = false,
  bool moneyIn = false,
}) => showModalBottomSheet<ContactPick>(
  context: context,
  isScrollControlled: true,
  useSafeArea: true,
  builder: (_) => OwnerGuard(
    isSheet: true,
    child: _ContactPicker(current: current, role: role, allowNone: allowNone, moneyIn: moneyIn),
  ),
);

class _ContactPicker extends ConsumerStatefulWidget {
  const _ContactPicker({required this.current, required this.role, required this.allowNone, required this.moneyIn});

  final ContactSummary? current;
  final ContactRole? role;
  final bool allowNone;
  final bool moneyIn;

  @override
  ConsumerState<_ContactPicker> createState() => _ContactPickerState();
}

class _ContactPickerState extends ConsumerState<_ContactPicker> {
  final _search = TextEditingController();
  Timer? _typing;

  /// What the API is asked for: the text of the field once the typing pauses. Each text has its own answer, so a late
  /// one never stands under another text.
  String _query = '';

  ContactQuery get _asked => (search: _query, role: widget.role, archived: false);

  @override
  void dispose() {
    _typing?.cancel();
    _search.dispose();
    super.dispose();
  }

  void _searched(String text) {
    _typing?.cancel();
    // The row that adds what was typed follows at once.
    setState(() {});
    _typing = Timer(searchPause, () => setState(() => _query = text.trim()));
  }

  void _pick(ContactSummary? contact) => Navigator.of(context).pop((contact: contact));

  Future<void> _add() async {
    final added = await addContact(context, role: widget.role, moneyIn: widget.moneyIn, name: _search.text.trim());
    if (added != null && mounted) _pick(added);
  }

  @override
  Widget build(BuildContext context) {
    const gutter = AppSpacing.gutter;
    final feed = ref.watch(contactFeedProvider(_asked));
    final typed = _search.text.trim();
    final canAdd = !(feed.hasError && !feed.hasValue) && ref.watch(canProvider('contacts.create'));
    return Padding(
      padding: EdgeInsetsDirectional.only(bottom: MediaQuery.viewInsetsOf(context).bottom),
      child: SizedBox(
        height: MediaQuery.sizeOf(context).height * 0.9,
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            Padding(
              padding: const EdgeInsetsDirectional.symmetric(horizontal: gutter),
              child: Semantics(header: true, child: Text(context.t('contacts.pick'), style: AppText.sectionTitle)),
            ),
            Padding(
              padding: const EdgeInsetsDirectional.fromSTEB(gutter, AppSpacing.sm, gutter, AppSpacing.sm),
              child: AppTextField(
                key: const Key('contact-picker-search'),
                controller: _search,
                label: context.t('common.search'),
                textInputAction: TextInputAction.search,
                maxLength: 100,
                onChanged: _searched,
              ),
            ),
            Expanded(
              child: ListView(
                padding: const EdgeInsetsDirectional.only(bottom: AppSpacing.lg),
                children: _rows(context, feed),
              ),
            ),
            if (canAdd)
              Padding(
                padding: const EdgeInsetsDirectional.fromSTEB(gutter, AppSpacing.sm, gutter, AppSpacing.lg),
                child: AddContactButton(
                  key: const Key('contact-picker-add'),
                  label: typed.isEmpty ? context.t('contacts.add') : context.t('contacts.add_named', {'name': typed}),
                  kind: AppButtonKind.secondary,
                  onPressed: _add,
                ),
              ),
          ],
        ),
      ),
    );
  }

  List<Widget> _rows(BuildContext context, AsyncValue<Feed<Contact>> feed) {
    Widget inset(Widget child) => Padding(
      padding: const EdgeInsetsDirectional.symmetric(horizontal: AppSpacing.gutter),
      child: child,
    );
    final current = widget.current;
    final showCurrent = current != null && searchKey(current.name).contains(searchKey(_query));
    final value = feed.value;
    void retry() => ref.invalidate(contactFeedLoaderProvider(_asked));
    final contacts = exactFirst([...?value?.items.where((contact) => contact.id != current?.id)], _query);

    return [
      if (value != null && value.fromCache) inset(OfflineNotice(onRetry: retry)),
      if (widget.allowNone && _query.isEmpty)
        AppListRow(
          key: const Key('pick-contact-none'),
          title: context.t('contacts.pick_none'),
          trailing: current == null ? const ChosenMark() : null,
          onTap: () => _pick(null),
        ),
      if (showCurrent)
        AppListRow(
          key: ValueKey('pick-contact-${current.id}'),
          leading: InitialsAvatar(name: current.name),
          title: current.name,
          trailing: const ChosenMark(),
          onTap: () => _pick(current),
        ),
      if (value == null)
        inset(feed.hasError ? LoadError(feed.error!, onRetry: retry) : const LoadingBlocks(rows: 5))
      else ...[
        for (final contact in contacts)
          AppListRow(
            key: ValueKey('pick-contact-${contact.id}'),
            leading: InitialsAvatar(name: contact.name),
            title: contact.name,
            // Two contacts may have the same name: what they are tells them apart.
            caption: _caption(context, contact),
            onTap: () => _pick(contact),
          ),
        if (contacts.isEmpty && !showCurrent)
          inset(EmptyState(message: context.t(_query.isEmpty ? 'contacts.empty' : 'common.no_match'))),
        inset(MoreButton(feed: value, onMore: () => ref.read(contactFeedLoaderProvider(_asked).notifier).loadMore())),
      ],
    ];
  }

  String? _caption(BuildContext context, Contact contact) {
    final parts = [
      if (contact.roles.isNotEmpty) roleNames(context.strings, contact.roles),
      if (contact.phone case final phone?) leftToRight(phone),
    ];
    return parts.isEmpty ? null : parts.join(' · ');
  }
}
