import '../../../core/api/json.dart';
import '../../../core/session/workspace.dart';

/// The key of the system role that exactly one member holds: whose workspace it is. It tells whose row it is and which
/// role hands the workspace over; what the signed-in user may do comes from their permissions.
const ownerRoleKey = 'owner';

/// A member or an open invitation (`Member` in packages/contracts/openapi/tenancy.yaml).
class Member {
  const Member({
    required this.id,
    this.userName,
    this.userEmail,
    this.invitedEmail,
    required this.role,
    required this.status,
    required this.isMe,
    this.inviteExpiresAt,
  });

  factory Member.fromJson(Json json) {
    final user = json['user'] is Map<String, dynamic> ? asJson(json['user']) : null;
    return Member(
      id: asString(json['id']),
      userName: user == null ? null : asString(user['name']),
      userEmail: user == null ? null : asString(user['email']),
      invitedEmail: asStringOrNull(json['invited_email']),
      role: RoleSummary.fromJson(asJson(json['role'])),
      status: asString(json['status']),
      isMe: asBool(json['is_me']),
      inviteExpiresAt: asDateTime(json['invite_expires_at']),
    );
  }

  final String id;

  /// Null while the invitation is open.
  final String? userName;
  final String? userEmail;
  final String? invitedEmail;
  final RoleSummary role;

  /// `invited`, `active` or `suspended`.
  final String status;
  final bool isMe;
  final DateTime? inviteExpiresAt;

  bool get isInvitation => status == 'invited';

  /// The one the workspace belongs to. The API never changes, suspends or removes them (`422 owner_is_fixed`).
  bool get isOwner => role.isSystem && role.key == ownerRoleKey;

  String get displayName => userName ?? invitedEmail ?? userEmail ?? '';

  String get email => userEmail ?? invitedEmail ?? '';
}

/// One entry of the activity log (`Activity` in packages/contracts/openapi/tenancy.yaml).
class Activity {
  const Activity({
    required this.id,
    required this.bySystem,
    this.userName,
    required this.action,
    required this.viaSupport,
    this.createdAt,
  });

  factory Activity.fromJson(Json json) => Activity(
    id: asString(json['id']),
    bySystem: json['user'] == null,
    userName: asStringOrNull(asJson(json['user'])['name']),
    action: asString(json['action']),
    viaSupport: asBool(json['via_support']),
    createdAt: asDateTime(json['created_at']),
  );

  final String id;

  /// Nobody did it: the system.
  final bool bySystem;

  /// Null for the system, and for somebody whose account is gone.
  final String? userName;

  /// `<subject>.<verb in the past tense>`, such as `member.invited`.
  final String action;

  /// The product's support did it while signed in as the user. Absent in older answers, which means no.
  final bool viaSupport;
  final DateTime? createdAt;
}

/// A role with its permission keys (`Role` in the contract).
class Role {
  const Role({
    required this.id,
    required this.key,
    required this.name,
    required this.isSystem,
    required this.permissions,
  });

  factory Role.fromJson(Json json) => Role(
    id: asString(json['id']),
    key: asString(json['key']),
    name: asString(json['name']),
    isSystem: asBool(json['is_system']),
    permissions: asStringList(json['permissions']).toSet(),
  );

  final String id;
  final String key;
  final String name;
  final bool isSystem;
  final Set<String> permissions;

  /// Giving this one to a member hands the workspace over.
  bool get isOwner => isSystem && key == ownerRoleKey;
}

/// One permission key of `GET /permissions`.
class PermissionInfo {
  const PermissionInfo({required this.key, required this.module, required this.action, required this.ownerOnly});

  factory PermissionInfo.fromJson(Json json) => PermissionInfo(
    key: asString(json['key']),
    module: asString(json['module']),
    action: asString(json['action']),
    ownerOnly: asBool(json['owner_only']),
  );

  final String key;
  final String module;
  final String action;

  /// Held by the owner alone; a custom role cannot have it.
  final bool ownerOnly;
}

/// What an invitation link is for (`Invitation` in the contract).
class Invitation {
  const Invitation({
    required this.workspaceName,
    required this.workspaceType,
    this.invitedEmail,
    this.invitedBy,
    required this.roleName,
    this.expiresAt,
  });

  factory Invitation.fromJson(Json json) => Invitation(
    workspaceName: asString(asJson(json['workspace'])['name']),
    workspaceType: asString(asJson(json['workspace'])['type'], 'personal'),
    invitedEmail: asStringOrNull(json['invited_email']),
    invitedBy: asStringOrNull(json['invited_by']),
    roleName: asString(asJson(json['role'])['name']),
    expiresAt: asDateTime(json['expires_at']),
  );

  final String workspaceName;
  final String workspaceType;
  final String? invitedEmail;
  final String? invitedBy;
  final String roleName;
  final DateTime? expiresAt;
}

/// A feature module with its state for this member (`Module` in packages/contracts/openapi/entitlements.yaml).
class ModuleInfo {
  const ModuleInfo({
    required this.key,
    required this.core,
    required this.requires,
    required this.requiredBy,
    required this.state,
    this.reason,
    required this.enabled,
    required this.hidden,
  });

  factory ModuleInfo.fromJson(Json json) => ModuleInfo(
    key: asString(json['key']),
    core: asBool(json['core']),
    requires: asStringList(json['requires']),
    requiredBy: asStringList(json['required_by']),
    state: asString(json['state']),
    reason: asStringOrNull(json['reason']),
    enabled: asBool(json['enabled']),
    hidden: asBool(json['hidden']),
  );

  final String key;

  /// Always on; cannot be switched off or hidden.
  final bool core;
  final List<String> requires;

  /// Modules that are on and need this one.
  final List<String> requiredBy;

  /// `enabled`, `available`, `hidden` or `unavailable`.
  final String state;

  /// With `unavailable`: `plan`, `workspace_type` or `role`.
  final String? reason;

  /// On for the workspace.
  final bool enabled;

  /// This member hid it for themself.
  final bool hidden;
}

/// How the member arranged the app in this workspace (`UiPrefs` in the contract). `PUT /me/ui-prefs` replaces all of
/// it, so a change to one part sends the other parts back as they were.
class UiPrefs {
  const UiPrefs({
    this.hiddenModules = const [],
    this.dashboardOrder = const [],
    this.dashboardHidden = const [],
    this.navOrder = const [],
    this.quickActions = const [],
  });

  factory UiPrefs.fromJson(Json json) => UiPrefs(
    hiddenModules: asStringList(json['hidden_modules']),
    dashboardOrder: asStringList(asJson(json['dashboard_layout'])['order']),
    dashboardHidden: asStringList(asJson(json['dashboard_layout'])['hidden']),
    navOrder: asStringList(json['nav_order']),
    quickActions: asStringList(json['quick_actions']),
  );

  final List<String> hiddenModules;
  final List<String> dashboardOrder;
  final List<String> dashboardHidden;
  final List<String> navOrder;
  final List<String> quickActions;

  UiPrefs withHiddenModules(List<String> modules) => UiPrefs(
    hiddenModules: modules,
    dashboardOrder: dashboardOrder,
    dashboardHidden: dashboardHidden,
    navOrder: navOrder,
    quickActions: quickActions,
  );

  Json toJson() => {
    'hidden_modules': hiddenModules,
    'dashboard_layout': {'order': dashboardOrder, 'hidden': dashboardHidden},
    'nav_order': navOrder,
    'quick_actions': quickActions,
  };
}

/// Usage of one metric against the plan's limit (a row of `GET /usage`).
class UsageRow {
  const UsageRow({required this.metric, required this.used, this.limit, this.period, this.resetsOn});

  factory UsageRow.fromJson(Json json) => UsageRow(
    metric: asString(json['metric']),
    used: asInt(json['used']),
    limit: asIntOrNull(json['limit']),
    period: asStringOrNull(json['period']),
    resetsOn: asStringOrNull(json['resets_on']),
  );

  final String metric;
  final int used;

  /// Null when the plan does not limit the metric.
  final int? limit;
  final String? period;

  /// `YYYY-MM-DD`, or null for a metric that does not reset.
  final String? resetsOn;
}

class Usage {
  const Usage({required this.planName, required this.rows});

  final String planName;
  final List<UsageRow> rows;
}

/// The answer of `PATCH /modules/{key}`: the whole list again and the keys this call changed.
class ModuleSwitchResult {
  const ModuleSwitchResult({required this.modules, required this.changed});

  final List<ModuleInfo> modules;
  final List<String> changed;
}
