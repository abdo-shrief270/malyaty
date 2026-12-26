import 'dart:async';

import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:lucide_icons_flutter/lucide_icons.dart';
import 'package:material_ui/material_ui.dart';

import '../../../app/app_strings.dart';
import '../../../core/session/session_providers.dart';
import '../../../core/widgets/widgets.dart';
import '../domain/account.dart';
import 'account_form_screen.dart';
import 'accounts_providers.dart';
import 'parts.dart';

/// Picks one of the accounts in use in a sheet, each with its balance and currency, private ones marked. [title] says
/// what for ("From which account?"). [currentId] is marked, and stays in the list when it is archived: a record keeps the
/// account it has. [exclude] leaves accounts out: the other side of a transfer. Whoever may add accounts can add one
/// here. Returns null when the sheet was closed without a choice.
Future<Account?> pickAccount(
  BuildContext context, {
  String? title,
  String? currentId,
  Set<String> exclude = const {},
}) => showModalBottomSheet<Account>(
  context: context,
  isScrollControlled: true,
  useSafeArea: true,
  builder: (_) => _AccountPicker(title: title, currentId: currentId, exclude: exclude),
);

class _AccountPicker extends ConsumerStatefulWidget {
  const _AccountPicker({required this.title, required this.currentId, required this.exclude});

  final String? title;
  final String? currentId;
  final Set<String> exclude;

  @override
  ConsumerState<_AccountPicker> createState() => _AccountPickerState();
}

class _AccountPickerState extends ConsumerState<_AccountPicker> {
  /// Fewer than this are seen at a glance.
  static const _searchFrom = 8;

  final _search = TextEditingController();
  bool _searches = false;

  @override
  void initState() {
    super.initState();
    final loader = ref.read(accountsLoaderProvider.notifier);
    scheduleMicrotask(loader.refresh);
  }

  @override
  void dispose() {
    _search.dispose();
    super.dispose();
  }

  Future<void> _add() async {
    final added = await addAccount(context);
    if (added != null && mounted) Navigator.of(context).pop(added);
  }

  List<Account> _offered(AccountList list) => [
    for (final account in list.all)
      if (!widget.exclude.contains(account.id) && (!account.isArchived || account.id == widget.currentId)) account,
  ];

  @override
  Widget build(BuildContext context) {
    const gutter = AppSpacing.gutter;
    final accounts = ref.watch(accountsProvider);
    final offered = accounts.value == null ? null : _offered(accounts.value!);
    final canAdd = offered != null && ref.watch(canProvider('accounts.create'));
    // Once it is there it stays, whatever loads behind it.
    _searches = _searches || (offered?.length ?? 0) >= _searchFrom;

    return Padding(
      padding: EdgeInsetsDirectional.only(bottom: MediaQuery.viewInsetsOf(context).bottom),
      child: SizedBox(
        height: MediaQuery.sizeOf(context).height * 0.9,
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            Padding(
              padding: const EdgeInsetsDirectional.fromSTEB(gutter, 0, gutter, AppSpacing.sm),
              child: Semantics(
                header: true,
                child: Text(widget.title ?? context.t('accounts.pick'), style: AppText.sectionTitle),
              ),
            ),
            if (_searches)
              Padding(
                padding: const EdgeInsetsDirectional.fromSTEB(gutter, 0, gutter, AppSpacing.sm),
                child: AppTextField(
                  key: const Key('account-search'),
                  controller: _search,
                  label: context.t('common.search'),
                  textInputAction: TextInputAction.search,
                  onChanged: (_) => setState(() {}),
                ),
              ),
            Expanded(
              child: offered == null
                  ? SingleChildScrollView(
                      padding: const EdgeInsetsDirectional.symmetric(horizontal: gutter),
                      child: accounts.hasError
                          ? AccountsLoadError(accounts.error!, onRetry: () => ref.invalidate(accountsLoaderProvider))
                          : const LoadingBlocks(rows: 5),
                    )
                  : _list(context, offered, fromCache: accounts.value!.fromCache),
            ),
            if (canAdd)
              Padding(
                padding: const EdgeInsetsDirectional.fromSTEB(gutter, AppSpacing.sm, gutter, AppSpacing.lg),
                child: AppButton(
                  key: const Key('account-picker-add'),
                  label: context.t('accounts.add'),
                  kind: AppButtonKind.secondary,
                  icon: LucideIcons.plus,
                  onPressed: _add,
                ),
              ),
          ],
        ),
      ),
    );
  }

  Widget _list(BuildContext context, List<Account> offered, {required bool fromCache}) {
    const gutter = AppSpacing.gutter;
    final query = _search.text.trim();
    AccountRow row(Account account) => AccountRow(
      account,
      key: ValueKey('pick-${account.id}'),
      showArchived: true,
      trailing: account.id == widget.currentId ? const ChosenMark() : null,
      onTap: () => Navigator.of(context).pop(account),
    );
    final rows = <Widget>[
      if (query.isNotEmpty)
        for (final account in AccountList.search(offered, query)) row(account)
      else
        for (final MapEntry(key: group, value: accounts) in AccountList.grouped(offered).entries) ...[
          Padding(
            padding: const EdgeInsetsDirectional.fromSTEB(gutter, AppSpacing.md, gutter, 0),
            child: Semantics(
              header: true,
              child: Text(context.t('accounts.group.${group.name}'), style: AppText.caption),
            ),
          ),
          for (final account in accounts) row(account),
        ],
    ];
    return ListView(
      padding: const EdgeInsetsDirectional.only(bottom: AppSpacing.lg),
      children: [
        if (fromCache)
          const Padding(
            padding: EdgeInsetsDirectional.symmetric(horizontal: gutter),
            child: AccountsOfflineNotice(),
          ),
        if (rows.isEmpty)
          Padding(
            padding: const EdgeInsetsDirectional.symmetric(horizontal: gutter),
            child: EmptyState(
              message: context.t(
                query.isNotEmpty
                    ? 'common.no_match'
                    : widget.exclude.isEmpty
                    ? 'accounts.pick_none'
                    : 'accounts.pick_no_other',
              ),
            ),
          )
        else
          ...rows,
      ],
    );
  }
}
