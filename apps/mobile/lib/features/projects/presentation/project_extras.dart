import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart' show BuildContext, Widget;

import '../../../core/session/session_providers.dart';
import '../domain/project.dart';

/// What another feature adds to the screen of one project. It decides itself when it shows anything, and brings the gap
/// above it.
typedef ProjectExtra = Widget Function(BuildContext context, Project project);

/// The parts other features add to the screen of one project, in the order they came. They know this feature and this one
/// does not know them, so none is imported here: each hands in its part once, from the `onStart` of its `Feature`.
class ProjectExtras extends Notifier<List<ProjectExtra>> {
  @override
  List<ProjectExtra> build() => const [];

  void add(ProjectExtra extra) => state = [...state, extra];
}

/// Parts of the page, between the stages and what was spent.
final projectExtrasProvider = NotifierProvider<ProjectExtras, List<ProjectExtra>>(ProjectExtras.new);

/// Something other features do, which this one and time only offer. Null until it is handed in from an `onStart`.
class HandedIn<T extends Function> extends Notifier<T?> {
  @override
  T? build() => null;

  void handIn(T action) => state = action;
}

/// Opens a new invoice for [project]: for the stages [milestoneIds], and with all its time that is on no invoice yet when
/// [withTime]. With neither the person chooses there.
typedef BillWork = void Function(
  BuildContext context, {
  required Project project,
  List<String> milestoneIds,
  bool withTime,
});

/// What invoicing hands in. Screens ask [mayBillWorkProvider].
final billWorkProvider = NotifierProvider<HandedIn<BillWork>, BillWork?>(HandedIn.new);

/// [billWorkProvider] for whoever may make invoices, where the workspace has them. Null hides every "Invoice" button.
final mayBillWorkProvider = Provider<BillWork?>((ref) {
  final has = ref.watch(capabilitiesProvider).value;
  final isOffered =
      has != null &&
      has.can('invoicing.create') &&
      (has.nav.any((entry) => entry.key == 'invoices') || has.quickActions.contains('invoice.create'));
  return isOffered ? ref.watch(billWorkProvider) : null;
});

/// Opens the screen of one invoice.
typedef OpenInvoice = void Function(BuildContext context, String invoiceId);

/// What invoicing hands in for the invoice a stage or an hour is on. Until then its number is only text.
final openInvoiceProvider = NotifierProvider<HandedIn<OpenInvoice>, OpenInvoice?>(HandedIn.new);

/// [openInvoiceProvider] for whoever may see invoices.
final maySeeInvoiceProvider = Provider<OpenInvoice?>(
  (ref) => ref.watch(canProvider('invoicing.view')) ? ref.watch(openInvoiceProvider) : null,
);
