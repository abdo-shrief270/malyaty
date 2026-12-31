import 'package:material_ui/material_ui.dart';

/// The design tokens of docs/06-design-system.md, in one file. Feature code uses these and never a raw hex value,
/// font size or radius.

/// Colours by role (design system §2). Light theme only; a dark theme would map the same names.
abstract final class AppColors {
  static const ground = Color(0xFFFFFFFF);
  static const surface = Color(0xFFF2F5FA);
  static const line = Color(0xFFE2E7F0);
  static const ink = Color(0xFF0F1B2D);
  static const muted = Color(0xFF525E76);
  static const primary = Color(0xFF1D55E8);
  static const primaryStrong = Color(0xFF1642B8);
  static const primarySoft = Color(0xFFE4ECFF);
  static const positive = Color(0xFF0B6B45);
  static const attention = Color(0xFF8A4B00);
  static const danger = Color(0xFFB3261E);

  /// Text and icons on [primary].
  static const onPrimary = Color(0xFFFFFFFF);
}

/// Corner radii (design system §4).
abstract final class AppRadius {
  static const double card = 22;
  static const double tile = 18;

  /// Fields, segments and other choices that hold text. Buttons are [pill].
  static const double field = 14;
  static const double nav = 12;
  static const double pill = 999;
}

/// Spacing and touch sizes (design system §4). The unit is 4; everything else is a multiple of it.
abstract final class AppSpacing {
  static const double unit = 4;
  static const double xs = 4;
  static const double sm = 8;
  static const double md = 12;
  static const double lg = 16;
  static const double xl = 24;

  /// Left and right edge of a page.
  static const double gutter = 20;

  /// Between two sections of a page.
  static const double section = 18;
  static const double cardPadding = 20;
  static const double touch = 44;
  static const double touchPrimary = 48;

  /// How high a chip looks; it answers in [touch] (`TouchArea`).
  static const double chip = 34;

  /// How large a round icon button looks; Material gives it 48 to the touch.
  static const double iconButton = 40;
  static const double rowMinHeight = 68;

  /// The circle of a home action, and the whole of it with the word.
  static const double actionCircle = 48;
  static const double actionTileMinHeight = 76;
  static const double icon = 24;
}

/// The type scale (design system §3). One family, Cairo, for Arabic and Latin.
abstract final class AppText {
  static const fontFamily = 'Cairo';
  static const _tabular = [FontFeature.tabularFigures()];

  static const heroFigure = TextStyle(
    fontFamily: fontFamily,
    fontSize: 62,
    fontWeight: FontWeight.w800,
    height: 1.15,
    letterSpacing: -1,
    color: AppColors.ink,
    fontFeatures: _tabular,
  );
  static const heroLabel = TextStyle(
    fontFamily: fontFamily,
    fontSize: 17,
    fontWeight: FontWeight.w500,
    height: 1.5,
    color: AppColors.muted,
  );
  static const pageTitle = TextStyle(
    fontFamily: fontFamily,
    fontSize: 26,
    fontWeight: FontWeight.w800,
    height: 1.5,
    color: AppColors.ink,
  );
  static const workspaceName = TextStyle(
    fontFamily: fontFamily,
    fontSize: 21,
    fontWeight: FontWeight.w700,
    height: 1.5,
    color: AppColors.ink,
  );
  static const sectionTitle = TextStyle(
    fontFamily: fontFamily,
    fontSize: 18,
    fontWeight: FontWeight.w700,
    height: 1.5,
    color: AppColors.ink,
  );
  static const statFigure = TextStyle(
    fontFamily: fontFamily,
    fontSize: 20,
    fontWeight: FontWeight.w700,
    height: 1.5,
    color: AppColors.ink,
    fontFeatures: _tabular,
  );
  static const rowTitle = TextStyle(
    fontFamily: fontFamily,
    fontSize: 16.5,
    fontWeight: FontWeight.w600,
    height: 1.5,
    color: AppColors.ink,
  );
  static const rowAmount = TextStyle(
    fontFamily: fontFamily,
    fontSize: 17.5,
    fontWeight: FontWeight.w700,
    height: 1.5,
    color: AppColors.ink,
    fontFeatures: _tabular,
  );
  static const body = TextStyle(
    fontFamily: fontFamily,
    fontSize: 15.5,
    fontWeight: FontWeight.w400,
    height: 1.5,
    color: AppColors.ink,
  );
  static const button = TextStyle(fontFamily: fontFamily, fontSize: 14.5, fontWeight: FontWeight.w600, height: 1.5);
  static const caption = TextStyle(
    fontFamily: fontFamily,
    fontSize: 13.5,
    fontWeight: FontWeight.w400,
    height: 1.5,
    color: AppColors.muted,
  );

  /// A status word ("late", "invited"): caption size, weight 600, in `attention`, `positive` or `danger`.
  static const status = TextStyle(fontFamily: fontFamily, fontSize: 13.5, fontWeight: FontWeight.w600, height: 1.5);
  static const navLabel = TextStyle(
    fontFamily: fontFamily,
    fontSize: 12,
    fontWeight: FontWeight.w600,
    height: 1.5,
    color: AppColors.muted,
  );
  static const navLabelActive = TextStyle(
    fontFamily: fontFamily,
    fontSize: 12,
    fontWeight: FontWeight.w700,
    height: 1.5,
    color: AppColors.primary,
  );
}

/// The Material theme built from the tokens: calm surface, one blue, no shadows, no gradients.
ThemeData buildAppTheme() {
  const scheme = ColorScheme(
    brightness: Brightness.light,
    primary: AppColors.primary,
    onPrimary: AppColors.onPrimary,
    primaryContainer: AppColors.primarySoft,
    onPrimaryContainer: AppColors.primaryStrong,
    secondary: AppColors.primaryStrong,
    onSecondary: AppColors.onPrimary,
    secondaryContainer: AppColors.primarySoft,
    onSecondaryContainer: AppColors.primaryStrong,
    error: AppColors.danger,
    onError: AppColors.onPrimary,
    surface: AppColors.ground,
    onSurface: AppColors.ink,
    onSurfaceVariant: AppColors.muted,
    surfaceContainerHighest: AppColors.surface,
    outline: AppColors.line,
    outlineVariant: AppColors.line,
  );
  const buttonPadding = EdgeInsetsDirectional.symmetric(horizontal: 18, vertical: 8);
  OutlineInputBorder fieldBorder(Color color, [double width = 1]) => OutlineInputBorder(
    borderRadius: BorderRadius.circular(AppRadius.field),
    borderSide: BorderSide(color: color, width: width),
  );

  return ThemeData(
    useMaterial3: true,
    colorScheme: scheme,
    fontFamily: AppText.fontFamily,
    scaffoldBackgroundColor: AppColors.ground,
    canvasColor: AppColors.ground,
    dividerColor: AppColors.line,
    splashFactory: InkRipple.splashFactory,
    textTheme: const TextTheme(
      displayLarge: AppText.heroFigure,
      headlineMedium: AppText.pageTitle,
      titleLarge: AppText.workspaceName,
      titleMedium: AppText.sectionTitle,
      titleSmall: AppText.rowTitle,
      bodyLarge: AppText.body,
      bodyMedium: AppText.body,
      bodySmall: AppText.caption,
      labelLarge: AppText.button,
      labelMedium: AppText.caption,
      labelSmall: AppText.navLabel,
    ),
    appBarTheme: const AppBarTheme(
      backgroundColor: AppColors.ground,
      foregroundColor: AppColors.ink,
      surfaceTintColor: Colors.transparent,
      elevation: 0,
      scrolledUnderElevation: 0,
      centerTitle: false,
      titleTextStyle: AppText.sectionTitle,
    ),
    dividerTheme: const DividerThemeData(color: AppColors.line, thickness: 1, space: 1),
    iconTheme: const IconThemeData(color: AppColors.ink, size: AppSpacing.icon),
    inputDecorationTheme: InputDecorationTheme(
      filled: true,
      fillColor: AppColors.surface,
      contentPadding: const EdgeInsetsDirectional.symmetric(horizontal: 16, vertical: 14),
      labelStyle: AppText.body.copyWith(color: AppColors.muted),
      hintStyle: AppText.body.copyWith(color: AppColors.muted),
      errorStyle: AppText.caption.copyWith(color: AppColors.danger),
      errorMaxLines: 3,
      border: fieldBorder(Colors.transparent),
      enabledBorder: fieldBorder(Colors.transparent),
      focusedBorder: fieldBorder(AppColors.primary, 2),
      errorBorder: fieldBorder(AppColors.danger),
      focusedErrorBorder: fieldBorder(AppColors.danger, 2),
    ),
    filledButtonTheme: FilledButtonThemeData(
      style: FilledButton.styleFrom(
        backgroundColor: AppColors.primary,
        foregroundColor: AppColors.onPrimary,
        minimumSize: const Size(64, AppSpacing.touch),
        padding: buttonPadding,
        textStyle: AppText.button,
        shape: const StadiumBorder(),
        elevation: 0,
      ),
    ),
    outlinedButtonTheme: OutlinedButtonThemeData(
      style: OutlinedButton.styleFrom(
        // Without an outline: `surface` on the page, and `ground` on a card (`OnSurface`).
        backgroundColor: AppColors.surface,
        disabledBackgroundColor: AppColors.surface,
        foregroundColor: AppColors.ink,
        minimumSize: const Size(64, AppSpacing.touch),
        padding: buttonPadding,
        textStyle: AppText.button,
        side: BorderSide.none,
        shape: const StadiumBorder(),
      ),
    ),
    textButtonTheme: TextButtonThemeData(
      style: TextButton.styleFrom(
        foregroundColor: AppColors.primary,
        minimumSize: const Size(AppSpacing.touch, AppSpacing.touch),
        textStyle: AppText.button,
        shape: const StadiumBorder(),
      ),
    ),
    switchTheme: SwitchThemeData(
      thumbColor: WidgetStateProperty.all(AppColors.ground),
      trackColor: WidgetStateProperty.resolveWith(
        (states) => states.contains(WidgetState.selected) ? AppColors.primary : AppColors.muted,
      ),
      trackOutlineColor: WidgetStateProperty.all(Colors.transparent),
    ),
    checkboxTheme: CheckboxThemeData(
      fillColor: WidgetStateProperty.resolveWith(
        (states) => states.contains(WidgetState.selected) ? AppColors.primary : AppColors.ground,
      ),
      side: const BorderSide(color: AppColors.muted, width: 1.5),
    ),
    bottomSheetTheme: const BottomSheetThemeData(
      backgroundColor: AppColors.ground,
      surfaceTintColor: Colors.transparent,
      elevation: 0,
      showDragHandle: true,
      shape: RoundedRectangleBorder(borderRadius: BorderRadius.vertical(top: Radius.circular(AppRadius.card))),
    ),
    dialogTheme: DialogThemeData(
      backgroundColor: AppColors.ground,
      surfaceTintColor: Colors.transparent,
      elevation: 0,
      titleTextStyle: AppText.sectionTitle,
      contentTextStyle: AppText.body,
      shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(AppRadius.card)),
    ),
    snackBarTheme: SnackBarThemeData(
      backgroundColor: AppColors.ink,
      contentTextStyle: AppText.body.copyWith(color: AppColors.onPrimary),
      behavior: SnackBarBehavior.floating,
      elevation: 0,
      shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(AppRadius.field)),
    ),
    progressIndicatorTheme: const ProgressIndicatorThemeData(
      color: AppColors.primary,
      linearTrackColor: AppColors.line,
    ),
  );
}
