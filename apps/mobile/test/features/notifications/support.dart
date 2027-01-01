import 'dart:async';
import 'dart:convert';

import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:lucide_icons_flutter/lucide_icons.dart';
import 'package:malyaty/app/feature.dart';
import 'package:malyaty/core/lock/pin_hasher.dart';
import 'package:malyaty/core/push/push_service.dart';
import 'package:malyaty/core/session/session_providers.dart';
import 'package:malyaty/core/storage/storage_providers.dart';
import 'package:malyaty/features/notifications/notifications_feature.dart';
import 'package:material_ui/material_ui.dart';

import '../../support/fakes.dart';
import '../transactions/support.dart';

export '../../support/fakes.dart' show FakeApi;
export '../../support/harness.dart' show background, enterPin, foreground, goBack, scrollTo, tapVisible;
export '../transactions/support.dart' show byKey, inside, money, t, tapKey, tapText, viewerRights, waitForMessage;

/// Sample answers of `packages/contracts/openapi/notifications.yaml`.
Map<String, dynamic> noticeJson(
  String id,
  String title, {
  String? body,
  String icon = 'calendar-clock',
  String tone = 'neutral',
  int? amount,
  (String, String)? target,
  bool isAvailable = true,
  String at = '2026-12-22T09:00:00Z',
  bool isRead = false,
}) => {
  'id': id,
  'type': 'scheduled.due',
  'icon': icon,
  'tone': tone,
  'title': title,
  'body': body,
  'amount': amount == null ? null : money(amount),
  'target': target == null ? null : {'kind': target.$1, 'id': target.$2},
  'is_available': isAvailable,
  'created_at': at,
  'read_at': isRead ? '2026-12-22T10:00:00Z' : null,
};

Map<String, dynamic> groupJson(String key, String name, String description, {bool push = true, bool email = false}) => {
  'key': key,
  'name': name,
  'description': description,
  'push': push,
  'email': email,
};

Map<String, dynamic> deviceJson(String id, String name, {String kind = 'fcm', bool isCurrent = false}) => {
  'id': id,
  'kind': kind,
  'name': name,
  'is_current': isCurrent,
  'is_lasting': true,
  'created_at': '2026-12-20T08:00:00Z',
  'last_used_at': null,
};

const fcmJson = {
  'project_id': 'a-project',
  'sender_id': '123456',
  'api_key': 'a-key',
  'android_app_id': '1:123456:android:abc',
  'ios_app_id': null,
};

/// The phone's side of push, without a phone. What it did is in [log], in order.
class FakePush implements PushService {
  PushPermission now = PushPermission.notAsked;

  /// What the user answers when the system asks.
  PushPermission answer = PushPermission.given;
  String token = 'address-1';

  /// No connection to the service.
  bool offline = false;
  PushMessage? first;
  final log = <String>[];
  PushOptions? options;
  Completer<void>? holdAddress;
  final _addresses = StreamController<String>.broadcast(sync: true);
  final _opened = StreamController<PushMessage>.broadcast(sync: true);
  final _arrived = StreamController<PushMessage>.broadcast(sync: true);

  void tap(PushMessage message) => _opened.add(message);

  void comes(PushMessage message) => _arrived.add(message);

  void renews(String address) {
    token = address;
    _addresses.add(address);
  }

  void _needsStart() {
    if (options == null) throw StateError('used before it was started');
  }

  @override
  Future<void> start(PushOptions options) async {
    if (this.options == null) log.add('start');
    this.options ??= options;
  }

  @override
  Future<PushPermission> permission() async {
    _needsStart();
    return now;
  }

  @override
  Future<PushPermission> askPermission() async {
    _needsStart();
    log.add('ask');
    return now = answer;
  }

  @override
  Future<String> address() async {
    _needsStart();
    await holdAddress?.future;
    if (offline) throw const PushFailure('unavailable');
    log.add('address');
    return token;
  }

  @override
  Stream<String> get addresses => _addresses.stream;

  @override
  Future<void> deleteAddress() async {
    _needsStart();
    if (offline) throw const PushFailure('unavailable');
    log.add('delete');
  }

  @override
  Future<PushMessage?> openedAppWith() async {
    _needsStart();
    final message = first;
    first = null;
    return message;
  }

  @override
  Stream<PushMessage> get opened => _opened.stream;

  @override
  Stream<PushMessage> get arrived => _arrived.stream;

  @override
  Future<bool> openPhoneSettings() async {
    log.add('settings');
    return true;
  }

  @override
  Future<void> nameChannel(String name) async => log.add('channel $name');

  @override
  Future<void> clearShown() async => log.add('clear');
}

/// What the phone has stored when reminders were turned on before this start.
const pushIsOn =
    '{"on":true,"address":true,"options":{"project_id":"a-project","sender_id":"123456","api_key":"a-key",'
    '"app_id":"1:123456:android:abc"}}';

/// The harness with an API that remembers what was read, what was chosen and the devices.
class NoticesHarness extends EntriesHarness {
  NoticesHarness({super.language, super.permissions, this.budgets}) {
    api
      ..on(
        'GET /notifications/summary',
        (_) => FakeApi.jsonResponse({
          'data': {'unread': unread},
        }),
      )
      ..on('GET /notifications', _page)
      ..on('POST /notifications/read-all', (request) {
        final upTo = (jsonDecode(request.body) as Map<String, dynamic>)['up_to'];
        final from = notices.indexWhere((notice) => notice['id'] == upTo);
        for (final notice in notices.skip(from)) {
          notice['read_at'] ??= '2026-12-22T12:00:00Z';
        }
        return FakeApi.jsonResponse({
          'data': {'unread': unread},
        });
      })
      ..on('GET /notification-preferences', (_) => FakeApi.jsonResponse({'data': preferences}))
      ..on('PUT /notification-preferences', save)
      ..on(
        'GET /push-config',
        (_) => FakeApi.jsonResponse({
          'data': {'web': web, 'fcm': fcm},
        }),
      )
      ..on('GET /push-devices', (_) => FakeApi.jsonResponse({'data': devices}))
      ..on('POST /push-devices', (_) {
        if (!devices.any((device) => device['is_current'] == true)) {
          devices = [...devices, deviceJson('phone', 'Pixel 9', isCurrent: true)];
          knowsDevice('phone');
        }
        return FakeApi.jsonResponse({'data': devices.firstWhere((device) => device['is_current'] == true)});
      });
    notices.forEach(knowsNotice);
    for (final device in devices) {
      knowsDevice(device['id'] as String);
    }
  }

  final push = FakePush();

  /// Whether the app has a screen for the budgets. Null leaves it to the registry.
  final bool? budgets;
  Map<String, dynamic>? fcm = fcmJson;
  Map<String, dynamic>? web = {'public_key': 'a-public-key'};

  List<Map<String, dynamic>> notices = [
    noticeJson(
      'n6',
      'الإيجار مستحق اليوم',
      body: 'أكّده عندما تدفعه',
      amount: 650000,
      target: ('scheduled_item', 'rent'),
    ),
    noticeJson(
      'n5',
      'الفاتورة INV-0011 متأخرة',
      body: 'استوديو النيل، كانت مستحقة أمس',
      icon: 'file-text',
      tone: 'attention',
      amount: 1200000,
      target: ('invoice', 'inv-11'),
    ),
    noticeJson('n4', 'الإنترنت مستحق غدًا', amount: 55000, at: '2026-12-21T09:00:00Z', isRead: true),
    noticeJson('n3', 'لم يعد هذا متاحًا', icon: 'bell', isAvailable: false, at: '2026-12-21T08:00:00Z', isRead: true),
    noticeJson(
      'n2',
      'تم تسجيل الراتب',
      body: 'في الحساب البنكي',
      icon: 'something-new',
      tone: 'positive',
      amount: 2500000,
      target: ('account', 'salary'),
      at: '2026-12-18T09:00:00Z',
      isRead: true,
    ),
    noticeJson('n1', 'ينتهي ضمان الثلاجة بعد 14 يومًا', icon: 'paperclip', at: '2025-12-28T09:00:00Z', isRead: true),
  ];

  int get unread => notices.where((notice) => notice['read_at'] == null).length;

  /// How many the API gives at once.
  int atOnce = 30;

  Map<String, dynamic> preferences = {
    'groups': [
      groupJson('scheduled_soon', 'قبل فاتورة أو إيجار', 'قبل موعدها'),
      groupJson('scheduled_due', 'مستحق اليوم', 'الإيجار والفواتير والراتب', email: true),
      groupJson('dues', 'مبالغ مستحقة', 'قبل اليوم وعندما تتأخر'),
    ],
    'days_before': 1,
    'hours': {'from': '09:00', 'to': '21:00'},
    'digests': {'weekly': true, 'monthly': false},
    'email': {'is_verified': true},
  };
  List<Map<String, dynamic>> devices = [deviceJson('laptop', 'Chrome, Windows', kind: 'web')];

  http.Response _page(http.Request request) {
    final cursor = request.url.queryParameters['cursor'];
    final from = cursor == null ? 0 : int.parse(cursor);
    final page = notices.skip(from).take(atOnce).toList();
    final next = from + atOnce;
    return FakeApi.jsonResponse({
      'data': page,
      'meta': {'next_cursor': next < notices.length ? '$next' : null, 'unread': unread},
    });
  }

  void knowsNotice(Map<String, dynamic> notice) => api.on('POST /notifications/${notice['id']}/read', (_) {
    notice['read_at'] ??= '2026-12-22T12:00:00Z';
    return FakeApi.jsonResponse({'data': notice});
  });

  void knowsDevice(String id) => api
    ..on('DELETE /push-devices/$id', (_) {
      devices = [...devices.where((device) => device['id'] != id)];
      return http.Response('', 204);
    })
    ..on('POST /push-devices/$id/test', (_) => http.Response('', 202));

  http.Response save(http.Request request) {
    final body = jsonDecode(request.body) as Map<String, dynamic>;
    final changes = {
      for (final group in (body['groups'] as List? ?? const []).cast<Map<String, dynamic>>()) group['key']: group,
    };
    preferences = {
      ...preferences,
      'groups': [
        for (final group in (preferences['groups'] as List).cast<Map<String, dynamic>>())
          {...group, ...?changes[group['key']]},
      ],
      if (body['days_before'] case final int days) 'days_before': days,
      'digests': {...preferences['digests'] as Map<String, dynamic>, ...?body['digests'] as Map<String, dynamic>?},
    };
    return FakeApi.jsonResponse({'data': preferences});
  }

  // The app ----------------------------------------------------------------------------------------------------

  void turnedOnBefore() {
    prefs.values['push.phone'] = pushIsOn;
    push.now = PushPermission.given;
    devices = [deviceJson('phone', 'Pixel 9', isCurrent: true), ...devices];
    knowsDevice('phone');
  }

  @override
  ProviderContainer get container => _container;

  late final _container = ProviderContainer(
    retry: noRetry,
    overrides: [
      secureStoreProvider.overrideWithValue(secure),
      keyValueStoreProvider.overrideWithValue(prefs),
      httpClientProvider.overrideWithValue(api.client),
      deviceIdentityProvider.overrideWithValue(const FakeDeviceIdentity()),
      biometricAuthenticatorProvider.overrideWithValue(biometrics),
      pinHasherProvider.overrideWithValue(PinHasher(iterations: 2)),
      clockProvider.overrideWithValue(() => now),
      bootClockProvider.overrideWithValue(bootClock),
      deviceTimezoneProvider.overrideWithValue(timezone),
      featuresProvider.overrideWithValue(
        FeatureIndex([
          for (final feature in features)
            if (budgets == null || !feature.screens.containsKey('budgets')) feature,
          if (budgets ?? false)
            Feature(
              key: 'budgets',
              screens: {'budgets': (_) => const Scaffold(body: Text('the budgets'))},
            ),
        ]),
      ),
      pushServiceProvider.overrideWithValue(push),
    ],
  );

  /// Starts the app and opens the list with the bell.
  Future<void> openNotices(WidgetTester tester, {bool small = false}) async {
    await pump(tester, small: small);
    await tester.tap(bell);
    await tester.pumpAndSettle();
  }

  Future<void> openChoices(WidgetTester tester, {bool small = false}) async {
    await pump(tester, small: small);
    await openChoicesAgain(tester);
  }

  /// The same while the app runs.
  Future<void> openChoicesAgain(WidgetTester tester) async {
    unawaited(openNotifications(tester.element(find.byType(Scaffold).first)));
    await tester.pumpAndSettle();
    await tester.tap(find.byIcon(LucideIcons.settings2));
    await tester.pumpAndSettle();
  }

  int sent(String route) => api.sent(route).length;
}

/// The bell on the home page.
final bell = find.byIcon(LucideIcons.bell).hitTestable();

/// The number on it.
Finder count(int number) => find.descendant(of: find.byType(Badge), matching: find.text('$number'));
