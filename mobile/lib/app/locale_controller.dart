import 'dart:ui';

import 'package:flutter_riverpod/flutter_riverpod.dart';

/// The language chosen in the app. `null` follows the phone's language (Arabic when it is neither Arabic nor
/// English).
class LocaleController extends Notifier<Locale?> {
  @override
  Locale? build() => null;

  void set(Locale? locale) => state = locale;
}

final localeProvider = NotifierProvider<LocaleController, Locale?>(LocaleController.new);
