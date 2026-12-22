import 'package:shared_preferences/shared_preferences.dart';

/// Plain, unencrypted preferences: the language, balance hiding, the current workspace and the display cache of the
/// last capabilities and workspace list. Never a token, a PIN or anything else secret (that is [SecureStore]).
abstract interface class KeyValueStore {
  /// Reads are synchronous: the values are loaded once when the app starts.
  String? read(String key);

  Future<void> write(String key, String value);

  Future<void> remove(String key);

  /// Removes every key that starts with [prefix].
  Future<void> removeWhere(String prefix);
}

class PrefsKeyValueStore implements KeyValueStore {
  const PrefsKeyValueStore(this._prefs);

  final SharedPreferences _prefs;

  static Future<PrefsKeyValueStore> load() async => PrefsKeyValueStore(await SharedPreferences.getInstance());

  @override
  String? read(String key) => _prefs.getString(key);

  @override
  Future<void> write(String key, String value) => _prefs.setString(key, value);

  @override
  Future<void> remove(String key) => _prefs.remove(key);

  @override
  Future<void> removeWhere(String prefix) async {
    for (final key in _prefs.getKeys().where((k) => k.startsWith(prefix)).toList()) {
      await _prefs.remove(key);
    }
  }
}
