import 'package:flutter/services.dart';

/// What Dart cannot ask the phone by itself, answered by `MainActivity.kt` and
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

/// The app on the phone that reads calendars.
abstract interface class CalendarApp {
  /// Hands it the [address] of a calendar on the internet, and it asks whether to follow it. False when no app opened.
  Future<bool> follow(Uri address);
}

class PlatformCalendarApp implements CalendarApp {
  const PlatformCalendarApp();

  @override
  Future<bool> follow(Uri address) async {
    try {
      // The scheme that calendars answer to. A page of the browser would only download it.
      return await _channel.invokeMethod<bool>('openCalendar', '${address.replace(scheme: 'webcal')}') ?? false;
    } on Exception {
      return false;
    }
  }
}
