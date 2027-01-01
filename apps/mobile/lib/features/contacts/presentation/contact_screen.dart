import 'dart:async';

import 'package:flutter/services.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:lucide_icons_flutter/lucide_icons.dart';
import 'package:material_ui/material_ui.dart';

import '../../../app/app_strings.dart';
import '../../../core/api/api_failure.dart';
import '../../../core/session/session_providers.dart';
import '../../../core/widgets/widgets.dart';
import '../domain/contact.dart';
import '../domain/due.dart';
import 'contact_extras.dart';
import 'contact_form_screen.dart';
import 'contacts_providers.dart';
import 'due_form_screen.dart';
import 'due_list.dart';
import 'parts.dart';

/// Opens the screen of the contact [id]. It needs `contacts.view`.
Future<void> openContact(BuildContext context, String id) =>
    Navigator.of(context).push(MaterialPageRoute<void>(builder: (_) => ContactScreen(id: id)));

/// One contact: what is open with them, how to reach them, their dues, and what may be done with it. Without `dues.view`
/// nothing about money is shown or asked for.
class ContactScreen extends StatelessWidget {
  const ContactScreen({super.key, required this.id});

  final String id;

  @override
  Widget build(BuildContext context) => OwnerGuard(child: _ContactPage(id: id));
}

class _ContactPage extends ConsumerStatefulWidget {
  const _ContactPage({required this.id});

  final String id;

  @override
  ConsumerState<_ContactPage> createState() => _ContactPageState();
}

class _ContactPageState extends ConsumerState<_ContactPage> {
  bool _busy = false;
  Object? _error;
  DueState _dues = DueState.owed;

  DueQuery get _query => (contactId: widget.id, direction: null, state: _dues, kind: null, from: null, to: null);

  Future<void> _refresh() => Future.wait([
    ref.read(contactLoaderProvider(widget.id).notifier).reload(),
    if (ref.read(canProvider('dues.view'))) ...[
      ref.read(contactBalanceLoaderProvider(widget.id).notifier).reload(),
      ref.read(dueFeedLoaderProvider(_query).notifier).refresh(),
    ],
  ]);

  void _edit(Contact contact) => unawaited(
    Navigator.of(context).push(MaterialPageRoute<void>(builder: (_) => ContactFormScreen(contact: contact))),
  );

  /// Runs a write and says what was done. On a failure the sentence stands above the buttons, unless [handled] took care
  /// of it.
  Future<bool> _run(
    Future<void> Function(ContactsChanges changes) write,
    String done, {
    Future<bool> Function(ApiFailure failure)? handled,
  }) async {
    setState(() {
      _busy = true;
      _error = null;
    });
    try {
      await write(ref.read(contactsChangesProvider.notifier));
      if (!mounted) return false;
      showAppMessage(context, done);
      setState(() => _busy = false);
      return true;
    } on ApiFailure catch (failure) {
      if (!mounted) return false;
      setState(() => _busy = false);
      if (handled != null && await handled(failure)) return false;
      if (mounted) setState(() => _error = failure);
      return false;
    }
  }

  Future<void> _setArchived(Contact contact, {required bool archived}) => _run(
    (changes) => changes.saveContact(contact.id, {'is_archived': archived}),
    context.t(archived ? 'contacts.archived_done' : 'contacts.restored', {'name': contact.name}),
  );

  Future<void> _delete(Contact contact) async {
    final confirmed = await showAppConfirm(
      context,
      title: context.t('contacts.delete_title', {'name': contact.name}),
      message: context.t('contacts.delete_confirm'),
      confirmLabel: context.t('contacts.delete'),
      danger: true,
    );
    if (!confirmed || !mounted) return;
    final deleted = await _run(
      (changes) => changes.deleteContact(contact.id),
      context.t('contacts.deleted', {'name': contact.name}),
      handled: (failure) async {
        if (failure.code != 'contact_in_use' || contact.isArchived || !contact.canUpdate) return false;
        final archive = await showAppConfirm(
          context,
          title: context.t('contacts.in_use_title', {'name': contact.name}),
          message: context.t('contacts.in_use_archive'),
          confirmLabel: context.t('contacts.archive'),
        );
        if (archive && mounted) await _setArchived(contact, archived: true);
        return true;
      },
    );
    if (deleted && mounted) closePage(context);
  }

  @override
  Widget build(BuildContext context) {
    ref.listen(contactProvider(widget.id), (before, now) {
      // Deleted by somebody else: the lists behind this screen still name it.
      if (now.error is NotFoundFailure && before?.error is! NotFoundFailure) {
        // Not while the providers are at it: the same answer may be loading the lists again right now.
        scheduleMicrotask(() {
          if (mounted) ref.read(contactsChangesProvider.notifier).gone(widget.id);
        });
      }
    });
    final loaded = ref.watch(contactProvider(widget.id));
    final contact = loaded.value?.value;
    final seesDues = ref.watch(canProvider('dues.view'));
    return AppPage(
      title: contact?.name ?? context.t('dues.contact'),
      onRefresh: _refresh,
      actions: [if (seesDues && contact != null) const EyeAction()],
      bottom: contact != null && !contact.isArchived && seesDues && ref.watch(canProvider('dues.create'))
          ? AppButton(
              key: const Key('contact-add-due'),
              label: context.t('dues.add'),
              icon: LucideIcons.plus,
              onPressed: () => addDue(context, contact: contact),
            )
          : null,
      children: [
        Loading<Loaded<Contact>>(
          value: loaded,
          onRetry: () => ref.invalidate(contactLoaderProvider(widget.id)),
          builder: (context, loaded) => Column(
            crossAxisAlignment: CrossAxisAlignment.stretch,
            children: _content(context, loaded, seesDues: seesDues),
          ),
        ),
      ],
    );
  }

  List<Widget> _content(BuildContext context, Loaded<Contact> loaded, {required bool seesDues}) {
    final (value: contact, :stale) = loaded;
    return [
      if (stale) OfflineNotice(onRetry: () => unawaited(_refresh())),
      if (contact.isArchived) ...[
        NoticeCard(icon: LucideIcons.archive, message: context.t('contacts.archived_notice')),
        const SectionGap(),
      ],
      if (contact.roles.isNotEmpty) Text(roleNames(context.strings, contact.roles), style: AppText.caption),
      const SizedBox(height: AppSpacing.md),
      if (seesDues) ...[_Balance(id: contact.id), const SectionGap()],
      _Details(contact: contact),
      for (final extra in ref.watch(contactExtrasProvider)) extra(context, contact),
      if (seesDues) ...[
        const SectionGap(factor: 1.5),
        SectionTitle(title: context.t('nav.dues')),
        const SizedBox(height: AppSpacing.sm),
        FilterChips(
          label: context.t('dues.state'),
          children: [
            for (final state in const [DueState.owed, DueState.settled, DueState.all])
              FilterChoice(
                key: ValueKey('dues-${state.name}'),
                label: context.t('dues.state.${state.name}'),
                selected: state == _dues,
                onTap: () => setState(() => _dues = state),
              ),
          ],
        ),
        const SizedBox(height: AppSpacing.md),
        DueList(query: _query, empty: context.t(_dues == DueState.owed ? 'balance.none' : 'dues.empty_filter')),
      ],
      const SectionGap(),
      ContactsError(_error),
      if (contact.canUpdate)
        AppButton(
          key: const Key('contact-edit'),
          label: context.t('contacts.edit'),
          kind: AppButtonKind.secondary,
          icon: LucideIcons.pencil,
          onPressed: _busy ? null : () => _edit(contact),
        ),
      if (contact.canUpdate) ...[
        const SizedBox(height: AppSpacing.sm),
        AppButton(
          key: Key(contact.isArchived ? 'contact-restore' : 'contact-archive'),
          label: context.t(contact.isArchived ? 'contacts.restore' : 'contacts.archive'),
          kind: AppButtonKind.secondary,
          icon: contact.isArchived ? LucideIcons.archiveRestore : LucideIcons.archive,
          onPressed: _busy ? null : () => _setArchived(contact, archived: !contact.isArchived),
        ),
      ],
      if (contact.canDelete) ...[
        const SizedBox(height: AppSpacing.sm),
        AppButton(
          key: const Key('contact-delete'),
          label: context.t('contacts.delete'),
          kind: AppButtonKind.danger,
          icon: LucideIcons.trash2,
          onPressed: _busy ? null : () => _delete(contact),
        ),
      ],
    ];
  }
}

/// What is open with a contact: each currency by itself, and what it comes to when there is more than one amount.
class _Balance extends ConsumerWidget {
  const _Balance({required this.id});

  final String id;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    void retry() => ref.invalidate(contactBalanceLoaderProvider(id));
    return AppCard(
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Semantics(header: true, child: Text(context.t('balance.title'), style: AppText.sectionTitle)),
          const SizedBox(height: AppSpacing.sm),
          Loading<Loaded<ContactBalance>>(
            value: ref.watch(contactBalanceProvider(id)),
            onRetry: retry,
            rows: 1,
            builder: (context, loaded) => _amounts(context, loaded.value),
          ),
        ],
      ),
    );
  }

  Widget _amounts(BuildContext context, ContactBalance balance) {
    final ContactBalance(:open, :net) = balance;
    if (open.isEmpty) return Text(context.t('balance.none'), style: AppText.body.copyWith(color: AppColors.muted));

    Widget side(String label, List<Money> amounts, MoneySign sign) => MergeSemantics(
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Text(label, style: AppText.caption),
          for (final amount in amounts) MoneyText(amount, sign: sign, style: AppText.statFigure),
        ],
      ),
    );

    final several = open.receivable.length + open.payable.length > 1;
    return Column(
      crossAxisAlignment: CrossAxisAlignment.start,
      spacing: AppSpacing.md,
      children: [
        if (open.receivable.isNotEmpty) side(context.t('balance.receivable'), open.receivable, MoneySign.incoming),
        if (open.payable.isNotEmpty) side(context.t('balance.payable'), open.payable, MoneySign.none),
        if (several || balance.isConverted) ...[
          const Divider(),
          MergeSemantics(
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                Text(
                  context.t(switch (net.amount) {
                    > 0 => 'balance.net_receivable',
                    < 0 => 'balance.net_payable',
                    _ => 'balance.net_even',
                  }),
                  style: AppText.caption,
                ),
                // The words say which way it goes.
                TotalFigure(
                  Money(net.amount.abs(), net.currency),
                  isConverted: balance.isConverted,
                  unconverted: balance.unconverted,
                ),
              ],
            ),
          ),
        ],
      ],
    );
  }
}

/// How to reach a contact. A tap copies: the app has no way to call or to write an email.
class _Details extends ConsumerWidget {
  const _Details({required this.contact});

  final Contact contact;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final Contact(:phone, :email, :notes, :linkedUserId) = contact;
    if (phone == null && email == null && notes == null && linkedUserId == null) {
      return Text(context.t('contacts.no_details'), style: AppText.body.copyWith(color: AppColors.muted));
    }
    Widget copied(String key, String title, String value, String action) => Semantics(
      hint: action,
      child: AppListRow(
        key: Key(key),
        title: title,
        caption: leftToRight(value),
        trailing: Row(
          mainAxisSize: MainAxisSize.min,
          spacing: AppSpacing.xs,
          children: [
            const Icon(LucideIcons.copy, size: 18, color: AppColors.primary),
            Text(context.t('common.copy'), style: AppText.status.copyWith(color: AppColors.primary)),
          ],
        ),
        onTap: () async {
          await Clipboard.setData(ClipboardData(text: value));
          if (context.mounted) showAppMessage(context, context.t('common.copied'));
        },
      ),
    );
    return AppListCard(
      children: [
        if (phone != null)
          copied('contact-phone', context.t('contacts.phone'), phone, context.t('contacts.copy_phone')),
        if (email != null)
          copied('contact-email', context.t('contacts.email'), email, context.t('contacts.copy_email')),
        if (linkedUserId != null)
          AppListRow(
            title: context.t('contacts.member'),
            caption: ref.watch(canProvider('tenancy.view'))
                ? switch (ref.watch(linkableMembersProvider)) {
                    AsyncValue(isLoading: true, value: null) => context.t('common.loading'),
                    final members => memberName(context.strings, members.value, linkedUserId),
                  }
                : context.t('contacts.member_unknown'),
          ),
        if (notes != null) AppListRow(title: context.t('contacts.notes'), caption: notes),
      ],
    );
  }
}
