import '../../app/feature.dart';
import 'l10n/strings_ar.dart';
import 'l10n/strings_en.dart';
import 'presentation/contacts_screen.dart';
import 'presentation/dues_screen.dart';

export 'domain/contact.dart' show Contact, ContactRole, ContactSummary;
export 'domain/due.dart' show DueDirection;
export 'presentation/contact_extras.dart' show contactExtrasProvider;
export 'presentation/contact_picker.dart';
export 'presentation/contact_screen.dart' show openContact;
export 'presentation/contacts_providers.dart' show ContactsChange, contactsChangesProvider;
export 'presentation/due_form_screen.dart' show addDue;
export 'presentation/due_screen.dart' show openDue;

/// Contacts and dues (WP-104): two entries of the navigation, each with its own permission. Other features import this
/// file for [pickContact], [openContact], [openDue] and [addDue]. After a write of their own that changes what is owed (a
/// payment) they call `ref.read(contactsChangesProvider.notifier).reload()`, and every list and balance follows. What
/// they add to the screen of a contact goes into [contactExtrasProvider].
final contactsFeature = Feature(
  key: 'contacts',
  screens: {'contacts': (_) => const ContactsScreen(), 'dues': (_) => const DuesScreen()},
  strings: const {'ar': contactsAr, 'en': contactsEn},
);
