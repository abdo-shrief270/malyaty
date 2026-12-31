import 'dart:async';

import 'package:lucide_icons_flutter/lucide_icons.dart';

import '../../app/feature.dart';
import 'l10n/strings_ar.dart';
import 'l10n/strings_en.dart';
import 'presentation/invoice_form_screen.dart';
import 'presentation/invoices_screen.dart';
import 'presentation/project_invoices.dart';
import 'presentation/settings_screen.dart';
import 'presentation/unpaid_invoices.dart';

export 'domain/invoice.dart' show InvoiceShow;
export 'presentation/invoice_screen.dart' show openInvoice;
export 'presentation/invoices_screen.dart' show openInvoices;
export 'presentation/invoicing_providers.dart' show InvoicesChanges, invoicesChangesProvider;

/// Invoices (WP-204): the `invoices` entry of the navigation, the `invoices_unpaid` widget, the quick action
/// `invoice.create` and the settings row "Invoice details". Projects and dues get their way to invoices on start. Other
/// features import this file for [openInvoices] and [openInvoice]. After a write of their own that changes what an
/// invoice shows they call `ref.read(invoicesChangesProvider.notifier).reload()`.
final invoicingFeature = Feature(
  key: 'invoicing',
  screens: {'invoices': (_) => const InvoicesScreen()},
  homeWidgets: {'invoices_unpaid': (_, _) => const UnpaidInvoices()},
  quickActions: {
    'invoice.create': QuickAction(
      icon: LucideIcons.fileText,
      labelKey: 'invoices.quick',
      onSelected: (context, _) => unawaited(writeInvoice(context)),
    ),
  },
  settingsSections: [
    SettingsSection(
      key: 'invoices',
      group: SettingsGroup.workspace,
      icon: LucideIcons.fileText,
      labelKey: 'invoices.details.title',
      builder: (_) => const InvoiceDetailsScreen(),
      permission: 'invoicing.view',
      order: 90,
    ),
  ],
  strings: const {'ar': invoicingAr, 'en': invoicingEn},
  onStart: addInvoiceLinks,
);
