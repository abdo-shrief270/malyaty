import 'package:flutter/services.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:malyaty/core/device/device_channel.dart';

void main() {
  TestWidgetsFlutterBinding.ensureInitialized();
  const channel = MethodChannel('app/device');
  void answer(Future<Object?>? Function(MethodCall call)? handler) =>
      TestDefaultBinaryMessengerBinding.instance.defaultBinaryMessenger.setMockMethodCallHandler(channel, handler);
  tearDown(() => answer(null));

  test('asks the native side for the clock and the timezone by the names it knows', () async {
    answer(
      (call) async => switch (call.method) {
        'bootMillis' => 90000,
        'timezone' => 'Africa/Cairo',
        _ => throw MissingPluginException(),
      },
    );
    expect(await const PlatformBootClock().read(), const Duration(seconds: 90));
    expect(await const PlatformDeviceTimezone().read(), 'Africa/Cairo');
  });

  test('no answer is null, not an error', () async {
    expect(await const PlatformBootClock().read(), isNull);
    answer((_) async => throw PlatformException(code: 'error'));
    expect(await const PlatformBootClock().read(), isNull);
    expect(await const PlatformDeviceTimezone().read(), isNull);
  });
}
