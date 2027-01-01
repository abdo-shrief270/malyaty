/// Why nothing, or nothing more, was heard.
enum SpeechProblem {
  /// The phone does not let the app use the microphone or its speech recognition.
  refused,

  /// This phone has no speech recognition, or not for this language.
  unavailable,

  /// It broke off: no connection, a call came in.
  failed,
}

class SpeechFailure implements Exception {
  const SpeechFailure(this.problem);

  final SpeechProblem problem;
}

/// Turns what somebody says into words, with the phone's own recognition. That needs native code, so it stands behind this
/// interface: `speechProvider` holds the one the app uses, and without one no microphone is offered. No sound reaches the
/// app, our API or Claude: only the words do.
abstract interface class Speech {
  /// Opens the microphone, after the phone asked for the permission the first time. Gives everything heard so far again and
  /// again, as it is understood, and ends by itself after a pause in speaking. Ends with a [SpeechFailure] when it cannot
  /// go on. Cancelling closes the microphone and drops what was not given yet.
  ///
  /// [language] is that of the app, `ar` or `en`.
  Stream<String> listen(String language);

  /// Closes the microphone. What was said until then still comes, and then the stream ends.
  Future<void> stop();
}
