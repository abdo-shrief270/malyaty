import 'package:flutter/services.dart';

/// The two things about the phone that Dart cannot read by itself, answered by `MainActivity.kt` and
/// `AppDelegate.swift`. Behind interfaces, so tests run without a device.
const _channel = MethodChannel('app/device');

/// A clock nobody can set: the time since the phone was started, counting while it sleeps. The app lock measures with
/// it, because the clock on the wall can be changed in the phone's settings.
abstract interface class BootClock {
  /// Null when it cannot be read.
  Future<Duration?> read();
}

class PlatformBootClock implements BootClock {
  const PlatformBootClock();

  @override
  Future<Duration?> read() async {
    try {
      final millis = await _channel.invokeMethod<int>('bootMillis').timeout(const Duration(seconds: 2));
      return millis == null ? null : Duration(milliseconds: millis);
    } on Exception {
      return null;
    }
  }
}

/// The name of the phone's timezone as the phone writes it (`Africa/Cairo`, but also `Asia/Calcutta` or `GMT+02:00`).
/// `apiTimezone` turns it into a name for the API.
abstract interface class DeviceTimezone {
  /// Null when it cannot be read.
  Future<String?> read();
}

class PlatformDeviceTimezone implements DeviceTimezone {
  const PlatformDeviceTimezone();

  @override
  Future<String?> read() async {
    try {
      return await _channel.invokeMethod<String>('timezone').timeout(const Duration(seconds: 2));
    } on Exception {
      return null;
    }
  }
}
