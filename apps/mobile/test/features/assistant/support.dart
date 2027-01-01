import 'dart:convert';
import 'dart:ui' show Locale;

import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:malyaty/app/app_strings.dart';
import 'package:malyaty/core/api/json.dart';
import 'package:malyaty/features/accounts/accounts_feature.dart';
import 'package:malyaty/features/ai/ai_feature.dart';
import 'package:malyaty/features/assistant/assistant_feature.dart';
import 'package:malyaty/features/assistant/domain/chat_photo.dart';
import 'package:malyaty/features/assistant/l10n/strings_ar.dart';
import 'package:malyaty/features/assistant/l10n/strings_en.dart';
import 'package:malyaty/features/assistant/presentation/assistant_providers.dart';
import 'package:malyaty/features/contacts/contacts_feature.dart';
import 'package:malyaty/features/transactions/transactions_feature.dart';
import 'package:material_ui/material_ui.dart' show Key, TextField;

import '../../support/fakes.dart';
import '../../support/fixtures.dart';
import '../ai/support.dart';

String a(String key, {String language = 'ar', Map<String, Object?> params = const {}}) =>
    AppStrings(Locale(language), const {'ar': assistantAr, 'en': assistantEn}).t(key, params);

Json egp(int amount) => {'amount': amount, 'currency': 'EGP'};

/// `AssistantAction` of packages/contracts/openapi/assistant.yaml.
Json actionJson({
  String id = 'A1',
  String status = 'proposed',
  String? error,
  String title = 'New expense',
  String icon = 'arrow-up-right',
  String? summary = 'Internet',
  int? amount = 50000,
  int sign = 0,
  bool isDanger = false,
  String button = 'Save',
  String done = 'Saved',
  int revision = 1,
  String? note,
  List<Json> rows = const [],
  Json? link,
}) => {
  'id': id,
  'status': status,
  'revision': revision,
  'error': error,
  'card': {
    'title': title,
    'icon': icon,
    'summary': summary,
    'amount': amount == null ? null : egp(amount),
    'sign': sign,
    'is_danger': isDanger,
    'button': button,
    'done': done,
    'note': note,
    'rows': rows,
    'link': link,
  },
};

Json rowJson(String label, String type, Object? value, {Object? was}) => {
  'label': label,
  'type': type,
  'value': value,
  'was': was,
};

/// `AssistantMessage`.
Json messageJson(
  String id, {
  bool isMine = false,
  String content = '',
  bool hasPhoto = false,
  Json? figure,
  List<String> suggestions = const [],
  String status = 'done',
  String? error,
  List<Json> actions = const [],
}) => {
  'id': id,
  'role': isMine ? 'user' : 'assistant',
  'content': content,
  'has_photo': hasPhoto,
  'figure': figure,
  'suggestions': suggestions,
  'status': status,
  'error': error,
  'actions': actions,
  'created_at': '2026-12-22T10:00:00Z',
};

Json chatJson({String id = 'C1', String title = 'Internet', List<Json>? messages}) => {
  'id': id,
  'title': title,
  'last_message_at': '2026-12-22T10:00:00Z',
  'messages': ?messages,
};

/// `AssistantInsight`.
Json insightJson({String month = '2026-12', String status = 'none', String? error, List<Json> points = const []}) => {
  'month': month,
  'status': status,
  'error': error,
  'headline': status == 'done' ? 'You kept more than you spent.' : null,
  'points': points,
  'written_at': status == 'done' ? '2026-12-22T10:00:00Z' : null,
};

/// The routes of assistant.yaml with one chat. Claude answers [answer] the second time somebody asks.
class FakeAssistant {
  FakeAssistant(this.api) {
    api
      ..on('POST /assistant/conversations', _written)
      ..on('POST /assistant/conversations/C1/messages', _written)
      ..on('GET /assistant/conversations/C1', (_) => _asked())
      ..json('GET /assistant/conversations', {
        'data': [chatJson()],
        'meta': {'next_cursor': null},
      })
      ..on('POST /assistant/actions/A1/confirm', (_) => _decided('done'))
      ..on('POST /assistant/actions/A1/dismiss', (_) => _decided('dismissed'))
      ..json('GET /assistant/insights', {'data': insightJson()});
  }

  final FakeApi api;
  final messages = <Json>[];

  /// What Claude says to the next message.
  Json answer = messageJson('', content: 'Done.');

  /// How often it is still thinking when somebody asks.
  int thinks = 1;
  int _left = 0;

  /// What was written so far, by hand.
  void put(List<Json> all) => messages
    ..clear()
    ..addAll(all);

  http.Response _written(http.Request request) {
    final isPhoto = request.headers['content-type']!.startsWith('multipart/');
    final text = isPhoto
        ? RegExp(r'name="text"\r\n(?:.*\r\n)*?\r\n(.*)\r\n').firstMatch(latin1.decode(request.bodyBytes))?.group(1) ??
              ''
        : (jsonDecode(request.body) as Json)['text'] as String;
    messages
      ..add(messageJson('M${messages.length + 1}', isMine: true, content: text, hasPhoto: isPhoto))
      ..add(messageJson('M${messages.length + 2}', status: 'thinking'));
    _left = thinks;
    return _show();
  }

  http.Response _asked() {
    if (messages.lastOrNull?['status'] == 'thinking' && _left-- <= 0) {
      messages.last = {...answer, 'id': messages.last['id']};
    }
    return _show();
  }

  http.Response _show() => FakeApi.jsonResponse({'data': chatJson(messages: messages)});

  http.Response _decided(String status) {
    for (final message in messages) {
      final actions = message['actions'] as List<Json>;
      final at = actions.indexWhere((action) => action['id'] == 'A1');
      if (at < 0) continue;
      final decided = {...actions[at], 'status': status};
      message['actions'] = [...actions]..[at] = decided;
      return FakeApi.jsonResponse({'data': decided});
    }
    return FakeApi.error(404, 'not_found', 'Not found.');
  }
}

/// The phone's camera and photos.
class FakePhotos implements ChatPhotos {
  FakePhotos({this.photo, this.problem});

  ChatPhoto? photo;
  PhotoProblem? problem;
  final asked = <PhotoOrigin>[];

  @override
  Future<ChatPhoto?> pick(PhotoOrigin origin) async {
    asked.add(origin);
    if (problem case final problem?) throw PhotoFailure(problem);
    return photo;
  }
}

/// A picture of one pixel.
final onePixel = base64Decode(
  'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==',
);

final box = find.byKey(const Key('claude-text'));

/// The app with the assistant as its second tab and on the home screen.
class AssistantHarness extends AiHarness {
  AssistantHarness({
    super.language,
    super.speech,
    this.photos,
    bool available = true,
    bool agreed = true,
    bool isOffered = true,
    List<String> permissions = const ['assistant.view', 'transactions.view', 'transactions.create'],
    List<Map<String, dynamic>>? widgets,
  }) : super(
         features: [contactsFeature, transactionsFeature, accountsFeature, aiFeature, assistantFeature],
         overrides: [chatPhotosProvider.overrideWithValue(photos)],
       ) {
    claude = FakeClaude(api, available: available, agreed: agreed);
    assistant = FakeAssistant(api);
    api.json(
      'GET /me/capabilities',
      capabilitiesJson(
        permissions: permissions,
        nav: [
          {'key': 'dashboard', 'route': '/app', 'icon': 'home'},
          if (isOffered) {'key': 'assistant', 'route': '/app/assistant', 'icon': 'message-circle'},
        ],
        widgets: isOffered ? widgets ?? const [] : const [],
      ),
    );
  }

  final FakePhotos? photos;
  late final FakeClaude claude;
  late final FakeAssistant assistant;

  Future<void> open(WidgetTester tester, {bool small = false}) async {
    standStill(tester);
    await pump(tester, small: small);
    await tab(tester, 'assistant');
  }

  Future<void> tab(WidgetTester tester, String key) async {
    await tester.tap(find.byKey(Key('nav-$key')).first);
    await tester.pumpAndSettle();
  }

  /// Opens the chat C1 of before, with [messages].
  Future<void> openEarlier(WidgetTester tester, List<Json> messages, {bool small = false}) async {
    assistant.put(messages);
    await open(tester, small: small);
    await tester.tap(find.byKey(const Key('earlier-chats')));
    await tester.pumpAndSettle();
    await tester.tap(find.byKey(const Key('chat-C1')));
    await tester.pumpAndSettle();
  }

  int get asked => api.sent('GET /assistant/conversations/C1').length;
}

Future<void> write(WidgetTester tester, String words) async {
  await tester.enterText(box, words);
  await send(tester);
}

Future<void> send(WidgetTester tester) async {
  await tester.tap(find.byKey(const Key('claude-send')));
  await tester.pumpAndSettle();
}

/// Lets the app ask once or more whether Claude is done.
Future<void> askAgain(WidgetTester tester, {int times = 1}) async {
  for (var i = 0; i < times; i++) {
    await tester.pump(const Duration(milliseconds: 1100));
    await tester.pumpAndSettle();
  }
}

String boxText(WidgetTester tester) => tester.widget<TextField>(box).controller!.text;

Finder key(String name) => find.byKey(Key(name));

final pictureResponse = http.Response.bytes(onePixel, 200, headers: {'content-type': 'image/png'});
