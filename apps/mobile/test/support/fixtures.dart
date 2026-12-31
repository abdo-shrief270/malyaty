/// Answers of the API in the shapes of packages/contracts/openapi and packages/contracts/schemas.
library;

Map<String, dynamic> userJson({
  String id = '01USER',
  String name = 'Sara Adel',
  String locale = 'ar',
  bool verified = true,
  bool twoFactor = false,
  String? lastWorkspaceId,
}) => {
  'id': id,
  'name': name,
  'email': 'sara@example.com',
  'phone': null,
  'locale': locale,
  'display_currency': 'EGP',
  'timezone': 'Africa/Cairo',
  'email_verified': verified,
  'two_factor_enabled': twoFactor,
  'last_workspace_id': lastWorkspaceId,
  'created_at': '2026-12-01T10:00:00Z',
};

Map<String, dynamic> authResultJson({String token = 'device-token', Map<String, dynamic>? user}) => {
  'data': {'two_factor_required': false, 'challenge': null, 'user': user ?? userJson(), 'token': token, 'device': null},
};

const challengeJson = {
  'data': {'two_factor_required': true, 'challenge': 'challenge-1', 'user': null, 'token': null, 'device': null},
};

Map<String, dynamic> roleSummaryJson([String key = 'owner', String name = 'Owner']) => {
  'id': '01ROLE$key',
  'key': key,
  'name': name,
  'is_system': key != 'accountant',
};

Map<String, dynamic> workspaceJson({
  String id = '01WSHOME',
  String type = 'personal',
  String? persona,
  String name = 'My account',
  String role = 'owner',
}) => {
  'id': id,
  'type': type,
  'persona': persona ?? (type == 'business' ? 'business' : 'essentials'),
  'name': name,
  'owner_id': '01USER',
  'base_currency': 'EGP',
  'country': 'EG',
  'timezone': 'Africa/Cairo',
  'locale': 'ar',
  'role': roleSummaryJson(role, 'Owner'),
  'created_at': '2026-12-01T10:00:00Z',
};

const ownerPermissions = [
  'tenancy.view',
  'tenancy.manage',
  'tenancy.delete',
  'entitlements.view',
  'entitlements.manage',
];

const memberPermissions = ['tenancy.view', 'entitlements.view'];

/// The real state today: no feature module exists, so every list is empty.
Map<String, dynamic> capabilitiesJson({
  String workspaceId = '01WSHOME',
  List<String> permissions = ownerPermissions,
  List<Map<String, dynamic>> nav = const [],
  List<Map<String, dynamic>> navMore = const [],
  List<Map<String, dynamic>> widgets = const [],
  List<String> quickActions = const [],
}) => {
  'workspace': {'id': workspaceId, 'type': 'personal', 'base_currency': 'EGP', 'budget_mode': 'none'},
  'role': 'owner',
  'permissions': permissions,
  'modules': <String, dynamic>{},
  'nav': nav,
  'nav_more': navMore,
  'widgets': widgets,
  'quick_actions': quickActions,
  'fields': <String, dynamic>{},
  'limits': <String, dynamic>{},
};

/// What a workspace with feature modules will look like, with a key of each kind the app does not know.
Map<String, dynamic> fullCapabilitiesJson({String workspaceId = '01WSHOME'}) => capabilitiesJson(
  workspaceId: workspaceId,
  nav: [
    {'key': 'dashboard', 'route': '/app', 'icon': 'home'},
    {'key': 'transactions', 'route': '/app/transactions', 'icon': 'list'},
    {'key': 'from_the_future', 'route': '/app/future', 'icon': 'rocket'},
    {'key': 'commitments', 'route': '/app/commitments', 'icon': 'calendar'},
    {'key': 'budgets', 'route': '/app/budgets', 'icon': 'chart-no-axes-column'},
    {'key': 'clients', 'route': '/app/clients', 'icon': 'users'},
  ],
  navMore: [
    {'key': 'zakat', 'module': 'zakat'},
  ],
  widgets: [
    {'key': 'safe_to_spend', 'size': 'lg'},
    {'key': 'balance', 'size': 'sm'},
    {'key': 'due', 'size': 'sm'},
    {'key': 'unknown_widget', 'size': 'lg'},
    {'key': 'upcoming', 'size': 'lg'},
  ],
  quickActions: ['transaction.expense', 'transaction.income', 'unknown.action', 'transaction.transfer'],
);

Map<String, dynamic> memberJson({
  required String id,
  required String name,
  String role = 'member',
  String roleName = 'Member',
  String status = 'active',
  bool isMe = false,
}) => {
  'id': id,
  'user': status == 'invited' ? null : {'id': 'U$id', 'name': name, 'email': '$id@example.com'},
  'invited_email': status == 'invited' ? '$id@example.com' : null,
  'role': roleSummaryJson(role, roleName),
  'status': status,
  'is_me': isMe,
  'invite_expires_at': status == 'invited' ? '2026-12-29T10:00:00Z' : null,
  'joined_at': null,
};

Map<String, dynamic> membersJson() => {
  'data': [
    memberJson(id: 'm3', name: 'Karim', status: 'invited', role: 'viewer', roleName: 'Viewer'),
    memberJson(id: 'm2', name: 'Kholoud Abdelrahman Mostafa Elsayed'),
    memberJson(id: 'm1', name: 'Sara Adel', role: 'owner', roleName: 'Owner', isMe: true),
  ],
  'meta': {'next_cursor': null},
};

Map<String, dynamic> roleJson(String key, String name, List<String> permissions, {bool system = true}) => {
  'id': '01ROLE$key',
  'key': key,
  'name': name,
  'is_system': system,
  'permissions': permissions,
};

Map<String, dynamic> rolesJson() => {
  'data': [
    roleJson('owner', 'Owner', ownerPermissions),
    roleJson('admin', 'Admin', ownerPermissions.where((p) => p != 'tenancy.delete').toList()),
    roleJson('member', 'Member', memberPermissions),
    roleJson('viewer', 'Viewer', memberPermissions),
    roleJson('accountant', 'Accountant', const ['tenancy.view'], system: false),
  ],
};

Map<String, dynamic> permissionsJson() => {
  'data': [
    for (final key in ownerPermissions)
      {
        'key': key,
        'module': key.split('.').first,
        'action': key.split('.').last,
        'owner_only': key == 'tenancy.delete',
      },
  ],
};

Map<String, dynamic> moduleJson(
  String key, {
  bool core = false,
  bool enabled = false,
  bool hidden = false,
  String? state,
  String? reason,
  List<String> requires = const [],
  List<String> requiredBy = const [],
}) => {
  'key': key,
  'core': core,
  'requires': requires,
  'required_by': requiredBy,
  'workspace_types': ['personal', 'business'],
  'state': state ?? (hidden ? 'hidden' : (enabled ? 'enabled' : 'available')),
  'reason': reason,
  'enabled': enabled,
  'enabled_via': enabled ? 'manual' : null,
  'hidden': hidden,
};

Map<String, dynamic> modulesJson() => {
  'data': [
    moduleJson('accounts', core: true, enabled: true),
    moduleJson('scheduled', enabled: true, requiredBy: ['forecast']),
    moduleJson('forecast', enabled: true, requires: ['scheduled']),
    moduleJson('goals'),
    moduleJson('credit_cards', requires: ['scheduled']),
    moduleJson('custody', state: 'unavailable', reason: 'workspace_type'),
    moduleJson('brand_new_module'),
  ],
};
