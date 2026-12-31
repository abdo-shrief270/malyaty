import 'package:lucide_icons_flutter/lucide_icons.dart';

import '../../app/feature.dart';
import 'l10n/strings_ar.dart';
import 'l10n/strings_en.dart';
import 'presentation/assistant_screen.dart';
import 'presentation/home_widgets.dart';

export 'presentation/assistant_screen.dart' show openAssistant;
export 'presentation/chat.dart' show Outgoing;

/// Claude in the app (WP-505, docs/01-architecture.md section 15): the `assistant` entry of the navigation with the chat,
/// and on the home screen a box to write to it and its look at the month. The API names them only while Claude can be used
/// here. What Claude prepares is saved for a tap on its card alone, by the API; `recordsChangedProvider` then has the other
/// features load again.
final assistantFeature = Feature(
  key: 'assistant',
  strings: const {'ar': assistantAr, 'en': assistantEn},
  screens: {'assistant': (_) => const AssistantScreen()},
  homeWidgets: {'ask_assistant': (_, _) => const AskAssistant(), 'month_insight': (_, _) => const MonthInsight()},
  // Those of the navigation and of the cards.
  icons: const {
    'message-circle': LucideIcons.messageCircle,
    'arrow-up-right': LucideIcons.arrowUpRight,
    'arrow-down-left': LucideIcons.arrowDownLeft,
    'arrow-left-right': LucideIcons.arrowLeftRight,
    'flag': LucideIcons.flag,
    'layout-grid': LucideIcons.layoutGrid,
    'mail': LucideIcons.mail,
    'pencil': LucideIcons.pencil,
    'plus': LucideIcons.plus,
    'scale': LucideIcons.scale,
    'send': LucideIcons.send,
    'skip-forward': LucideIcons.skipForward,
    'trash-2': LucideIcons.trash2,
    'user-plus': LucideIcons.userPlus,
    'x': LucideIcons.x,
  },
);
