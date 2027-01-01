import 'dart:typed_data';

import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../core/api/api_client.dart';
import '../../../core/api/idempotency_key.dart';
import '../../../core/api/json.dart';
import '../../../core/session/session_providers.dart';
import '../domain/chat_photo.dart';
import '../domain/conversation.dart';
import '../domain/insight.dart';

/// The routes of packages/contracts/openapi/assistant.yaml.
class AssistantApi {
  const AssistantApi(this._api);

  final ApiClient _api;

  static const _chats = '/assistant/conversations';
  static const _insights = '/assistant/insights';

  /// The member's own chats without their messages, the last used first.
  Future<({List<Conversation> chats, String? nextCursor})> chats({String? cursor}) async {
    final json = await _api.get(_chats, query: {'limit': '25', 'cursor': cursor});
    return (
      chats: asJsonList(json['data']).map(Conversation.fromJson).toList(),
      nextCursor: asStringOrNull(asJson(json['meta'])['next_cursor']),
    );
  }

  Future<Conversation> chat(String id) async => Conversation.fromJson(_data(await _api.get('$_chats/$id')));

  Future<void> delete(String id) => _api.delete('$_chats/$id');

  /// Writes in the chat [id], or starts one. The answer has the text and an empty message of Claude.
  Future<Conversation> send({String? id, required String text, ChatPhoto? photo, required IdempotencyKey once}) async {
    final path = id == null ? _chats : '$_chats/$id/messages';
    return Conversation.fromJson(
      _data(
        photo == null
            ? await _api.post(path, body: {'text': text}, idempotency: once)
            : await _api.upload(
                path,
                files: [UploadFile.bytes(photo.bytes, name: 'photo.jpg', field: 'photo')],
                fields: {if (text.isNotEmpty) 'text': text},
                idempotency: once,
              ),
      ),
    );
  }

  /// The photo the member sent with a message.
  Future<Uint8List> photo(String messageId) async =>
      (await _api.download('/assistant/messages/$messageId/photo')).bytes;

  /// Does what the card says. Only for a tap of the member on the card they see, which [revision] names.
  Future<AssistantAction> confirm(String id, {required int revision}) =>
      _decide(id, 'confirm', body: {'revision': revision});

  Future<AssistantAction> dismiss(String id) => _decide(id, 'dismiss');

  Future<AssistantAction> _decide(String id, String answer, {Json? body}) async =>
      AssistantAction.fromJson(_data(await _api.post('/assistant/actions/$id/$answer', body: body)));

  /// What is written about a month. Without [month] it is the one worth looking at today. Asks Claude nothing.
  Future<Insight> insight([String? month]) async =>
      Insight.fromJson(_data(await _api.get(_insights, query: {'month': month})));

  /// Has Claude look at [month], for one message of the plan.
  Future<Insight> askInsight(String month) async =>
      Insight.fromJson(_data(await _api.post(_insights, body: {'month': month})));

  /// Tells us that Claude wrote something offensive or wrong. Its words go along.
  Future<void> report(Reported about, {required ReportReason reason, String note = ''}) => _api.post(
    '/assistant/reports',
    body: {
      'message_id': ?about.messageId,
      'month': ?about.month,
      'reason': reason.name,
      if (note.isNotEmpty) 'note': note,
    },
  );

  static Json _data(Json json) => asJson(json['data']);
}

final assistantApiProvider = Provider<AssistantApi>((ref) => AssistantApi(ref.watch(apiClientProvider)));
