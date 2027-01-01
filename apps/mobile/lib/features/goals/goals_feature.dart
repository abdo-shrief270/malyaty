import 'dart:async';

import 'package:lucide_icons_flutter/lucide_icons.dart';

import '../../app/feature.dart';
import 'l10n/strings_ar.dart';
import 'l10n/strings_en.dart';
import 'presentation/contribution_form_screen.dart';
import 'presentation/goals_screen.dart';
import 'presentation/goals_widget.dart';

export 'domain/goal.dart';
export 'presentation/goal_screen.dart' show openGoal;
export 'presentation/goals_providers.dart' show GoalChanges, goalChangesProvider;
export 'presentation/goals_screen.dart' show openGoals;
export 'presentation/parts.dart' show monthName;

/// Goals (WP-206): the `goals` entry of the navigation, the `goals` widget and the quick action `goal.contribution`. Other
/// features import this file for [openGoals] and [openGoal]. After a write of their own that changes what was put aside
/// they call `ref.read(goalChangesProvider.notifier).reload()`, and every list follows.
final goalsFeature = Feature(
  key: 'goals',
  strings: const {'ar': goalsAr, 'en': goalsEn},
  screens: {'goals': (_) => const GoalsScreen()},
  homeWidgets: {'goals': (_, _) => const GoalsWidget()},
  quickActions: {
    'goal.contribution': QuickAction(
      icon: LucideIcons.target,
      labelKey: 'goals.put_aside',
      onSelected: (context, _) => unawaited(putAside(context)),
    ),
  },
);
