import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../core/api/api_client.dart';
import '../../../core/api/api_failure.dart';
import '../../../core/api/json.dart';
import '../../../core/session/session_providers.dart';
import 'settings_models.dart';

/// The workspace settings routes of packages/contracts/openapi/tenancy.yaml and entitlements.yaml: members, invitations,
/// roles, modules, UI preferences and usage.
class SettingsApi {
  const SettingsApi(this._api);

  final ApiClient _api;

  // Members ------------------------------------------------------------------------------------------------------

  /// Every member and open invitation, newest first. The list is paged by the API; a workspace has few members, so
  /// the pages are read to the end (with a ceiling, in case a cursor never ends).
  Future<List<Member>> members() async {
    final members = <Member>[];
    String? cursor;
    for (var page = 0; page < 20; page++) {
      final json = await _api.get('/members', query: {'limit': '100', 'cursor': cursor});
      members.addAll(asJsonList(json['data']).map(Member.fromJson));
      cursor = asStringOrNull(asJson(json['meta'])['next_cursor']);
      if (cursor == null) break;
    }
    return members;
  }

  Future<Member> invite({required String email, required String roleId}) async {
    final json = await _api.post('/members/invite', body: {'email': email, 'role_id': roleId});
    return Member.fromJson(asJson(json['data']));
  }

  /// Changes the role, or suspends (`suspended`) and restores (`active`) a member.
  Future<Member> updateMember(String id, {String? roleId, String? status}) async {
    final json = await _api.patch('/members/$id', body: {'role_id': ?roleId, 'status': ?status});
    return Member.fromJson(asJson(json['data']));
  }

  /// Removes a member, withdraws an invitation, or leaves (the caller's own row).
  Future<void> removeMember(String id) => _api.delete('/members/$id');

  /// Makes the active member [id] the owner; the caller becomes an admin. Needs `tenancy.delete`.
  Future<void> handOver(String id) async {
    final owner = (await roles()).firstWhere((role) => role.isOwner);
    await updateMember(id, roleId: owner.id);
  }

  // The activity log ------------------------------------------------------------------------------------------------

  /// One page, newest first, with the cursor of the next one. Needs `tenancy.manage`.
  Future<({List<Activity> entries, String? nextCursor})> activity({String? cursor}) async {
    final json = await _api.get('/activity', query: {'limit': '25', 'cursor': cursor});
    return (
      entries: asJsonList(json['data']).map(Activity.fromJson).toList(),
      nextCursor: asStringOrNull(asJson(json['meta'])['next_cursor']),
    );
  }

  // Invitations (user level: no workspace header) ------------------------------------------------------------------

  Future<Invitation> invitation(String token) async {
    final json = await _api.get('/invites/${Uri.encodeComponent(token)}', workspace: false);
    return Invitation.fromJson(asJson(json['data']));
  }

  /// Joins the workspace and returns it with the new member's role.
  Future<Workspace> acceptInvitation(String token) async {
    final json = await _api.post('/invites/${Uri.encodeComponent(token)}/accept', workspace: false);
    return Workspace.fromJson(asJson(json['data']));
  }

  // Roles --------------------------------------------------------------------------------------------------------

  Future<List<Role>> roles() async => asJsonList((await _api.get('/roles'))['data']).map(Role.fromJson).toList();

  Future<List<PermissionInfo>> permissions() async =>
      asJsonList((await _api.get('/permissions'))['data']).map(PermissionInfo.fromJson).toList();

  Future<Role> createRole({required String name, required List<String> permissions}) async {
    final json = await _api.post('/roles', body: {'name': name, 'permissions': permissions});
    return Role.fromJson(asJson(json['data']));
  }

  /// [permissions] replaces the whole list.
  Future<Role> updateRole(String id, {required String name, required List<String> permissions}) async {
    final json = await _api.patch('/roles/$id', body: {'name': name, 'permissions': permissions});
    return Role.fromJson(asJson(json['data']));
  }

  Future<void> deleteRole(String id) => _api.delete('/roles/$id');

  // Modules, UI preferences, usage -----------------------------------------------------------------------------------

  Future<List<ModuleInfo>> modules() async =>
      asJsonList((await _api.get('/modules'))['data']).map(ModuleInfo.fromJson).toList();

  Future<ModuleSwitchResult> switchModule(String key, {required bool enabled}) async {
    final json = await _api.patch('/modules/${Uri.encodeComponent(key)}', body: {'enabled': enabled});
    return ModuleSwitchResult(
      modules: asJsonList(json['data']).map(ModuleInfo.fromJson).toList(),
      changed: asStringList(asJson(json['meta'])['changed']),
    );
  }

  Future<UiPrefs> uiPrefs() async => UiPrefs.fromJson(asJson((await _api.get('/me/ui-prefs'))['data']));

  Future<UiPrefs> saveUiPrefs(UiPrefs prefs) async =>
      UiPrefs.fromJson(asJson((await _api.put('/me/ui-prefs', body: prefs.toJson()))['data']));

  Future<Usage> usage() async {
    final json = await _api.get('/usage');
    return Usage(
      planName: asString(asJson(asJson(json['meta'])['plan'])['name']),
      rows: asJsonList(json['data']).map(UsageRow.fromJson).toList(),
    );
  }
}

final settingsApiProvider = Provider<SettingsApi>((ref) => SettingsApi(ref.watch(apiClientProvider)));

// Each list belongs to the current workspace: switching workspace loads it again.

final membersProvider = FutureProvider.autoDispose<List<Member>>((ref) {
  ref.watch(currentWorkspaceIdProvider);
  return ref.watch(settingsApiProvider).members();
});

final rolesProvider = FutureProvider.autoDispose<List<Role>>((ref) {
  ref.watch(currentWorkspaceIdProvider);
  return ref.watch(settingsApiProvider).roles();
});

final permissionsProvider = FutureProvider.autoDispose<List<PermissionInfo>>((ref) {
  ref.watch(currentWorkspaceIdProvider);
  return ref.watch(settingsApiProvider).permissions();
});

final modulesProvider = FutureProvider.autoDispose<List<ModuleInfo>>((ref) {
  ref.watch(currentWorkspaceIdProvider);
  return ref.watch(settingsApiProvider).modules();
});

final usageProvider = FutureProvider.autoDispose<Usage>((ref) {
  ref.watch(currentWorkspaceIdProvider);
  return ref.watch(settingsApiProvider).usage();
});

/// What the activity screen has loaded so far.
class ActivityFeed {
  const ActivityFeed({required this.entries, this.nextCursor, this.loadingMore = false, this.moreError});

  final List<Activity> entries;

  /// Null on the last page.
  final String? nextCursor;
  final bool loadingMore;

  /// Why the next page did not come. The entries stay on the screen.
  final Object? moreError;
}

class ActivityLog extends AsyncNotifier<ActivityFeed> {
  @override
  Future<ActivityFeed> build() async {
    ref.watch(currentWorkspaceIdProvider);
    final page = await ref.watch(settingsApiProvider).activity();
    return ActivityFeed(entries: page.entries, nextCursor: page.nextCursor);
  }

  Future<void> loadMore() async {
    final feed = state.value;
    if (feed == null || feed.nextCursor == null || feed.loadingMore || state.isLoading) return;
    final loading = ActivityFeed(entries: feed.entries, nextCursor: feed.nextCursor, loadingMore: true);
    state = AsyncData(loading);
    ActivityFeed next;
    try {
      final page = await ref.read(settingsApiProvider).activity(cursor: feed.nextCursor);
      next = ActivityFeed(entries: [...feed.entries, ...page.entries], nextCursor: page.nextCursor);
    } on ApiFailure catch (failure) {
      next = ActivityFeed(entries: feed.entries, nextCursor: feed.nextCursor, moreError: failure);
    }
    // Refreshed, or another workspace, in the meantime: this page belongs to a list that is gone.
    if (!ref.mounted || state.isLoading || !identical(state.value, loading)) return;
    state = AsyncData(next);
  }
}

final activityLogProvider = AsyncNotifierProvider.autoDispose<ActivityLog, ActivityFeed>(ActivityLog.new);

final devicesProvider = FutureProvider.autoDispose<List<Device>>((ref) => ref.watch(authApiProvider).devices());
