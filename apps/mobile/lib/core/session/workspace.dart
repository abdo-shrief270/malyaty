import '../api/json.dart';

/// A role as it appears on a workspace or a member (`RoleSummary` in packages/contracts/openapi/tenancy.yaml). The key is for
/// display only: rights come from the permission keys in the capabilities.
class RoleSummary {
  const RoleSummary({required this.id, required this.key, required this.name, required this.isSystem});

  factory RoleSummary.fromJson(Json json) => RoleSummary(
    id: asString(json['id']),
    key: asString(json['key']),
    name: asString(json['name']),
    isSystem: asBool(json['is_system']),
  );

  final String id;
  final String key;
  final String name;
  final bool isSystem;

  Json toJson() => {'id': id, 'key': key, 'name': name, 'is_system': isSystem};
}

/// A workspace the user is an active member of (`Workspace` in the contract).
class Workspace {
  const Workspace({
    required this.id,
    required this.type,
    required this.persona,
    required this.name,
    required this.ownerId,
    required this.baseCurrency,
    required this.country,
    required this.timezone,
    required this.locale,
    required this.role,
  });

  factory Workspace.fromJson(Json json) => Workspace(
    id: asString(json['id']),
    type: asString(json['type'], 'personal'),
    // What an older version of the app kept on the phone does not have it.
    persona: asString(json['persona'], json['type'] == 'business' ? 'business' : 'essentials'),
    name: asString(json['name']),
    ownerId: asString(json['owner_id']),
    baseCurrency: asString(json['base_currency']),
    country: asString(json['country']),
    timezone: asString(json['timezone']),
    locale: asString(json['locale'], 'ar'),
    role: RoleSummary.fromJson(asJson(json['role'])),
  );

  final String id;

  /// `personal` or `business`.
  final String type;

  /// Who it is for: `essentials` (personal money), `freelancer` or `business`. It decides what a workspace starts with
  /// and what its home page puts first, never what somebody may do.
  final String persona;
  final String name;
  final String ownerId;
  final String baseCurrency;
  final String country;
  final String timezone;
  final String locale;

  /// The user's own role in it.
  final RoleSummary role;

  Json toJson() => {
    'id': id,
    'type': type,
    'persona': persona,
    'name': name,
    'owner_id': ownerId,
    'base_currency': baseCurrency,
    'country': country,
    'timezone': timezone,
    'locale': locale,
    'role': role.toJson(),
  };
}
