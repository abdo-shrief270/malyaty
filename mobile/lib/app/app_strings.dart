import 'package:flutter/foundation.dart';
import 'package:flutter/widgets.dart';

/// The app's own strings in Arabic and English, looked up by key, with no code generation (CLAUDE.md).
/// The product name is the `app.name` key, as on the web. Every key exists in both languages (rule 9); a test
/// checks it.
class AppStrings {
  const AppStrings(this.locale);

  final Locale locale;

  static const supportedLocales = [Locale('ar'), Locale('en')];
  static const LocalizationsDelegate<AppStrings> delegate = _AppStringsDelegate();

  static AppStrings of(BuildContext context) => Localizations.of<AppStrings>(context, AppStrings)!;

  static const Map<String, Map<String, String>> values = {
    'ar': {
      'app.name': 'ماليّاتي',
      'app.tagline': 'اعرف أين تذهب أموالك وما عليك من التزامات.',
      'shell.placeholder': 'واجهة التطبيق تُبنى هنا.',
    },
    'en': {
      'app.name': 'Malyaty',
      'app.tagline': 'Know where your money goes and what you owe.',
      'shell.placeholder': 'The app shell is built here.',
    },
  };

  /// The string for [key] in this locale. A missing key shows as the key itself, so it is noticed.
  String t(String key) => values[locale.languageCode]?[key] ?? key;
}

class _AppStringsDelegate extends LocalizationsDelegate<AppStrings> {
  const _AppStringsDelegate();

  @override
  bool isSupported(Locale locale) => AppStrings.values.containsKey(locale.languageCode);

  @override
  Future<AppStrings> load(Locale locale) => SynchronousFuture(AppStrings(locale));

  @override
  bool shouldReload(_AppStringsDelegate old) => false;
}
