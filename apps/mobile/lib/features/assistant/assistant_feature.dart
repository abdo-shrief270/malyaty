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
    'archive': LucideIcons.archive,
    'arrow-down-left': LucideIcons.arrowDownLeft,
    'arrow-left-right': LucideIcons.arrowLeftRight,
    'arrow-up-right': LucideIcons.arrowUpRight,
    'bell': LucideIcons.bell,
    'calendar-clock': LucideIcons.calendarClock,
    'calendar-days': LucideIcons.calendarDays,
    'car': LucideIcons.car,
    'chart-pie': LucideIcons.chartPie,
    'coins': LucideIcons.coins,
    'credit-card': LucideIcons.creditCard,
    'droplet': LucideIcons.droplet,
    'flag': LucideIcons.flag,
    'flask-conical': LucideIcons.flaskConical,
    'fuel': LucideIcons.fuel,
    'gem': LucideIcons.gem,
    'gift': LucideIcons.gift,
    'hand-coins': LucideIcons.handCoins,
    'handshake': LucideIcons.handshake,
    'heart-handshake': LucideIcons.heartHandshake,
    'house': LucideIcons.house,
    'id-card': LucideIcons.idCard,
    'landmark': LucideIcons.landmark,
    'layout-grid': LucideIcons.layoutGrid,
    'mail': LucideIcons.mail,
    'mail-open': LucideIcons.mailOpen,
    'package': LucideIcons.package,
    'pencil': LucideIcons.pencil,
    'percent': LucideIcons.percent,
    'piggy-bank': LucideIcons.piggyBank,
    'plus': LucideIcons.plus,
    'receipt': LucideIcons.receipt,
    'scale': LucideIcons.scale,
    'send': LucideIcons.send,
    'skip-forward': LucideIcons.skipForward,
    'split': LucideIcons.split,
    'target': LucideIcons.target,
    'trash-2': LucideIcons.trash2,
    'trending-up': LucideIcons.trendingUp,
    'user-plus': LucideIcons.userPlus,
    'users-round': LucideIcons.usersRound,
    'wrench': LucideIcons.wrench,
    'x': LucideIcons.x,
  },
);
