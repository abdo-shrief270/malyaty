import 'dart:async';

import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:lucide_icons_flutter/lucide_icons.dart';
import 'package:material_ui/material_ui.dart';

import '../../../app/app_strings.dart';
import '../../../core/api/api_failure.dart';
import '../../../core/session/session_providers.dart';
import '../../../core/widgets/widgets.dart';
import '../domain/contact.dart';
import 'contact_form_screen.dart';
import 'contact_screen.dart';
import 'contacts_providers.dart';
import 'parts.dart';

/// The `contacts` entry of the navigation: everybody the workspace deals with, by name, with what is open with each. The
/// API searches and filters.
class ContactsScreen extends ConsumerWidget {
  const ContactsScreen({super.key});

  // Another workspace starts anew: what was searched for in the last one is not carried over.
  @override
  Widget build(BuildContext context, WidgetRef ref) => _Contacts(key: ValueKey(ref.watch(contactsOwnerProvider)));
}

class _Contacts extends ConsumerStatefulWidget {
  const _Contacts({super.key});

  @override
  ConsumerState<_Contacts> createState() => _ContactsState();
}

class _ContactsState extends ConsumerState<_Contacts> {
  final _search = TextEditingController();
  Timer? _typing;
  ContactQuery _query = (search: '', role: null, archived: false);

  @override
  void dispose() {
    _typing?.cancel();
    _search.dispose();
    super.dispose();
  }

  void _searched(String text) {
    _typing?.cancel();
    _typing = Timer(
      searchPause,
      () => setState(() => _query = (search: text.trim(), role: _query.role, archived: _query.archived)),
    );
  }

  void _retry() => ref.invalidate(contactFeedLoaderProvider(_query));

  @override
  Widget build(BuildContext context) {
    final feed = ref.watch(contactFeedProvider(_query));
    final refused = !feed.hasValue && feed.error is ForbiddenFailure;
    if (refused) {
      return AppPage(
        title: context.t('nav.contacts'),
        children: [LoadError(feed.error!, onRetry: _retry)],
      );
    }
    final canCreate = ref.watch(canProvider('contacts.create'));
    final canUpdate = ref.watch(canProvider('contacts.update'));
    final canManage = ref.watch(canProvider('contacts.manage'));
    final (:search, :role, :archived) = _query;
    void show({required ContactRole? role, required bool archived}) =>
        setState(() => _query = (search: _query.search, role: role, archived: archived));
    return AppPage(
      title: context.t('nav.contacts'),
      actions: [if (ref.watch(canProvider('dues.view'))) const EyeAction()],
      onRefresh: () => ref.read(contactFeedLoaderProvider(_query).notifier).refresh(),
      bottom: canCreate
          ? AddContactButton(
              key: const Key('contacts-add'),
              label: context.t('contacts.add'),
              onPressed: () => addContact(context, role: role),
            )
          : null,
      children: [
        AppTextField(
          key: const Key('contacts-search'),
          controller: _search,
          label: context.t('common.search'),
          textInputAction: TextInputAction.search,
          maxLength: 100,
          onChanged: _searched,
        ),
        const SizedBox(height: AppSpacing.md),
        FilterChips(
          label: context.t('contacts.filter'),
          children: [
            FilterChoice(
              key: const Key('contacts-all'),
              label: context.t('contacts.all'),
              selected: role == null,
              onTap: () => show(role: null, archived: archived),
            ),
            for (final each in ContactRole.values)
              FilterChoice(
                key: ValueKey('contacts-only-${each.name}'),
                label: context.t('contacts.only.${each.name}'),
                selected: role == each,
                onTap: () => show(role: each, archived: archived),
              ),
            FilterChoice(
              key: const Key('contacts-archive'),
              label: context.t('contacts.archive_list'),
              icon: LucideIcons.archive,
              selected: archived,
              onTap: () => show(role: role, archived: !archived),
            ),
          ],
        ),
        if (!canCreate && !canUpdate)
          _note(context.t('contacts.read_only'))
        else if (canUpdate && !canManage)
          _note(context.t('contacts.own_only')),
        const SectionGap(),
        Loading<Feed<Contact>>(
          value: feed,
          onRetry: _retry,
          rows: 6,
          builder: (context, feed) => Column(
            crossAxisAlignment: CrossAxisAlignment.stretch,
            children: [
              if (feed.fromCache) OfflineNotice(onRetry: _retry),
              if (feed.items.isEmpty)
                EmptyState(
                  message: context.t(
                    search.isNotEmpty
                        ? 'common.no_match'
                        : role != null
                        ? 'contacts.empty_role'
                        : archived
                        ? 'contacts.empty_archive'
                        : 'contacts.empty',
                  ),
                )
              else
                AppListCard(
                  children: [
                    for (final contact in exactFirst(feed.items, search))
                      ContactRow(
                        key: ValueKey('contact-${contact.id}'),
                        contact: contact,
                        onTap: () => openContact(context, contact.id),
                      ),
                  ],
                ),
              MoreButton(feed: feed, onMore: () => ref.read(contactFeedLoaderProvider(_query).notifier).loadMore()),
            ],
          ),
        ),
      ],
    );
  }

  Widget _note(String text) => Padding(
    padding: const EdgeInsetsDirectional.only(top: AppSpacing.md),
    child: Text(text, style: AppText.caption),
  );
}
