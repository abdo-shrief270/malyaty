import 'dart:async';

import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:lucide_icons_flutter/lucide_icons.dart';
import 'package:material_ui/material_ui.dart';

import '../../../app/app_strings.dart';
import '../../../app/workspace/choice_screen.dart' show currencyName;
import '../../../core/api/api_failure.dart';
import '../../../core/privacy/balance_visibility.dart';
import '../../../core/widgets/widgets.dart';
import '../domain/account.dart';
import 'account_extras.dart';
import 'account_form_screen.dart';
import 'accounts_providers.dart';
import 'checks_section.dart';
import 'parts.dart';
import 'reconcile_providers.dart';
import 'reconcile_screen.dart';

/// One account: its balance, its details, and what the member may do with it (the account's `can`): change it, hide it
/// from the others or share it, move it to the archive or bring it back, delete it. Each is explained before it happens.
class AccountScreen extends ConsumerStatefulWidget {
  const AccountScreen({super.key, required this.id});

  final String id;

  @override
  ConsumerState<AccountScreen> createState() => _AccountScreenState();
}

class _AccountScreenState extends ConsumerState<AccountScreen> {
  late final String _owner;

  /// The write that is running.
  String? _busy;
  Object? _error;
  bool _deleting = false;

  /// What was deleted here, for the moment until the screen is gone.
  Account? _deleted;

  AccountsLoader get _writer => ref.read(accountsLoaderProvider.notifier);

  @override
  void initState() {
    super.initState();
    _owner = ref.read(accountsOwnerProvider);
    scheduleMicrotask(_writer.refresh);
  }

  /// Asks, sends, and says what was done. Returns whether it was; a failure stands above the buttons.
  Future<bool> _run(
    String key,
    Future<void> Function() write, {
    required String title,
    required String message,
    required String confirm,
    required String done,
    bool danger = false,
  }) async {
    final confirmed = await showAppConfirm(
      context,
      title: title,
      message: message,
      confirmLabel: confirm,
      danger: danger,
    );
    // The question can stay open while the app moves to another workspace.
    if (!confirmed || !mounted || ref.read(accountsOwnerProvider) != _owner) return false;
    setState(() {
      _busy = key;
      _deleting = key == 'delete';
      _error = null;
    });
    try {
      await write();
      if (!mounted) return true;
      showAppMessage(context, done);
      return true;
    } on ApiFailure catch (failure) {
      if (mounted) setState(() => _error = failure);
      return false;
    } finally {
      if (mounted) setState(() => _busy = null);
    }
  }

  Future<void> _archive(Account account, {bool inUse = false}) => _run(
    'archive',
    () => _writer.archive(account.id),
    title: context.t(inUse ? 'accounts.in_use_title' : 'accounts.archive_title', {'name': account.name}),
    message: context.t(inUse ? 'accounts.in_use_archive' : 'accounts.archive_help'),
    confirm: context.t('accounts.archive'),
    done: context.t('accounts.archived_done', {'name': account.name}),
  );

  Future<void> _restore(Account account) => _run(
    'restore',
    () => _writer.save(account.id, const {'is_archived': false}),
    title: context.t('accounts.restore_title', {'name': account.name}),
    message: context.t('accounts.restore_help'),
    confirm: context.t('accounts.restore'),
    done: context.t('accounts.restored', {'name': account.name}),
  );

  Future<void> _turn(Account account) {
    final way = account.isPrivate ? 'share' : 'hide';
    return _run(
      'visibility',
      () => _writer.save(account.id, {'visibility': account.isPrivate ? 'workspace' : 'private'}),
      title: context.t('accounts.${way}_title', {'name': account.name}),
      message: context.t('accounts.${way}_help'),
      confirm: context.t('accounts.$way'),
      done: context.t('accounts.${way}_done', {'name': account.name}),
    );
  }

  Future<void> _delete(Account account) async {
    final deleted = await _run(
      'delete',
      () async {
        await _writer.delete(account.id);
        _deleted = account;
      },
      title: context.t('accounts.delete_title', {'name': account.name}),
      message: context.t('accounts.delete_help'),
      confirm: context.t('accounts.delete'),
      done: context.t('accounts.deleted', {'name': account.name}),
      danger: true,
    );
    if (!mounted) return;
    if (deleted) return closePage<void>(context);
    final error = _error;
    if (error is ApiFailure && error.code == 'account_in_use' && !account.isArchived && account.canArchive) {
      setState(() => _error = null);
      await _archive(account, inUse: true);
    }
  }

  @override
  Widget build(BuildContext context) {
    final accounts = ref.watch(accountsProvider);
    final account = _deleted ?? accounts.value?.find(widget.id);
    if (account == null) {
      return AppPage(
        title: context.t('accounts.one'),
        children: [
          if (accounts.hasValue)
            EmptyState(message: context.t('accounts.gone'))
          else if (accounts.hasError)
            AccountsLoadError(accounts.error!, onRetry: () => ref.invalidate(accountsLoaderProvider))
          else
            const LoadingBlocks(rows: 3),
        ],
      );
    }

    // The page builds only what is near the screen: the checks that are loaded stay when they are scrolled away.
    ref.listen(checksLoaderProvider(account.id), (_, _) {});
    final hidden = ref.watch(balanceHiddenProvider);
    final words = balanceWords(context.strings, account, hidden: hidden);
    return AppPage(
      title: accountTypeName(context.strings, account.type),
      onRefresh: () async => ref.invalidate(accountsLoaderProvider),
      actions: const [
        Padding(
          padding: EdgeInsetsDirectional.only(end: AppSpacing.md),
          child: BalanceToggleButton(),
        ),
      ],
      bottom: _error == null && !account.canUpdate
          ? null
          : Column(
              mainAxisSize: MainAxisSize.min,
              crossAxisAlignment: CrossAxisAlignment.stretch,
              children: [
                // Beside the thumb: the buttons below can be out of sight.
                AccountError(_error, deleting: _deleting),
                if (account.canUpdate)
                  AppButton(
                    key: const Key('account-edit'),
                    label: context.t('accounts.edit'),
                    icon: LucideIcons.pencil,
                    onPressed: _busy != null
                        ? null
                        : () =>
                              Navigator.of(context)
                                  .push(MaterialPageRoute<void>(builder: (_) => AccountFormScreen(account: account))),
                  ),
              ],
            ),
      children: [
        if (accounts.value?.fromCache ?? false) const AccountsOfflineNotice(),
        if (account.isArchived) ...[
          NoticeCard(icon: LucideIcons.archive, message: context.t('accounts.archived_notice')),
          const SectionGap(),
        ],
        Text(account.name, style: AppText.heroLabel),
        AccountBalance(account, key: const Key('account-balance'), style: AppText.heroFigure),
        if (words != null) Text(words, style: AppText.body.copyWith(color: AppColors.muted)),
        if (account.isPrivate) const PrivateMark(),
        if (account.canReconcile)
          Padding(
            padding: const EdgeInsetsDirectional.only(top: AppSpacing.section),
            child: AppButton(
              key: const Key('account-check'),
              label: context.t('accounts.check'),
              icon: LucideIcons.scale,
              kind: AppButtonKind.secondary,
              onPressed: _busy != null ? null : () => checkBalance(context, account),
            ),
          ),
        for (final extra in ref.watch(accountExtrasProvider)) extra(context, account),
        const SectionGap(),
        _details(context, account),
        ChecksSection(account),
        ..._actions(context, account),
      ],
    );
  }

  Widget _details(BuildContext context, Account account) {
    final strings = context.strings;
    Widget text(String value) => Text(value, style: AppText.body);
    final rows = <(String, Widget)>[
      if (account.institution case final name?)
        (account.type == AccountType.wallet ? 'accounts.provider' : 'accounts.institution', text(name)),
      if (account.lastFour case final digits?) ('accounts.last_four', text(maskedNumber(digits))),
      if (account.holder case final holder?) ('accounts.holder', text(holder.name)),
      ('accounts.currency', text(currencyName(strings, account.currency))),
      (
        account.isCard ? 'accounts.opening_card' : 'accounts.opening',
        Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            MoneyText(account.openingBalance, sign: account.isCard ? MoneySign.none : MoneySign.auto),
            Text(formatIsoDay(strings, account.openingOn), style: AppText.caption),
          ],
        ),
      ),
      ('accounts.seen_by', text(strings.t(account.isPrivate ? 'accounts.seen_by_me' : 'accounts.seen_by_all'))),
      ('accounts.spend', text(strings.t(account.inSafeToSpend ? 'accounts.yes' : 'accounts.no'))),
    ];
    return AppListCard(
      children: [
        for (final (label, value) in rows)
          MergeSemantics(
            child: Padding(
              padding: const EdgeInsetsDirectional.symmetric(
                horizontal: AppSpacing.cardPadding,
                vertical: AppSpacing.md,
              ),
              child: SizedBox(
                width: double.infinity,
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    Text(context.t(label), style: AppText.caption),
                    value,
                  ],
                ),
              ),
            ),
          ),
      ],
    );
  }

  List<Widget> _actions(BuildContext context, Account account) {
    Widget button(
      String key,
      String label,
      IconData icon,
      VoidCallback onPressed, {
      AppButtonKind kind = AppButtonKind.secondary,
    }) => Padding(
      padding: const EdgeInsetsDirectional.only(bottom: AppSpacing.sm),
      child: AppButton(
        key: Key('account-$key'),
        label: context.t(label),
        icon: icon,
        kind: kind,
        loading: _busy == key,
        onPressed: _busy != null ? null : onPressed,
      ),
    );

    final buttons = [
      if (account.canChangeVisibility)
        account.isPrivate
            ? button('visibility', 'accounts.share', LucideIcons.users, () => _turn(account))
            : button('visibility', 'accounts.hide', LucideIcons.lock, () => _turn(account)),
      if (account.isArchived && account.canUpdate)
        button('restore', 'accounts.restore', LucideIcons.archiveRestore, () => _restore(account))
      else if (!account.isArchived && account.canArchive)
        button('archive', 'accounts.archive', LucideIcons.archive, () => _archive(account)),
      if (account.canDelete)
        button('delete', 'accounts.delete', LucideIcons.trash2, () => _delete(account), kind: AppButtonKind.danger),
    ];
    return [
      const SectionGap(factor: 1.4),
      if (buttons.isEmpty) Text(context.t('accounts.fixed_help'), style: AppText.caption) else ...buttons,
    ];
  }
}
