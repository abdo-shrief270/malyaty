import 'dart:async';

import 'package:lucide_icons_flutter/lucide_icons.dart';

import '../../app/feature.dart';
import '../scheduled/scheduled_feature.dart' show upcomingDoorProvider;
import 'l10n/strings_ar.dart';
import 'l10n/strings_en.dart';
import 'presentation/calendar_screen.dart';

export 'presentation/calendar_screen.dart' show openCalendar;

/// The days money comes and goes (WP-303): the `calendar` entry of the navigation, and the addresses that the calendar on a
/// phone reads what is planned from. It follows every write on what it shows by itself, also while the module `forecast` is
/// off. Other features import this file for [openCalendar]. "Coming up" on the home page leads here.
final calendarFeature = Feature(
  key: 'calendar',
  strings: const {'ar': calendarAr, 'en': calendarEn},
  screens: {'calendar': (_) => const CalendarScreen()},
  icons: const {'calendar-days': LucideIcons.calendarDays},
  onStart: (ref) => ref.read(upcomingDoorProvider.notifier).use((
    navKey: 'calendar',
    labelKey: 'calendar.title',
    open: (context) => unawaited(openCalendar(context)),
  )),
);
