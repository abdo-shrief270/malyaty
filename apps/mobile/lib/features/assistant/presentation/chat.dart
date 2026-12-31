import 'dart:async';

import 'package:flutter/foundation.dart';

import '../../../core/api/api_failure.dart';
import '../../../core/api/idempotency_key.dart';
import '../data/assistant_api.dart';
import '../domain/chat_photo.dart';
import '../domain/conversation.dart';
import 'waiting.dart';

/// What the member sends: words, a photo, or both.
typedef Outgoing = ({String text, ChatPhoto? photo});

/// One chat on one screen. A text is sent, and the chat is asked for again until the answer is there. Claude only prepares:
/// [confirm] is what does something, and is called for a tap on the card alone.
class Chat extends ChangeNotifier {
  Chat(this._api, {required this._onConsentNeeded, required this._onRecordsChanged});

  final AssistantApi _api;

  /// The API says that the member has not agreed that Claude reads what they write.
  final void Function() _onConsentNeeded;

  /// Something was saved, or may have been: what the other screens show is old.
  final void Function() _onRecordsChanged;

  final _once = IdempotencyKey();
  ChatPhoto? _lastPhoto;

  Conversation? _chat;
  Conversation? get chat => _chat;

  /// The chat that is being opened, or could not be: see [loadError].
  String? _wantedId;
  bool _isLoading = false;
  bool get isLoading => _isLoading;
  ApiFailure? _loadError;
  ApiFailure? get loadError => _loadError;

  /// On its way, and shown at once.
  Outgoing? _sending;
  Outgoing? get sending => _sending;

  /// Why the last one was not sent.
  ApiFailure? _failure;
  ApiFailure? get failure => _failure;

  /// Nothing more can be written in this one: it is full, or it was deleted on another device.
  bool _isOver = false;
  bool get isOver => _isOver;

  /// The plan has no messages left this month. [resetsOn] is when they start again, if the API said it.
  QuotaExceededFailure? _usedUp;
  bool get isUsedUp => _usedUp != null;
  String? get resetsOn => _usedUp?.resetsOn;

  /// What is on the screen may be old, and could not be loaded again. No card can be approved then: it may say something
  /// else by now.
  bool _isLost = false;
  bool get isLost => _isLost;

  /// The id of the card that is being decided.
  String? _deciding;
  String? get deciding => _deciding;

  /// What to say on a card, by its id.
  final _cardFailures = <String, ApiFailure>{};
  ApiFailure? cardFailure(String id) => _cardFailures[id];

  /// The photos of this chat, by the id of their message. They go with the screen.
  final _photos = <String, Future<Uint8List>>{};

  late final _waiting = Waiting(ask: _lookForAnswer, onLost: _lost);

  /// Goes up with every chat that is opened: only the answers for the present one are shown.
  int _opened = 0;
  bool _isDisposed = false;

  bool get isThinking => _sending != null || (_chat?.isThinking ?? false);

  /// Whether somebody looks at it. Nothing is asked for otherwise.
  set isWatched(bool value) => _waiting.isWatched = value;

  @override
  void dispose() {
    _isDisposed = true;
    _opened++;
    _waiting.stop();
    super.dispose();
  }

  void _tell() {
    if (!_isDisposed) notifyListeners();
  }

  // Which chat ---------------------------------------------------------------------------------------------------

  /// A new one: nothing is there until something is sent.
  void clear() {
    _opened++;
    _waiting.stop();
    _chat = null;
    _wantedId = null;
    _isLoading = false;
    _loadError = null;
    _sending = null;
    _failure = null;
    _isOver = false;
    _usedUp = null;
    _isLost = false;
    _cardFailures.clear();
    _photos.clear();
    _tell();
  }

  Future<void> open(String id) async {
    clear();
    _wantedId = id;
    _isLoading = true;
    _tell();
    final asOf = _opened;
    try {
      final found = await _api.chat(id);
      if (asOf != _opened) return;
      _show(found);
    } on ApiFailure catch (failure) {
      if (asOf != _opened) return;
      _loadError = failure;
    }
    _isLoading = false;
    _tell();
  }

  /// Opens the one again that could not be loaded.
  Future<void> retry() async {
    if (_wantedId case final id?) await open(id);
  }

  void _show(Conversation next) {
    _chat = next;
    _isLost = false;
    next.isThinking ? _waiting.start() : _waiting.stop();
  }

  Future<bool> _lookForAnswer() async {
    final asOf = _opened;
    final id = _chat?.id;
    if (id == null) return true;
    final next = await _api.chat(id);
    if (asOf != _opened) return true;
    _chat = next;
    _tell();
    return !next.isThinking;
  }

  void _lost() {
    _isLost = true;
    _tell();
  }

  /// Loads the chat as it is now, without taking it off the screen.
  Future<void> refresh() async {
    final asOf = _opened;
    final id = _chat?.id;
    if (id == null) return;
    try {
      final found = await _api.chat(id);
      if (asOf != _opened) return;
      _show(found);
      _tell();
    } on NotFoundFailure catch (failure) {
      if (asOf != _opened) return;
      _failure = failure;
      _isOver = true;
      _lost();
    } on ApiFailure {
      if (asOf == _opened) _lost();
    }
  }

  // Writing ------------------------------------------------------------------------------------------------------

  /// False when it was not sent: it is still the member's to send.
  Future<bool> send(Outgoing what) async {
    if (isThinking) return false;
    final asOf = _opened;
    if (what.photo != _lastPhoto) _once.renew();
    _lastPhoto = what.photo;
    _sending = what;
    _failure = null;
    _tell();
    try {
      final next = await _api.send(id: _chat?.id, text: what.text, photo: what.photo, once: _once);
      if (asOf != _opened) return true;
      if (what.photo case final photo?) {
        // It is here already: no need to load it for its message.
        final mine = next.messages.lastWhere((message) => message.isMine, orElse: () => next.messages.first);
        if (mine.hasPhoto) _photos[mine.id] = Future.value(photo.bytes);
      }
      _sending = null;
      _show(next);
      _tell();
      return true;
    } on ApiFailure catch (failure) {
      if (asOf != _opened) return false;
      _sending = null;
      switch (failure) {
        case ForbiddenFailure(code: 'ai_consent_required'):
          _onConsentNeeded();
        case QuotaExceededFailure():
          _usedUp = failure;
        default:
          _failure = failure;
          _isOver = failure.code == 'conversation_full' || (failure is NotFoundFailure && _chat != null);
          // Another device wrote in it.
          if (failure.code == 'assistant_busy') unawaited(refresh());
      }
      _tell();
      return false;
    }
  }

  /// The photo of a message, loaded once.
  Future<Uint8List> photo(String messageId) => _photos[messageId] ??= _loadPhoto(messageId);

  Future<Uint8List> _loadPhoto(String messageId) async {
    try {
      return await _api.photo(messageId);
    } on ApiFailure {
      // Asked for again the next time.
      unawaited(_photos.remove(messageId));
      rethrow;
    }
  }

  // Cards --------------------------------------------------------------------------------------------------------

  Future<void> confirm(AssistantAction action) => _decide(action, isConfirmed: true);

  Future<void> dismiss(AssistantAction action) => _decide(action, isConfirmed: false);

  Future<void> _decide(AssistantAction action, {required bool isConfirmed}) async {
    if (_deciding != null || _isLost) return;
    final asOf = _opened;
    _deciding = action.id;
    _cardFailures.remove(action.id);
    _tell();
    try {
      final decided = await (isConfirmed
          ? _api.confirm(action.id, revision: action.revision)
          : _api.dismiss(action.id));
      if (asOf == _opened) _chat = _chat?.withAction(decided);
      // Also when the screen was left meanwhile.
      if (isConfirmed) _onRecordsChanged();
    } on ApiFailure catch (failure) {
      final isUnsure = failure is NetworkFailure || (failure is ServerFailure && failure.code != 'service_unavailable');
      if (isConfirmed && isUnsure) _onRecordsChanged();
      if (asOf == _opened) {
        _cardFailures[action.id] = failure;
        // The card says something else now, is closed, or may have been done.
        if (isUnsure || failure is ConflictFailure) await refresh();
      }
    }
    _deciding = null;
    _tell();
  }
}
