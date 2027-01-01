import '../../../core/api/json.dart';

/// Which text the user of this app agrees to: the `consent_version` of the API that the words `claude.consent.*` belong
/// to. The words live in the app and the version on the server, so an old app can meet a newer version: its user would
/// agree to something they never read. Raise it together with the words.
const claudeTextVersion = 2;

/// `AiConsent` of packages/contracts/openapi/ai.yaml: whether Claude can be used here, and whether this user agreed that it
/// reads what they write.
class AiConsent {
  const AiConsent({
    this.isAvailable = false,
    this.hasAgreed = false,
    this.agreedBefore = false,
    this.agreedAt,
    this.version = claudeTextVersion,
  });

  factory AiConsent.fromJson(Json json) => AiConsent(
    isAvailable: asBool(json['is_available']),
    hasAgreed: asBool(json['has_agreed']),
    agreedBefore: asBool(json['agreed_before']),
    agreedAt: asDateTime(json['agreed_at']),
    version: asInt(json['version'], claudeTextVersion),
  );

  /// False when the server has no key for Claude: nothing that needs it is offered then.
  final bool isAvailable;

  /// To the text of now.
  final bool hasAgreed;

  /// To an older text, and not to that of now. Their chats are still there.
  final bool agreedBefore;
  final DateTime? agreedAt;

  /// Of the text of now.
  final int version;

  /// Whether the words in this app are the ones to agree to.
  bool get isTextKnown => version == claudeTextVersion;

  AiConsent get withoutAgreement => AiConsent(isAvailable: isAvailable, version: version);
}
