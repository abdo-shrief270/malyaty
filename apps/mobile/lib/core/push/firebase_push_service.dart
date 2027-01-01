import 'dart:async';

import 'package:firebase_core/firebase_core.dart';
import 'package:firebase_messaging/firebase_messaging.dart';
import 'package:flutter/foundation.dart';
import 'package:flutter/services.dart';

import 'push_service.dart';

// The address is Firebase's registration token. The package wants apps to move to its installation id, but that needs
// another kind of sending on the server, and the contract (`POST /push-devices`) names the token.
// ignore_for_file: deprecated_member_use

/// Push through Firebase Cloud Messaging, and on an iPhone through Apple's service behind it. Firebase is started here
/// with the options of the API: there is no `google-services.json`, no `GoogleService-Info.plist` and no plugin in the
/// Android build. The manifests switch off that it starts by itself, and its statistics.
class FirebasePushService implements PushService {
  FirebasePushService();

  /// What only the native side can do: `MainActivity.kt` and `AppDelegate.swift`.
  static const _phone = MethodChannel('app/device');
  static const _patience = Duration(seconds: 20);

  Future<void>? _starting;

  FirebaseMessaging get _messaging => FirebaseMessaging.instance;

  static bool get _isIPhone => defaultTargetPlatform == TargetPlatform.iOS;

  @override
  Future<void> start(PushOptions options) async {
    // A start that failed is tried again.
    final starting = _starting ??= _start(options);
    try {
      await starting;
    } on PushFailure {
      if (identical(_starting, starting)) _starting = null;
      rethrow;
    }
  }

  Future<void> _start(PushOptions options) => _try(() async {
    if (Firebase.apps.isNotEmpty) return;
    await Firebase.initializeApp(
      options: FirebaseOptions(
        apiKey: options.apiKey,
        appId: options.appId,
        messagingSenderId: options.senderId,
        projectId: options.projectId,
      ),
    );
  });

  @override
  Future<PushPermission> permission() =>
      _try(() async => _read((await _messaging.getNotificationSettings()).authorizationStatus));

  @override
  Future<PushPermission> askPermission() => _try(
    // The user may look at the question for as long as they like.
    patience: null,
    () async => _read((await _messaging.requestPermission(badge: false)).authorizationStatus),
  );

  static PushPermission _read(AuthorizationStatus status) => switch (status) {
    AuthorizationStatus.authorized || AuthorizationStatus.provisional => PushPermission.given,
    AuthorizationStatus.notDetermined => PushPermission.notAsked,
    AuthorizationStatus.denied || AuthorizationStatus.deniedPermanently => PushPermission.refused,
  };

  @override
  Future<String> address() => _try(() async {
    // On an iPhone this is also what asks Apple for its address, and without that one Firebase gives none.
    await _messaging.setAutoInitEnabled(true);
    if (_isIPhone) {
      for (var tries = 0; tries < 20 && await _messaging.getAPNSToken() == null; tries++) {
        await Future<void>.delayed(const Duration(milliseconds: 500));
      }
    }
    final token = await _messaging.getToken();
    if (token == null || token.isEmpty) throw const PushFailure('no_address');
    return token;
  });

  @override
  Stream<String> get addresses => _messaging.onTokenRefresh;

  @override
  Future<void> deleteAddress() => _try(() async {
    // Otherwise it gets a new one by itself.
    await _messaging.setAutoInitEnabled(false);
    await _messaging.deleteToken();
  });

  @override
  Future<PushMessage?> openedAppWith() => _try(() async {
    final message = await _messaging.getInitialMessage();
    return message == null ? null : PushMessage.fromData(message.data);
  });

  @override
  Stream<PushMessage> get opened => FirebaseMessaging.onMessageOpenedApp.map((m) => PushMessage.fromData(m.data));

  @override
  Stream<PushMessage> get arrived => FirebaseMessaging.onMessage.map((m) => PushMessage.fromData(m.data));

  @override
  Future<bool> openPhoneSettings() async {
    try {
      return await _phone.invokeMethod<bool>('openNotificationSettings') ?? false;
    } on Exception {
      return false;
    }
  }

  @override
  Future<void> nameChannel(String name) => _quietly('nameNotificationChannel', name);

  @override
  Future<void> clearShown() => _quietly('clearNotifications');

  /// Nothing depends on it: the phone goes on without.
  static Future<void> _quietly(String method, [Object? argument]) async {
    try {
      await _phone.invokeMethod<void>(method, argument).timeout(const Duration(seconds: 2));
    } on Exception {
      // Not on this phone.
    }
  }

  /// Everything the packages throw becomes a [PushFailure] with their code only: their messages can hold more.
  static Future<T> _try<T>(Future<T> Function() work, {Duration? patience = _patience}) async {
    try {
      final result = work();
      return await (patience == null ? result : result.timeout(patience));
    } on PushFailure {
      rethrow;
    } on FirebaseException catch (error) {
      throw PushFailure(error.code);
    } on PlatformException catch (error) {
      throw PushFailure(error.code);
    } on Exception {
      throw const PushFailure('unknown');
    }
  }
}
