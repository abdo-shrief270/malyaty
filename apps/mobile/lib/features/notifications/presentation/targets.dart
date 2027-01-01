import 'package:material_ui/material_ui.dart';

import '../../../app/feature.dart';
import '../../accounts/accounts_feature.dart' show AccountScreen;
import '../../contacts/contacts_feature.dart' show openContact, openDue;
import '../../invoicing/invoicing_feature.dart' show openInvoice;
import '../../projects/projects_feature.dart' show openProject;
import '../../scheduled/scheduled_feature.dart' show openScheduledItem;
import '../../transactions/transactions_feature.dart' show OwnerGuard, openTransaction;

/// Opens what a notification is about. Null for a kind this version of the app does not know: then nothing happens. The
/// screens say for themselves when the member may not see the record, or it is gone.
///
/// `budget_month` is the plan of the month [id] and opens the screen that [features] have for the `budgets` entry of the
/// navigation: the budgets feature only has to register it. Until one does, the kind is one the app does not know: a
/// tap in the list marks it as read, and a tap on a push opens the list, which says it all.
Future<void> Function(BuildContext context)? targetOf(FeatureIndex features, String? kind, String? id) {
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
    'budget_month' => switch (features.screen('budgets')) {
      final screen? => (context) => Navigator.of(
        context,
      ).push(MaterialPageRoute<void>(builder: (context) => OwnerGuard(child: screen(context)))),
      null => null,
    },
    _ => null,
  };
}
