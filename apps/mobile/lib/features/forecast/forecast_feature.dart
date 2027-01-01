import '../../app/feature.dart';
import 'l10n/strings_ar.dart';
import 'l10n/strings_en.dart';
import 'presentation/ahead_screen.dart';
import 'presentation/chart_widget.dart';
import 'presentation/safe_widget.dart';

export 'domain/days.dart';
export 'domain/forecast.dart' show Movement;
export 'presentation/ahead_screen.dart' show openAhead;
export 'presentation/forecast_providers.dart' show KeptLoader, canSeeAheadProvider, followMoney;
export 'presentation/movements.dart' show CardDoor, MovementRow, cardDoorProvider;
export 'presentation/words.dart' show AheadWords;

/// What can be spent, and what is ahead (WP-302): the hero of the home page with its tile, the widget `forecast_chart` and
/// the `forecast` entry of the navigation. What is tried ("What if?", the module `planning`) is a part of that page. It
/// follows every write on transactions, what repeats, dues, goals and accounts by itself. Other features import this file
/// for [openAhead]. The cards hand in their page with [cardDoorProvider] from their `Feature.onStart`, and the calendar
/// shows its entries with [MovementRow].
final forecastFeature = Feature(
  key: 'forecast',
  strings: const {'ar': forecastAr, 'en': forecastEn},
  screens: {'forecast': (_) => const AheadScreen()},
  hero: 'safe_to_spend',
  homeWidgets: {
    'safe_to_spend': (_, _) => const SafeToSpendHero(),
    'safe_to_spend.tile': (_, _) => const ToPayTile(),
    'forecast_chart': (_, _) => const ForecastChartCard(),
  },
);
