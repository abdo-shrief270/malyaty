import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';

import '../../../app/app_strings.dart';
import '../../../core/session/session_providers.dart';
import '../../../core/widgets/widgets.dart';
import '../domain/account.dart';
import 'accounts_providers.dart';
import 'parts.dart';

/// Picks the member who holds the money of a custody. Returns null when the sheet was closed without a choice.
Future<AccountHolder?> pickAccountHolder(BuildContext context, {String? currentId}) => showAppSheet<AccountHolder>(
  context,
  title: context.t('accounts.holder_pick'),
  builder: (_) => _Members(currentId: currentId),
);

class _Members extends ConsumerWidget {
  const _Members({required this.currentId});

  final String? currentId;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final members = ref.watch(accountHoldersProvider);
    final me = ref.watch(currentUserProvider)?.id;
    if (members.hasError && !members.isLoading) {
      return AccountsLoadError(members.error!, onRetry: () => ref.invalidate(accountHoldersProvider));
    }
    return AsyncBody<List<AccountHolder>>(
      value: members,
      builder: (context, list) => AppListCard(
        children: [
          for (final member in list)
            AppListRow(
              key: ValueKey('holder-${member.id}'),
              leading: InitialsAvatar(name: member.name),
              title: member.id == me ? context.t('members.you', {'name': member.name}) : member.name,
              trailing: member.id == currentId ? const ChosenMark() : null,
              onTap: () => Navigator.of(context).pop(member),
            ),
        ],
      ),
    );
  }
}
