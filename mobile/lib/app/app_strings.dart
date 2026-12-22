import 'package:flutter/foundation.dart';
import 'package:flutter/widgets.dart';

import 'l10n/places_ar.dart';
import 'l10n/places_en.dart';
import 'l10n/strings_ar.dart';
import 'l10n/strings_en.dart';

/// The app's strings in Arabic and English, looked up by key, with no code generation (CLAUDE.md).
/// The shell's strings are in `l10n/strings_ar.dart` and `l10n/strings_en.dart`, the names of countries and currencies
/// in `l10n/places_ar.dart` and `l10n/places_en.dart`; a feature adds its own through its
/// entry in the feature registry. The product name is the `app.name` key, as on the web. Every key exists in both
/// languages (rule 9); a test checks it.
class AppStrings {
  const AppStrings(this.locale, [this._features = const {}]);

  final Locale locale;
  final Map<String, Map<String, String>> _features;

  static const supportedLocales = [Locale('ar'), Locale('en')];
  static const LocalizationsDelegate<AppStrings> delegate = AppStringsDelegate();

  static AppStrings of(BuildContext context) => Localizations.of<AppStrings>(context, AppStrings)!;

  /// The shell's strings by language code.
  static const Map<String, Map<String, String>> values = {
    'ar': {...stringsAr, ...placesAr},
    'en': {...stringsEn, ...placesEn},
  };

  String get languageCode => locale.languageCode;

  /// The string for [key] in this locale, or null when no such key exists.
  String? maybe(String key) => values[languageCode]?[key] ?? _features[languageCode]?[key];

  /// The string for [key] in this locale, with each `{name}` replaced from [params]. A missing key shows as the key
  /// itself, so it is noticed.
  String t(String key, [Map<String, Object?> params = const {}]) {
    var text = maybe(key) ?? key;
    for (final entry in params.entries) {
      text = text.replaceAll('{${entry.key}}', '${entry.value ?? ''}');
    }
    return text;
  }
}

class AppStringsDelegate extends LocalizationsDelegate<AppStrings> {
  /// [features] holds the strings the registered features bring, by language code.
  const AppStringsDelegate([this.features = const {}]);

  final Map<String, Map<String, String>> features;

  @override
  bool isSupported(Locale locale) => AppStrings.values.containsKey(locale.languageCode);

  @override
  Future<AppStrings> load(Locale locale) => SynchronousFuture(AppStrings(locale, features));

  @override
  bool shouldReload(AppStringsDelegate old) => !identical(old.features, features);
}

extension AppStringsContext on BuildContext {
  AppStrings get strings => AppStrings.of(this);

  /// Shorthand for `AppStrings.of(context).t(key, params)`.
  String t(String key, [Map<String, Object?> params = const {}]) => AppStrings.of(this).t(key, params);
}
