import '../../app/feature.dart';
import 'l10n/strings_ar.dart';
import 'l10n/strings_en.dart';
import 'presentation/net_worth_widget.dart';
import 'presentation/worth_screen.dart';

export 'domain/holding.dart' show Metal, goldKarats;
export 'presentation/holding_screen.dart' show openHolding;
export 'presentation/holding_words.dart' show holdingIcon, weightWords;
export 'presentation/holdings_providers.dart' show AnswerLoader, answerOf, followWorth, holdingChangesProvider;
export 'presentation/number_field.dart';
export 'presentation/parts.dart' show OpenZakat, WorthGaps, moneyProblem, openZakatProvider;
export 'presentation/price_form_screen.dart' show typeMetalPrice;
export 'presentation/saving.dart';
export 'presentation/worth_screen.dart' show openWorth;

/// What somebody owns and owes (WP-202): the `holdings` entry of the navigation and the `net_worth` widget. Other features
/// import this file for [openWorth] and [openHolding]. After a write of their own that changes what is owned they call
/// `ref.read(holdingChangesProvider.notifier).reload()`, and every total follows. Zakat hands in the way to its pages with
/// [openZakatProvider].
///
/// How a form or a page writes, and says what became of it, is in `saving.dart`, for zakat and the running costs too.
final holdingsFeature = Feature(
  key: 'holdings',
  strings: const {'ar': holdingsAr, 'en': holdingsEn},
  screens: {'holdings': (_) => const WorthScreen()},
  homeWidgets: {'net_worth': (_, _) => const NetWorthWidget()},
);
