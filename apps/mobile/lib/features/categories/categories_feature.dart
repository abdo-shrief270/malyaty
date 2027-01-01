import 'package:lucide_icons_flutter/lucide_icons.dart';

import '../../app/feature.dart';
import 'l10n/strings_ar.dart';
import 'l10n/strings_en.dart';
import 'presentation/categories_screen.dart';

export 'domain/category.dart';
export 'domain/tag.dart';
export 'presentation/categories_providers.dart'
    show TagChange, categoriesLoaderProvider, categoriesProvider, tagChangesProvider;
export 'presentation/category_looks.dart' show CategoryIcon;
export 'presentation/category_picker.dart';
export 'presentation/tag_picker.dart';

/// Categories and tags (WP-103): one row on "More". The API names no `nav` entry for them. Other features import this
/// file for the pickers ([pickCategory], [pickTags]), [CategoryIcon] and the shared [categoriesProvider].
final categoriesFeature = Feature(
  key: 'categories',
  strings: const {'ar': categoriesAr, 'en': categoriesEn},
  settingsSections: [
    SettingsSection(
      key: 'categories',
      group: SettingsGroup.workspace,
      icon: LucideIcons.tags,
      labelKey: 'categories.title',
      permission: 'categories.view',
      order: 70,
      builder: (_) => const CategoriesScreen(),
    ),
  ],
);
