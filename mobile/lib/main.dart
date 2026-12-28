import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:lucide_icons_flutter/lucide_icons.dart';
import 'package:material_ui/material_ui.dart';

import 'app/app.dart';
import 'core/session/session_providers.dart';
import 'core/storage/key_value_store.dart';
import 'core/storage/secure_store.dart';
import 'core/storage/storage_providers.dart';

Future<void> main() async {
  WidgetsFlutterBinding.ensureInitialized();
  // Keeps only the icons the app draws in a release build (see the package's note on tree shaking).
  LucideIcons.forceCompileTimeTreeShaking();

  final prefs = await PrefsKeyValueStore.load();
  const secure = PlatformSecureStore();
  await _forgetSecretsOfAPreviousInstall(prefs, secure);

  runApp(
    ProviderScope(
      retry: noRetry,
      overrides: [keyValueStoreProvider.overrideWithValue(prefs), secureStoreProvider.overrideWithValue(secure)],
      child: const App(),
    ),
  );
}

/// The iOS Keychain outlives the app: after deleting and installing it again, the old device token and PIN would
/// still be there. Preferences do not survive, so their absence marks a fresh install.
Future<void> _forgetSecretsOfAPreviousInstall(KeyValueStore prefs, SecureStore secure) async {
  const marker = 'app.installed';
  if (prefs.read(marker) != null) return;
  try {
    await secure.deleteAll();
  } on Exception {
    // Nothing stored, or storage not ready: there is nothing to forget.
  }
  await prefs.write(marker, '1');
}
