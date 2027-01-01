import 'package:lucide_icons_flutter/lucide_icons.dart';

import '../../app/feature.dart';
import 'domain/due.dart';
import 'l10n/strings_ar.dart';
import 'l10n/strings_en.dart';
import 'presentation/contacts_screen.dart';
import 'presentation/dues_screen.dart';
import 'presentation/open_dues_tile.dart';

export 'domain/contact.dart' show Contact, ContactRole, ContactSummary;
export 'domain/due.dart' show Due, DueDirection, DueKind, DuePayment, DueStatus, DueTotals;
export 'presentation/contact_extras.dart' show contactExtrasProvider;
export 'presentation/contact_picker.dart';
export 'presentation/contact_screen.dart' show openContact;
export 'presentation/contacts_providers.dart' show ContactsChange, contactsChangesProvider, isAloneProvider;
export 'presentation/due_form_screen.dart' show addDue, changeDue;
export 'presentation/due_origins.dart' show DueOrigin, dueOriginsProvider;
export 'presentation/due_screen.dart' show openDue;
export 'presentation/parts.dart' show DueFigure, dueSentence, dueStatus;
export 'presentation/payments_section.dart' show PaymentsSection, removeDuePayment;
export 'presentation/settle_screen.dart' show PrivatePaymentNotice, settleDue;

/// Contacts and dues (WP-104): two entries of the navigation, each with its own permission, and on the home page what is
/// owed each way and the quick action for a new amount. Other features import this
/// file for [pickContact], [openContact], [openDue] and [addDue]. After a write of their own that changes what is owed (a
/// payment) they call `ref.read(contactsChangesProvider.notifier).reload()`, and every list and balance follows. What
/// they add to the screen of a contact goes into [contactExtrasProvider], and the way from a due to the record of theirs
/// that made it into [dueOriginsProvider].
final contactsFeature = Feature(
  key: 'contacts',
  screens: {'contacts': (_) => const ContactsScreen(), 'dues': (_) => const DuesScreen()},
  homeWidgets: {
    'dues_receivable': (_, _) => const OpenDuesTile(DueDirection.receivable),
    'dues_payable': (_, _) => const OpenDuesTile(DueDirection.payable),
  },
  quickActions: const {
    'dues.receivable': QuickAction(
      icon: LucideIcons.handCoins,
      labelKey: 'dues.quick_receivable',
      onSelected: addOwedToYou,
    ),
  },
  strings: const {'ar': contactsAr, 'en': contactsEn},
);
