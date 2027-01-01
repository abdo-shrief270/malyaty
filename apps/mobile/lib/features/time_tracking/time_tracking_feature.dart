import 'package:lucide_icons_flutter/lucide_icons.dart';

import '../../app/feature.dart';
import 'l10n/strings_ar.dart';
import 'l10n/strings_en.dart';
import 'presentation/project_time.dart';
import 'presentation/time_form_screen.dart';
import 'presentation/time_screen.dart';
import 'presentation/time_week.dart';

export 'data/time_api.dart';
export 'domain/time_entry.dart';
export 'presentation/time_form_screen.dart' show addTime;
export 'presentation/time_providers.dart' show TimeChanges, timeChangesProvider;
export 'presentation/time_screen.dart' show openTime;

/// Time worked on projects (WP-204): the `time` entry of the navigation, the quick action `time.create` and the
/// `time_week` widget. The screen of a project gets its time and the button that adds some. Other features import this
/// file for [TimeEntry] and [timeApiProvider]. After a write of their own that puts time on an invoice or takes it off
/// they call `ref.read(timeChangesProvider.notifier).reload()`.
final timeTrackingFeature = Feature(
  key: 'time_tracking',
  strings: const {'ar': timeAr, 'en': timeEn},
  screens: {'time': (_) => const TimeScreen()},
  homeWidgets: {'time_week': (_, _) => const TimeWeekTile()},
  quickActions: {
    'time.create': QuickAction(
      icon: LucideIcons.clock,
      labelKey: 'time.quick',
      onSelected: (context, _) => addTime(context),
    ),
  },
  onStart: addTimeToProjects,
);
