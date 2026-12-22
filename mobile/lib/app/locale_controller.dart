import 'package:flutter/widgets.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../core/storage/storage_providers.dart';

/// The language chosen in the app, remembered on the device. `null` follows the phone's language (Arabic when it is
/// neither Arabic nor English).
class LocaleController extends Notifier<Locale?> {
  static const storageKey = 'app.locale';

  @override
  Locale? build() {
    final saved = ref.watch(keyValueStoreProvider).read(storageKey);
    return saved == 'ar' || saved == 'en' ? Locale(saved!) : null;
  }

  void set(Locale? locale) {
    state = locale;
    final store = ref.read(keyValueStoreProvider);
    if (locale == null) {
      store.remove(storageKey);
    } else {
      store.write(storageKey, locale.languageCode);
    }
  }
}

final localeProvider = NotifierProvider<LocaleController, Locale?>(LocaleController.new);

/// `ar` or `en`: the language the app is shown in right now. Sent to the API as `Accept-Language` and used to lay
/// out amounts.
final languageCodeProvider = Provider<String>((ref) {
  final chosen = ref.watch(localeProvider);
  final code = (chosen ?? WidgetsBinding.instance.platformDispatcher.locales.firstOrNull)?.languageCode;
  return code == 'en' ? 'en' : 'ar';
});
