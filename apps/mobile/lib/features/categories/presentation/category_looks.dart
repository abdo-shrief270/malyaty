import 'package:lucide_icons_flutter/lucide_icons.dart';
import 'package:material_ui/material_ui.dart';

import '../../../core/widgets/widgets.dart';
import '../domain/category.dart';

/// The icons a category can have here, by the Lucide name the API stores, in the order the icon choice shows them. All
/// the names the default and system categories use are in it (apps/api/app/Modules/Categories/Support). Each has a label in
/// the strings, `categories.icon.<name>`.
///
/// Written out on purpose: a lookup by name over the whole set would put every Lucide icon into the app.
const Map<String, IconData> categoryIcons = {
  'utensils': LucideIcons.utensils,
  'shopping-cart': LucideIcons.shoppingCart,
  'coffee': LucideIcons.coffee,
  'cake': LucideIcons.cake,
  'house': LucideIcons.house,
  'key': LucideIcons.key,
  'wrench': LucideIcons.wrench,
  'hammer': LucideIcons.hammer,
  'hand-helping': LucideIcons.handHelping,
  'sofa': LucideIcons.sofa,
  'bed-double': LucideIcons.bedDouble,
  'washing-machine': LucideIcons.washingMachine,
  'receipt': LucideIcons.receipt,
  'zap': LucideIcons.zap,
  'droplet': LucideIcons.droplet,
  'flame': LucideIcons.flame,
  'wifi': LucideIcons.wifi,
  'phone': LucideIcons.phone,
  'smartphone': LucideIcons.smartphone,
  'car': LucideIcons.car,
  'bus': LucideIcons.bus,
  'train-front': LucideIcons.trainFront,
  'bike': LucideIcons.bike,
  'map-pin': LucideIcons.mapPin,
  'fuel': LucideIcons.fuel,
  'parking-meter': LucideIcons.parkingMeter,
  'shield-check': LucideIcons.shieldCheck,
  'umbrella': LucideIcons.umbrella,
  'heart-pulse': LucideIcons.heartPulse,
  'stethoscope': LucideIcons.stethoscope,
  'pill': LucideIcons.pill,
  'graduation-cap': LucideIcons.graduationCap,
  'school': LucideIcons.school,
  'book-open': LucideIcons.bookOpen,
  'laptop': LucideIcons.laptop,
  'monitor': LucideIcons.monitor,
  'app-window': LucideIcons.appWindow,
  'users': LucideIcons.users,
  'user-plus': LucideIcons.userPlus,
  'baby': LucideIcons.baby,
  'heart-handshake': LucideIcons.heartHandshake,
  'handshake': LucideIcons.handshake,
  'shopping-bag': LucideIcons.shoppingBag,
  'shirt': LucideIcons.shirt,
  'glasses': LucideIcons.glasses,
  'watch': LucideIcons.watch,
  'scissors': LucideIcons.scissors,
  'cigarette': LucideIcons.cigarette,
  'ticket': LucideIcons.ticket,
  'party-popper': LucideIcons.partyPopper,
  'plane': LucideIcons.plane,
  'tv': LucideIcons.tv,
  'music': LucideIcons.music,
  'gamepad-2': LucideIcons.gamepad2,
  'camera': LucideIcons.camera,
  'dumbbell': LucideIcons.dumbbell,
  'paw-print': LucideIcons.pawPrint,
  'flower-2': LucideIcons.flower2,
  'sprout': LucideIcons.sprout,
  'gift': LucideIcons.gift,
  'moon': LucideIcons.moon,
  'star': LucideIcons.star,
  'sparkles': LucideIcons.sparkles,
  'heart': LucideIcons.heart,
  'hand-heart': LucideIcons.handHeart,
  'hand-coins': LucideIcons.handCoins,
  'coins': LucideIcons.coins,
  'banknote': LucideIcons.banknote,
  'wallet': LucideIcons.wallet,
  'credit-card': LucideIcons.creditCard,
  'landmark': LucideIcons.landmark,
  'piggy-bank': LucideIcons.piggyBank,
  'gem': LucideIcons.gem,
  'percent': LucideIcons.percent,
  'trending-up': LucideIcons.trendingUp,
  'arrow-left-right': LucideIcons.arrowLeftRight,
  'undo-2': LucideIcons.undo2,
  'calculator': LucideIcons.calculator,
  'scale': LucideIcons.scale,
  'calendar-clock': LucideIcons.calendarClock,
  'clock': LucideIcons.clock,
  'alarm-clock': LucideIcons.alarmClock,
  'file-text': LucideIcons.fileText,
  'file-badge': LucideIcons.fileBadge,
  'paperclip': LucideIcons.paperclip,
  'printer': LucideIcons.printer,
  'briefcase': LucideIcons.briefcase,
  'building': LucideIcons.building,
  'store': LucideIcons.store,
  'boxes': LucideIcons.boxes,
  'package': LucideIcons.package,
  'truck': LucideIcons.truck,
  'megaphone': LucideIcons.megaphone,
  'globe': LucideIcons.globe,
  'ellipsis': LucideIcons.ellipsis,
};

/// The colours a category can have here: the ones of the default categories. They are the user's data, not tokens of
/// the design. Each has a label in the strings, `categories.color.<name>`.
const Map<String, String> categoryColors = {
  'blue': '#1D55E8',
  'cyan': '#0E7490',
  'teal': '#0F766E',
  'green': '#0B6B45',
  'amber': '#A16207',
  'brown': '#8A4B00',
  'orange': '#C2410C',
  'red': '#B3261E',
  'pink': '#BE185D',
  'purple': '#7C3AED',
  'indigo': '#4338CA',
  'grey': '#525E76',
};

/// `#RRGGBB` from the API, or null when there is none or it cannot be read.
Color? parseCategoryColor(String? hex) {
  if (hex == null || !RegExp(r'^#[0-9A-Fa-f]{6}$').hasMatch(hex)) return null;
  return Color(0xFF000000 | int.parse(hex.substring(1), radix: 16));
}

/// The icon of a category, tinted in its colour, on a round `ground`. A name the app does not know, or none, shows a
/// neutral shape. It says nothing to a screen reader: the name always stands beside it.
class CategoryIcon extends StatelessWidget {
  const CategoryIcon({super.key, required this.icon, required this.color, this.size = 40, this.faded = false});

  CategoryIcon.of(Category category, {super.key, this.size = 40})
    : icon = category.icon,
      color = category.color,
      faded = category.isArchived;

  final String? icon;
  final String? color;
  final double size;

  /// In `muted`, whatever the colour is: archived.
  final bool faded;

  @override
  Widget build(BuildContext context) {
    final tint = faded ? AppColors.muted : parseCategoryColor(color) ?? AppColors.muted;
    return ExcludeSemantics(
      child: Container(
        width: size,
        height: size,
        alignment: Alignment.center,
        decoration: const BoxDecoration(color: AppColors.ground, shape: BoxShape.circle),
        child: Icon(categoryIcons[icon] ?? LucideIcons.shapes, size: size * 0.55, color: tint),
      ),
    );
  }
}
