import '../api/json.dart';

/// The signed-in user (`User` in packages/contracts/openapi/auth.yaml).
class User {
  const User({
    required this.id,
    required this.name,
    required this.email,
    this.phone,
    required this.locale,
    required this.displayCurrency,
    required this.timezone,
    required this.emailVerified,
    required this.twoFactorEnabled,
    this.lastWorkspaceId,
  });

  factory User.fromJson(Json json) => User(
    id: asString(json['id']),
    name: asString(json['name']),
    email: asString(json['email']),
    phone: asStringOrNull(json['phone']),
    locale: asString(json['locale'], 'ar'),
    displayCurrency: asString(json['display_currency'], 'EGP'),
    timezone: asString(json['timezone'], 'Africa/Cairo'),
    emailVerified: asBool(json['email_verified']),
    twoFactorEnabled: asBool(json['two_factor_enabled']),
    lastWorkspaceId: asStringOrNull(json['last_workspace_id']),
  );

  final String id;
  final String name;
  final String email;
  final String? phone;
  final String locale;
  final String displayCurrency;
  final String timezone;
  final bool emailVerified;
  final bool twoFactorEnabled;
  final String? lastWorkspaceId;

  /// The first word of the name, for the greeting.
  String get firstName => name.trim().split(RegExp(r'\s+')).first;

  Json toJson() => {
    'id': id,
    'name': name,
    'email': email,
    'phone': phone,
    'locale': locale,
    'display_currency': displayCurrency,
    'timezone': timezone,
    'email_verified': emailVerified,
    'two_factor_enabled': twoFactorEnabled,
    'last_workspace_id': lastWorkspaceId,
  };
}

/// A browser session or a mobile device that is signed in (`Device` in the contract).
class Device {
  const Device({
    required this.id,
    required this.platform,
    required this.name,
    required this.current,
    this.lastSeenAt,
    this.createdAt,
  });

  factory Device.fromJson(Json json) => Device(
    id: asString(json['id']),
    platform: asString(json['platform']),
    name: asString(json['name']),
    current: asBool(json['current']),
    lastSeenAt: asDateTime(json['last_seen_at']),
    createdAt: asDateTime(json['created_at']),
  );

  final String id;

  /// `web`, `android` or `ios`.
  final String platform;
  final String name;

  /// True for the device that asked.
  final bool current;
  final DateTime? lastSeenAt;
  final DateTime? createdAt;
}

/// The answer of `POST /auth/token`, `/auth/register` and `/auth/2fa/challenge` (`AuthResult` in the contract).
class AuthResult {
  const AuthResult({required this.twoFactorRequired, this.challenge, this.user, this.token});

  factory AuthResult.fromJson(Json json) => AuthResult(
    twoFactorRequired: asBool(json['two_factor_required']),
    challenge: asStringOrNull(json['challenge']),
    user: json['user'] is Map<String, dynamic> ? User.fromJson(asJson(json['user'])) : null,
    token: asStringOrNull(json['token']),
  );

  /// True when the password was right and the second factor is owed: then only [challenge] is set.
  final bool twoFactorRequired;
  final String? challenge;
  final User? user;

  /// The device token. Shown once; it goes to secure storage and nowhere else.
  final String? token;
}

/// What `POST /auth/2fa/enable` returns: shown until the first code confirms it, then never again.
class TwoFactorSetup {
  const TwoFactorSetup({required this.secret, required this.otpauthUrl});

  factory TwoFactorSetup.fromJson(Json json) =>
      TwoFactorSetup(secret: asString(json['secret']), otpauthUrl: asString(json['otpauth_url']));

  final String secret;
  final String otpauthUrl;
}
