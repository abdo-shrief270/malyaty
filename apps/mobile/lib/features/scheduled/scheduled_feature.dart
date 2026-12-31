import '../../app/feature.dart';
import 'l10n/strings_ar.dart';
import 'l10n/strings_en.dart';
import 'presentation/scheduled_screen.dart';
import 'presentation/upcoming.dart';

export 'presentation/scheduled_item_screen.dart' show openScheduledItem;
export 'presentation/scheduled_providers.dart' show scheduledChangesProvider;
export 'presentation/scheduled_screen.dart' show openScheduled;

/// What repeats (WP-201): salary, rent, bills and subscriptions, with the days that wait for an answer, and what is coming
/// up on the home page. Other features import this file for [openScheduled] and [openScheduledItem]. After a write of
/// their own that changes what is planned they call `ref.read(scheduledChangesProvider.notifier).reload()`.
final scheduledFeature = Feature(
  key: 'scheduled',
  screens: {'scheduled': (_) => const ScheduledScreen()},
  homeWidgets: {upcomingKey: (_, _) => const UpcomingDays()},
  strings: const {'ar': scheduledAr, 'en': scheduledEn},
);
