import 'dart:async';

import 'package:lucide_icons_flutter/lucide_icons.dart';

import '../../app/feature.dart';
import 'l10n/strings_ar.dart';
import 'l10n/strings_en.dart';
import 'presentation/asset_links.dart';
import 'presentation/asset_reminders_widget.dart';
import 'presentation/assets_screen.dart';
import 'presentation/log_form_screen.dart';

export 'domain/cost_center.dart' show CostCenter, CostCenterType;
export 'presentation/asset_screen.dart' show openAsset;
export 'presentation/asset_words.dart' show costCenterIcon;
export 'presentation/cost_center_picker.dart';
export 'presentation/cost_centers_providers.dart' show costCenterChangesProvider, costCenterProvider;

/// The car and other things that cost money to run (WP-205): the `cost_centers` entry of the navigation, the
/// `asset_reminders` widget and the quick action for fuel. An expense gets the one it is a cost of. Other features import
/// this file for [openAsset] and [pickCostCenter]. After a write of their own that changes one of them, its fuel or what is
/// to be remembered they call `ref.read(costCenterChangesProvider.notifier).reload()`, and every page follows.
final costCentersFeature = Feature(
  key: 'cost_centers',
  strings: const {'ar': costCentersAr, 'en': costCentersEn},
  screens: {'cost_centers': (_) => const AssetsScreen()},
  homeWidgets: {'asset_reminders': (_, _) => const AssetRemindersWidget()},
  quickActions: {
    'asset_log.create': QuickAction(
      icon: LucideIcons.fuel,
      labelKey: 'cost_centers.log.action',
      onSelected: (context, _) => unawaited(logSomewhere(context)),
    ),
  },
  onStart: addAssetLinks,
);
