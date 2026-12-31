import 'dart:io';

import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../core/api/api_failure.dart';
import '../../../core/session/session_providers.dart';
import '../data/ai_api.dart';
import '../data/phone_speech.dart';
import '../domain/ai_consent.dart';
import '../domain/speech.dart';

final _userIdProvider = Provider<String>((ref) => ref.watch(currentUserProvider)?.id ?? '');

/// Loads `GET /me/ai` for the signed-in user and changes the agreement.
class ClaudeLoader extends AsyncNotifier<Owned<AiConsent>> {
  @override
  Future<Owned<AiConsent>> build() async {
    final userId = ref.watch(_userIdProvider);
    final consent = userId.isEmpty ? const AiConsent() : await ref.read(aiApiProvider).show();
    return (owner: userId, value: consent);
  }

  /// The user agrees to the words this app shows (`ClaudeConsentCard`).
  Future<void> agree() => _change((api) => api.agree(claudeTextVersion));

  /// Takes the agreement back, which deletes every chat of the user with Claude.
  Future<void> withdraw() => _change((api) => api.withdraw());

  /// The API answered `403 ai_consent_required`: the user has not agreed, not to the text of now, or took it back on
  /// another device.
  void forget() {
    final now = state.value;
    if (now != null) state = AsyncData((owner: now.owner, value: now.value.withoutAgreement));
  }

  Future<void> _change(Future<AiConsent> Function(AiApi api) send) async {
    final owner = ref.read(_userIdProvider);
    try {
      final consent = await send(ref.read(aiApiProvider));
      if (ref.mounted && ref.read(_userIdProvider) == owner) state = AsyncData((owner: owner, value: consent));
    } on ApiFailure catch (failure) {
      // There is a newer text, or the answer was lost and it may have been done.
      if (ref.mounted && failure is! UnauthenticatedFailure) ref.invalidateSelf();
      rethrow;
    }
  }
}

final claudeLoaderProvider = AsyncNotifierProvider<ClaudeLoader, Owned<AiConsent>>(ClaudeLoader.new);

/// Whether Claude can be used here and whether this user agreed that it reads what they write: what every screen reads.
/// The last answer stays while it loads again, and another user's is never shown. Nothing is sent to Claude before
/// `hasAgreed`; the API holds to that by itself. Changes go through [claudeLoaderProvider].
final claudeProvider = Provider<AsyncValue<AiConsent>>((ref) {
  final loaded = ref.watch(claudeLoaderProvider);
  final last = loaded.value;
  if (last != null && last.owner == ref.watch(_userIdProvider)) return AsyncData(last.value);
  return loaded.hasError && !loaded.isLoading
      ? AsyncError(loaded.error!, loaded.stackTrace!)
      : const AsyncLoading<AiConsent>();
});

/// Whether to offer anything that needs Claude. False until the API said yes: everything has another way.
final claudeAvailableProvider = Provider<bool>((ref) => ref.watch(claudeProvider).value?.isAvailable ?? false);

/// Turns speech into words. Null where the app cannot: no microphone is offered then. Tests bring their own.
final speechProvider = Provider<Speech?>((ref) => Platform.isAndroid || Platform.isIOS ? PhoneSpeech() : null);
