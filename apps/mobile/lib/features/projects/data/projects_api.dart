import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../core/api/api_client.dart';
import '../../../core/api/api_failure.dart';
import '../../../core/api/idempotency_key.dart';
import '../../../core/api/json.dart';
import '../../../core/session/session_providers.dart';
import '../domain/project.dart';

/// The answer to a project that was saved, with the modules it switched on for the workspace.
typedef SavedProject = ({Project project, List<String> modules});

/// The routes of packages/contracts/openapi/projects.yaml.
class ProjectsApi {
  const ProjectsApi(this._api);

  final ApiClient _api;

  static const _pageSize = '50';

  /// One page, newest first, as the API sent it.
  Future<Json> projectsRaw(ProjectQuery query, {String? cursor}) => _api.get(
    '/projects',
    query: {
      'limit': _pageSize,
      'cursor': cursor,
      'filter[status]': query.show.statuses.isEmpty ? null : query.show.statuses.map((status) => status.name).join(','),
      'filter[contact_id]': query.contactId,
      'filter[search]': query.search.isEmpty ? null : query.search,
    },
  );

  /// The first page of the projects [show] stands for, of one client with [contactId].
  Future<List<Project>> projects({
    ProjectShow show = ProjectShow.active,
    String? contactId,
    String search = '',
  }) async =>
      asJsonList((await projectsRaw((show: show, contactId: contactId, search: search)))['data'])
          .map(Project.fromJson)
          .toList();

  /// One project with its stages.
  Future<Project> project(String id) async => Project.fromJson(recordOf(await _api.get('/projects/$id')));

  /// The stages of a project, in the order they were made.
  Future<List<Milestone>> milestones(String projectId) async => (await project(projectId)).milestones ?? const [];

  Future<SavedProject> createProject(Json body) async => _saved(await _api.post('/projects', body: body));

  /// [changes] holds only what changes.
  Future<SavedProject> updateProject(String id, Json changes) async =>
      _saved(await _api.patch('/projects/$id', body: changes));

  Future<void> deleteProject(String id) => _api.delete('/projects/$id');

  Future<Earned> earned(String id) async {
    final data = asJson((await _api.get('/projects/$id/profitability'))['data']);
    if (data['profit'] is! Json) throw const ServerFailure(code: 'unexpected_response');
    return Earned.fromJson(data);
  }

  Future<Milestone> createMilestone(String projectId, Json body) async =>
      Milestone.fromJson(recordOf(await _api.post('/projects/$projectId/milestones', body: body)));

  Future<Milestone> updateMilestone(String projectId, String id, Json changes) async =>
      Milestone.fromJson(recordOf(await _api.patch('/projects/$projectId/milestones/$id', body: changes)));

  Future<void> deleteMilestone(String projectId, String id) => _api.delete('/projects/$projectId/milestones/$id');

  /// It is done: the client owes it from now on.
  Future<Milestone> markDue(String projectId, String id, {required IdempotencyKey once}) async =>
      Milestone.fromJson(recordOf(await _api.post('/projects/$projectId/milestones/$id/due', idempotency: once)));

  /// The client does not owe it after all.
  Future<Milestone> undoDue(String projectId, String id) async =>
      Milestone.fromJson(recordOf(await _api.post('/projects/$projectId/milestones/$id/undo')));

  /// The data of the home widget [key] (packages/contracts/openapi/dashboard.yaml), or null when the API has none.
  Future<Json?> widgetRaw(String key) async {
    final json = await _api.get('/dashboard', query: {'keys': key});
    final data = asJsonList(json['widgets']).where((widget) => widget['key'] == key).firstOrNull?['data'];
    return data is Json ? data : null;
  }

  static SavedProject _saved(Json json) =>
      (project: Project.fromJson(recordOf(json)), modules: asStringList(asJson(json['meta'])['modules_enabled']));
}

/// The record of an answer. Without an id nobody knows what the answer is about: the same as no answer.
Json recordOf(Json json) {
  final data = asJson(json['data']);
  return asString(data['id']).isEmpty ? throw const ServerFailure(code: 'unexpected_response') : data;
}

final projectsApiProvider = Provider<ProjectsApi>((ref) => ProjectsApi(ref.watch(apiClientProvider)));
