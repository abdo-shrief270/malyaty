import 'dart:async';
import 'dart:convert';

import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:malyaty/core/device/device_channel.dart';
import 'package:malyaty/core/lock/biometric_authenticator.dart';
import 'package:malyaty/core/session/device_identity.dart';
import 'package:malyaty/core/storage/key_value_store.dart';
import 'package:malyaty/core/storage/secure_store.dart';

class FakeSecureStore implements SecureStore {
  FakeSecureStore([Map<String, String>? values]) : values = {...?values};

  final Map<String, String> values;

  /// Every read throws, as when Android's Keystore lost the key.
  bool broken = false;

  void _check() {
    if (broken) throw Exception('secure storage is broken');
  }

  @override
  Future<String?> read(String key) async {
    _check();
    return values[key];
  }

  @override
  Future<void> write(String key, String value) async {
    _check();
    values[key] = value;
  }

  @override
  Future<void> delete(String key) async {
    _check();
    values.remove(key);
  }

  @override
  Future<void> deleteAll() async => values.clear();
}

class FakeKeyValueStore implements KeyValueStore {
  FakeKeyValueStore([Map<String, String>? values]) : values = {...?values};

  final Map<String, String> values;

  @override
  String? read(String key) => values[key];

  @override
  Future<void> write(String key, String value) async => values[key] = value;

  @override
  Future<void> remove(String key) async => values.remove(key);

  @override
  Future<void> removeWhere(String prefix) async => values.removeWhere((key, _) => key.startsWith(prefix));
}

class FakeBiometrics implements BiometricAuthenticator {
  FakeBiometrics({this.available = true, this.recognises = true});

  bool available;
  bool recognises;
  int asked = 0;

  @override
  Future<bool> isAvailable() async => available;

  @override
  Future<bool> authenticate(BiometricPrompt prompt) async {
    asked++;
    return recognises;
  }
}

/// The clock nobody can set. It follows [wall] until a test moves one of them alone.
class FakeBootClock implements BootClock {
  FakeBootClock(this.wall);

  final DateTime Function() wall;

  /// How far it ran beside the clock on the wall: positive when that one was set back.
  Duration drift = Duration.zero;

  /// The phone does not answer.
  bool broken = false;

  @override
  Future<Duration?> read() async => broken ? null : wall().difference(DateTime.utc(2026)) + drift;
}

class FakeDeviceTimezone implements DeviceTimezone {
  String? name = 'Africa/Cairo';

  @override
  Future<String?> read() async => name;
}

class FakeDeviceIdentity implements DeviceIdentity {
  const FakeDeviceIdentity();

  @override
  String get platform => 'android';

  @override
  Future<String> deviceName() async => 'Samsung SM-A546E';
}

/// The API of a test: answers by `METHOD /path`, and keeps every request it got.
class FakeApi {
  final requests = <http.Request>[];
  final _handlers = <String, FutureOr<http.Response> Function(http.Request request)>{};

  /// No connection at all.
  bool offline = false;

  late final http.Client client = MockClient((request) async {
    requests.add(request);
    if (offline) throw http.ClientException('no connection');
    final path = request.url.path.replaceFirst('/api/v1', '');
    final handler = _handlers['${request.method} $path'];
    return handler == null ? error(404, 'not_found', 'No handler for ${request.method} $path') : handler(request);
  });

  void on(String route, FutureOr<http.Response> Function(http.Request request) handler) => _handlers[route] = handler;

  /// Answers [route] with a JSON body.
  void json(String route, Object? body, {int status = 200}) => on(route, (_) => jsonResponse(body, status));

  void noContent(String route) => on(route, (_) => http.Response('', 204));

  void fails(String route, int status, String code, {String message = 'A message.', Map<String, Object?>? details}) =>
      on(route, (_) => error(status, code, message, details));

  /// The requests sent to [route], oldest first.
  List<http.Request> sent(String route) =>
      requests.where((r) => '${r.method} ${r.url.path.replaceFirst('/api/v1', '')}' == route).toList();

  /// The decoded body of the last request to [route].
  Map<String, dynamic> lastBody(String route) => jsonDecode(sent(route).last.body) as Map<String, dynamic>;

  static http.Response jsonResponse(Object? body, [int status = 200]) => http.Response.bytes(
    body == null ? const <int>[] : utf8.encode(jsonEncode(body)),
    status,
    headers: {'content-type': 'application/json; charset=utf-8'},
  );

  static http.Response error(int status, String code, String message, [Map<String, Object?>? details]) => jsonResponse({
    'error': {'code': code, 'message': message, 'details': details ?? <String, Object?>{}},
  }, status);
}
