import '../../app/feature.dart';
import 'l10n/strings_ar.dart';
import 'l10n/strings_en.dart';
import 'presentation/home_widgets.dart';
import 'presentation/reports_providers.dart' show monthSummaryKey, topCategoriesKey;
import 'presentation/reports_screen.dart';

export 'domain/report_query.dart' show ReportView;
export 'presentation/columns.dart' show ColumnMark, ColumnsPicture, ShareBar;
export 'presentation/reports_screen.dart' show openReports;

/// Reports (WP-107): the `reports` entry of the navigation and the widgets `month_summary` and `top_categories` of the
/// home screen. The numbers load again by themselves after every write that can change them. Other features import this
/// file for [openReports], and for [ColumnsPicture] and [ShareBar] to draw amounts over time and shares.
final reportsFeature = Feature(
  key: 'reports',
  strings: const {'ar': reportsAr, 'en': reportsEn},
  screens: {'reports': (_) => const ReportsScreen()},
  homeWidgets: {
    monthSummaryKey: (_, _) => const MonthSummaryCard(),
    topCategoriesKey: (_, _) => const TopCategoriesCard(),
  },
);
