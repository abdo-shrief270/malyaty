import 'package:flutter_riverpod/flutter_riverpod.dart';

import 'key_value_store.dart';
import 'secure_store.dart';

/// Both are set in `main()` (and by the test harness): there is no default, so nothing can end up in a store that
/// was created by accident.
final secureStoreProvider = Provider<SecureStore>(
  (ref) => throw UnimplementedError('secureStoreProvider is overridden in main()'),
);

final keyValueStoreProvider = Provider<KeyValueStore>(
  (ref) => throw UnimplementedError('keyValueStoreProvider is overridden in main()'),
);
