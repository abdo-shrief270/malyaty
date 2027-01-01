import '../../app/feature.dart';
import 'l10n/strings_ar.dart';
import 'l10n/strings_en.dart';
import 'presentation/cards_screen.dart';
import 'presentation/cards_widget.dart';
import 'presentation/links.dart';

export 'presentation/card_screen.dart' show openCard;
export 'presentation/cards_providers.dart' show CardChanges, cardChangesProvider;
export 'presentation/cards_screen.dart' show openCards;

/// Credit cards (WP-301): the `cards` entry of the navigation and the `card_due` widget. The screen of an account that is
/// a card gets the way to it. Other features import this file for [openCards] and [openCard]. Instalments are scheduled
/// items, paying a card is a transfer, and a purchase on it is an expense: the cards follow those features by themselves.
final creditCardsFeature = Feature(
  key: 'credit_cards',
  strings: const {'ar': creditCardsAr, 'en': creditCardsEn},
  screens: {'cards': (_) => const CardsScreen()},
  homeWidgets: {'card_due': (_, _) => const CardsDueWidget()},
  onStart: addCardLinks,
);
