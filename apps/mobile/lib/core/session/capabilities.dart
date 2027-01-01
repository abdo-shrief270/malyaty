import '../api/json.dart';

/// The answer of `GET /me/capabilities` (packages/contracts/schemas/capabilities.schema.json): the only source the app builds
/// navigation, the home screen, quick actions and optional form fields from (CLAUDE.md rule 6). The app renders
/// what it is given and ignores keys it does not know.
class Capabilities {
  const Capabilities({
    required this.workspaceId,
    required this.workspaceType,
    required this.baseCurrency,
    required this.budgetMode,
    required this.role,
    required this.permissions,
    required this.modules,
    required this.nav,
    required this.navMore,
    required this.widgets,
    required this.quickActions,
    required this.fields,
    required this.limits,
    this.fromCache = false,
  });

  factory Capabilities.fromJson(Json json, {bool fromCache = false}) {
    final workspace = asJson(json['workspace']);
    return Capabilities(
      workspaceId: asString(workspace['id']),
      workspaceType: asString(workspace['type'], 'personal'),
      baseCurrency: asString(workspace['base_currency']),
      budgetMode: asString(workspace['budget_mode'], 'none'),
      role: asString(json['role']),
      permissions: asStringList(json['permissions']).toSet(),
      modules: {
        for (final entry in asJson(json['modules']).entries)
          entry.key: ModuleAvailability(
            state: asString(asJson(entry.value)['state']),
            reason: asStringOrNull(asJson(entry.value)['reason']),
          ),
      },
      nav: [
        for (final entry in asJsonList(json['nav']))
          NavEntry(key: asString(entry['key']), route: asString(entry['route']), icon: asString(entry['icon'])),
      ],
      navMore: [
        for (final entry in asJsonList(json['nav_more']))
          NavMoreEntry(key: asString(entry['key']), module: asString(entry['module'])),
      ],
      widgets: [
        for (final entry in asJsonList(json['widgets']))
          WidgetEntry(key: asString(entry['key']), size: asString(entry['size'])),
      ],
      quickActions: asStringList(json['quick_actions']),
      fields: {
        for (final entry in asJson(json['fields']).entries)
          if (entry.value is bool) entry.key: entry.value as bool,
      },
      limits: {
        for (final entry in asJson(json['limits']).entries)
          entry.key: UsageLimit(
            used: asInt(asJson(entry.value)['used']),
            limit: asIntOrNull(asJson(entry.value)['limit']),
            period: asStringOrNull(asJson(entry.value)['period']),
          ),
      },
      fromCache: fromCache,
    );
  }

  final String workspaceId;
  final String workspaceType;
  final String baseCurrency;
  final String budgetMode;

  /// The key of the member's role. For display only: decide by [can].
  final String role;
  final Set<String> permissions;
  final Map<String, ModuleAvailability> modules;

  /// The navigation, in order.
  final List<NavEntry> nav;

  /// Entries of modules that are off but could be switched on, for the faded part of "More".
  final List<NavMoreEntry> navMore;

  /// The home screen, in the member's order, without the widgets they hid.
  final List<WidgetEntry> widgets;
  final List<String> quickActions;
  final Map<String, bool> fields;
  final Map<String, UsageLimit> limits;

  /// True when this is the last answer the device saw, shown because the API could not be reached. Display only.
  final bool fromCache;

  /// Whether the member holds [permission] (`<module>.<action>`) and its module is on in the workspace. A role keeps the
  /// permissions of a module that is switched off, but the API refuses its routes then (`module_disabled`). A module the
  /// member only hid for themselves still works. Controls are shown or hidden by this, never by the role's name.
  bool can(String permission) {
    if (!permissions.contains(permission)) return false;
    final state = modules[permission.split('.').first]?.state;
    return state != 'available' && state != 'unavailable';
  }

  /// Whether [module] is switched off in the workspace. Not one that only the member's role keeps away, nor one that the
  /// API does not name.
  bool isOff(String module) => switch (modules[module]) {
    ModuleAvailability(state: 'available') => true,
    ModuleAvailability(state: 'unavailable', :final reason) => reason != 'role',
    _ => false,
  };

  /// Whether the optional form field [key] (such as `transaction.project`) is on.
  bool field(String key) => fields[key] ?? false;
}

class ModuleAvailability {
  const ModuleAvailability({required this.state, this.reason});

  /// `enabled`, `available`, `hidden` or `unavailable`.
  final String state;

  /// Only with `unavailable`: `plan`, `workspace_type` or `role`.
  final String? reason;
}

class NavEntry {
  const NavEntry({required this.key, required this.route, required this.icon});

  final String key;
  final String route;

  /// The name of an icon of the shared outline set, such as `credit-card`.
  final String icon;
}

class NavMoreEntry {
  const NavMoreEntry({required this.key, required this.module});

  final String key;
  final String module;
}

class WidgetEntry {
  const WidgetEntry({required this.key, required this.size});

  final String key;

  /// `sm` is half the width of the screen; every other size takes the full width.
  final String size;
}

class UsageLimit {
  const UsageLimit({required this.used, this.limit, this.period});

  final int used;

  /// Null when the plan does not limit the metric.
  final int? limit;
  final String? period;
}
