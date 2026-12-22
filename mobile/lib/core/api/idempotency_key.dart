import 'dart:convert';
import 'dart:math';

/// The `Idempotency-Key` of one thing a person does: "add this expense". The API runs a request with the same key and
/// the same body once and answers a repeat with the first answer, so "Try again" after a lost connection cannot
/// record the money twice.
///
/// Keep one in the state of the form and pass it with every attempt:
///
///     final _once = IdempotencyKey();
///     ...
///     await api.post('/transactions', body: body, idempotency: _once);
///
/// The key stays the same while the body does. A corrected body gets a new key, because the API refuses an old key with
/// another body (`422 idempotency_key_reused`). `ApiClient` starts a new one after a success, so saving the same
/// expense a second time on purpose records a second one. A key lives in memory only: no write is queued.
class IdempotencyKey {
  IdempotencyKey([Random? random]) : _random = random ?? Random.secure();

  final Random _random;
  String? _key;
  String? _body;

  /// The key to send with [body] (any value `jsonEncode` takes).
  String forBody(Object? body) {
    final encoded = jsonEncode(body);
    if (_key == null || encoded != _body) {
      _key = List.generate(16, (_) => _random.nextInt(256).toRadixString(16).padLeft(2, '0')).join();
      _body = encoded;
    }
    return _key!;
  }

  /// Forgets the key: what is sent next is something new.
  void renew() {
    _key = null;
    _body = null;
  }
}
