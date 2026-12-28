import 'dart:convert';

import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../api/json.dart';
import 'key_value_store.dart';
import 'storage_providers.dart';

/// The last successful answer of a read, kept so the app has something to show when the API cannot be reached.
/// Display only: the app is an online thin client, nothing is ever written from the cache and no write is queued.
/// It never holds a secret, and it is emptied on sign-out.
class DisplayCache {
  const DisplayCache(this._store);

  final KeyValueStore _store;

  static const _prefix = 'cache.';

  Json? read(String name) {
    final raw = _store.read('$_prefix$name');
    if (raw == null) return null;
    try {
      final decoded = jsonDecode(raw);
      return decoded is Map<String, dynamic> ? decoded : null;
    } on FormatException {
      return null;
    }
  }

  Future<void> write(String name, Json json) => _store.write('$_prefix$name', jsonEncode(json));

  Future<void> clear() => _store.removeWhere(_prefix);
}

final displayCacheProvider = Provider<DisplayCache>((ref) => DisplayCache(ref.watch(keyValueStoreProvider)));
