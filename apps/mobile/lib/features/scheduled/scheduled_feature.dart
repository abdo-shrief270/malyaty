import '../../app/feature.dart';
import 'l10n/strings_ar.dart';
import 'l10n/strings_en.dart';
import 'presentation/scheduled_screen.dart';
import 'presentation/upcoming.dart';

export 'domain/scheduled_item.dart' show ItemPlan, ScheduledItem, ScheduledStatus, typedPercent;
export 'presentation/parts.dart' show PartLabel, canAddScheduledProvider;
export 'presentation/plan_fields.dart' show PercentField;
export 'presentation/plan_parts.dart' show HiddenAmount, NumberField, progressWords;
export 'presentation/scheduled_form_screen.dart' show CardPlan, addCardInstalments, addScheduled;
export 'presentation/scheduled_item_screen.dart' show openScheduledItem;
export 'presentation/scheduled_providers.dart'
    show cardInstalmentsLoaderProvider, cardInstalmentsProvider, scheduledChangesProvider;
export 'presentation/scheduled_screen.dart' show openScheduled;
export 'presentation/upcoming.dart' show UpcomingDoor, upcomingDoorProvider;

/// What repeats (WP-201): salary, rent, bills and subscriptions, and what is paid in parts (WP-301): loans, instalments and
/// gam'eyas. With the days that wait for an answer, and what is coming up on the home page. Other features import this
/// file for [openScheduled] and [openScheduledItem], and for the instalments of a card for [cardInstalmentsProvider] and
/// [addCardInstalments]. After a write of their own that changes what is planned they call
/// `ref.read(scheduledChangesProvider.notifier).reload()`.
/// Whoever has a page with more of what is coming hands it in with [upcomingDoorProvider].
final scheduledFeature = Feature(
  key: 'scheduled',
  screens: {'scheduled': (_) => const ScheduledScreen()},
  homeWidgets: {upcomingKey: (_, _) => const UpcomingDays()},
  strings: const {'ar': scheduledAr, 'en': scheduledEn},
);
