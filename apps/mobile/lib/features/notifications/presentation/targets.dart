import 'package:material_ui/material_ui.dart';

import '../../accounts/accounts_feature.dart' show AccountScreen;
import '../../contacts/contacts_feature.dart' show openContact, openDue;
import '../../invoicing/invoicing_feature.dart' show openInvoice;
import '../../projects/projects_feature.dart' show openProject;
import '../../scheduled/scheduled_feature.dart' show openScheduledItem;
import '../../transactions/transactions_feature.dart' show OwnerGuard, openTransaction;

/// Opens what a notification is about. Null for a kind this version of the app does not know: then nothing happens. The
/// screens say for themselves when the member may not see the record, or it is gone.
Future<void> Function(BuildContext context)? targetOf(String? kind, String? id) {
  if (id == null || id.isEmpty) return null;
  return switch (kind) {
    'scheduled_item' => (context) => openScheduledItem(context, id),
    'due' => (context) => openDue(context, id),
    'invoice' => (context) => openInvoice(context, id),
    'transaction' => (context) => openTransaction(context, id),
    'account' => (context) => Navigator.of(context).push(
      MaterialPageRoute<void>(
        builder: (_) => OwnerGuard(child: AccountScreen(id: id)),
      ),
    ),
    'contact' => (context) => openContact(context, id),
    'project' => (context) => openProject(context, id),
    _ => null,
  };
}
