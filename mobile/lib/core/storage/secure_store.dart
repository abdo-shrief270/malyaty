import 'package:flutter_secure_storage/flutter_secure_storage.dart';

/// Secrets on the device: the device token and the hash of the app-lock PIN. Nothing secret is ever written to
/// [KeyValueStore] (plain preferences).
abstract interface class SecureStore {
  Future<String?> read(String key);

  Future<void> write(String key, String value);

  Future<void> delete(String key);

  Future<void> deleteAll();
}

/// The Keychain on iOS and Keystore-encrypted storage on Android.
class PlatformSecureStore implements SecureStore {
  const PlatformSecureStore();

  // `first_unlock_this_device`: readable after the first unlock since boot, never synced to iCloud or restored on
  // another phone. Android backups are off in the manifest for the same reason.
  static const _storage = FlutterSecureStorage(
    aOptions: AndroidOptions(),
    iOptions: IOSOptions(accessibility: KeychainAccessibility.first_unlock_this_device),
  );

  @override
  Future<String?> read(String key) => _storage.read(key: key);

  @override
  Future<void> write(String key, String value) => _storage.write(key: key, value: value);

  @override
  Future<void> delete(String key) => _storage.delete(key: key);

  @override
  Future<void> deleteAll() => _storage.deleteAll();
}
