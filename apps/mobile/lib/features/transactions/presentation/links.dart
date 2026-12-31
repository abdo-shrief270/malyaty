import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:lucide_icons_flutter/lucide_icons.dart';
import 'package:material_ui/material_ui.dart';

import '../../../app/app_strings.dart';
import '../../../core/session/session_providers.dart';
import '../../../core/widgets/widgets.dart';
import '../../accounts/accounts_feature.dart' show accountExtrasProvider;
import '../../contacts/contacts_feature.dart' show contactExtrasProvider;
import '../domain/transaction.dart';
import 'entry_form_screen.dart';
import 'transactions_screen.dart';

/// Puts the way to their transactions on the screens of an account and of a contact.
void addTransactionLinks(WidgetRef ref) {
  ref
      .read(accountExtrasProvider.notifier)
      .add((_, account) => _Links(account: (id: account.id, name: account.name), isArchived: account.isArchived));
  ref
      .read(contactExtrasProvider.notifier)
      .add((_, contact) => _Links(contact: (id: contact.id, name: contact.name), isArchived: contact.isArchived));
}

/// Opens the transactions of one [account] or one [contact], and the form with it chosen. Shows only what the
/// capabilities offer, and nothing new for what [isArchived].
class _Links extends ConsumerWidget {
  const _Links({this.account, this.contact, required this.isArchived});

  final Named? account;
  final Named? contact;
  final bool isArchived;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final has = ref.watch(capabilitiesProvider).value;
    final sees = (has?.can('transactions.view') ?? false) && has!.nav.any((entry) => entry.key == 'transactions');
    final adds =
        !isArchived &&
        (has?.can('transactions.create') ?? false) &&
        has!.quickActions.any((action) => action.startsWith('transaction.'));
    if (!sees && !adds) return const SizedBox.shrink();
    return Padding(
      padding: const EdgeInsetsDirectional.only(top: AppSpacing.section),
      child: Column(
        spacing: AppSpacing.sm,
        children: [
          if (sees)
            AppButton(
              key: const Key('to-transactions'),
              label: context.t('nav.transactions'),
              kind: AppButtonKind.secondary,
              icon: LucideIcons.arrowLeftRight,
              onPressed: () => openTransactions(context, TransactionQuery(account: account, contact: contact)),
            ),
          if (adds)
            AppButton(
              key: const Key('add-transaction'),
              label: context.t('transactions.add_one'),
              kind: AppButtonKind.secondary,
              icon: LucideIcons.plus,
              onPressed: () => addTransaction(context, accountId: account?.id, contact: contact),
            ),
        ],
      ),
    );
  }
}
