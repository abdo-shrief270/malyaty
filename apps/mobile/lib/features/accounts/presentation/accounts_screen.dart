import 'dart:async';

import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:lucide_icons_flutter/lucide_icons.dart';
import 'package:material_ui/material_ui.dart';

import '../../../app/app_strings.dart';
import '../../../core/api/api_failure.dart';
import '../../../core/session/session_providers.dart';
import '../../../core/widgets/widgets.dart';
import '../domain/account.dart';
import 'account_form_screen.dart';
import 'account_screen.dart';
import 'accounts_providers.dart';
import 'parts.dart';
import 'total.dart';

/// "Accounts": what everything comes to in one number and a sentence, then the accounts in groups, each with its
/// balance in its own currency, and the archive closed at the end. A tap opens the account.
class AccountsScreen extends ConsumerStatefulWidget {
  const AccountsScreen({super.key});

  @override
  ConsumerState<AccountsScreen> createState() => _AccountsScreenState();
}

class _AccountsScreenState extends ConsumerState<AccountsScreen> {
  bool _archiveOpen = false;
  late final AppLifecycleListener _lifecycle;

  @override
  void initState() {
    super.initState();
    final loader = ref.read(accountsLoaderProvider.notifier);
    scheduleMicrotask(loader.refresh);
    // As a tab the screen stays built: whoever comes back to the app sees what others did meanwhile.
    _lifecycle = AppLifecycleListener(onShow: loader.refresh);
  }

  @override
  void dispose() {
    _lifecycle.dispose();
    super.dispose();
  }

  void _open(Account account) =>
      Navigator.of(context).push(MaterialPageRoute<void>(builder: (_) => AccountScreen(id: account.id)));

  @override
  Widget build(BuildContext context) {
    final accounts = ref.watch(accountsProvider);
    final canCreate = ref.watch(canProvider('accounts.create'));
    final canUpdate = ref.watch(canProvider('accounts.update'));
    final title = context.t('accounts.title');
    // The permission can be in the capabilities although the role has changed.
    if (accounts.error is ForbiddenFailure) {
      return AppPage(
        title: title,
        children: [AccountsLoadError(accounts.error!, onRetry: () {})],
      );
    }

    return AppPage(
      title: title,
      onRefresh: () async => ref.invalidate(accountsLoaderProvider),
      actions: const [
        Padding(
          padding: EdgeInsetsDirectional.only(end: AppSpacing.md),
          child: BalanceToggleButton(),
        ),
      ],
      // The empty list has its own.
      bottom: !canCreate || (accounts.value?.inUse.isEmpty ?? true)
          ? null
          : AppButton(
              key: const Key('accounts-add'),
              label: context.t('accounts.add'),
              icon: LucideIcons.plus,
              onPressed: () => addAccount(context),
            ),
      children: [
        AsyncBody<AccountList>(
          value: accounts,
          onRetry: () => ref.invalidate(accountsLoaderProvider),
          loading: const LoadingBlocks(rows: 5),
          builder: (context, list) => _content(context, list, canCreate: canCreate, canUpdate: canUpdate),
        ),
      ],
    );
  }

  Widget _content(BuildContext context, AccountList list, {required bool canCreate, required bool canUpdate}) {
    final inUse = list.inUse;
    final archived = list.archived;
    return Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        if (list.fromCache) const AccountsOfflineNotice(),
        if (inUse.isEmpty)
          EmptyState(
            message: context.t(canCreate ? 'accounts.empty' : 'accounts.empty_read_only'),
            actionLabel: canCreate ? context.t('accounts.add') : null,
            actionIcon: LucideIcons.plus,
            onAction: canCreate ? () => addAccount(context) : null,
          )
        else ...[
          AccountsTotal(list),
          if (!canCreate && !canUpdate) ...[
            const SizedBox(height: AppSpacing.md),
            Text(context.t('accounts.read_only'), style: AppText.caption),
          ],
          for (final MapEntry(key: group, value: accounts) in AccountList.grouped(inUse).entries) ...[
            const SectionGap(factor: 1.4),
            SectionTitle(title: context.t('accounts.group.${group.name}')),
            const SizedBox(height: AppSpacing.sm),
            AppListCard(
              children: [
                for (final account in accounts)
                  AccountRow(account, key: ValueKey('account-${account.id}'), onTap: () => _open(account)),
              ],
            ),
          ],
        ],
        if (archived.isNotEmpty) ...[
          const SectionGap(factor: 1.4),
          AppListCard(
            children: [
              Semantics(
                expanded: _archiveOpen,
                child: AppListRow(
                  key: const Key('accounts-archive'),
                  title: context.t('accounts.archived', {'count': archived.length}),
                  caption: context.t('accounts.archived_help'),
                  faded: true,
                  trailing: Icon(
                    _archiveOpen ? LucideIcons.chevronUp : LucideIcons.chevronDown,
                    color: AppColors.muted,
                  ),
                  onTap: () => setState(() => _archiveOpen = !_archiveOpen),
                ),
              ),
              if (_archiveOpen)
                for (final account in archived)
                  AccountRow(account, key: ValueKey('account-${account.id}'), faded: true, onTap: () => _open(account)),
            ],
          ),
        ],
      ],
    );
  }
}
