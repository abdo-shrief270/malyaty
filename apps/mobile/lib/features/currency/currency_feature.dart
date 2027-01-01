import 'package:lucide_icons_flutter/lucide_icons.dart';

import '../../app/feature.dart';
import 'l10n/strings_ar.dart';
import 'l10n/strings_en.dart';
import 'presentation/rates_screen.dart';

export 'domain/currency.dart' show Currency, CurrencyList;
export 'domain/decimal.dart';
export 'domain/rate.dart' show CurrencyRate, RateSource, formatRate;
export 'domain/typed_number.dart' show amountToType, typedDecimal;
export 'presentation/amount_field.dart';
export 'presentation/currency_picker.dart';
export 'presentation/currency_providers.dart'
    show RateChange, RateQuestion, currenciesProvider, exchangeRateProvider, rateChangesProvider;
export 'presentation/day_picker.dart';
export 'presentation/number_input.dart';
export 'presentation/parts.dart' show RateOrigin, rateSentence;

/// Currencies and exchange rates (WP-101): one row on "More". Other features import this file for [pickCurrency],
/// [AmountField], [currenciesProvider] and [exchangeRateProvider]; the first three work while the module is off.
final currencyFeature = Feature(
  key: 'currency',
  strings: const {'ar': currencyAr, 'en': currencyEn},
  settingsSections: [
    SettingsSection(
      key: 'exchange-rates',
      group: SettingsGroup.workspace,
      icon: LucideIcons.coins,
      labelKey: 'rates.title',
      permission: 'multi_currency.view',
      order: 80,
      builder: (_) => const RatesScreen(),
    ),
  ],
);
