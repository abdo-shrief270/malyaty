import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../core/api/idempotency_key.dart';
import '../../../core/api/json.dart';
import '../../../core/session/session_providers.dart';
import '../../contacts/contacts_feature.dart' show contactsChangesProvider;
import '../../transactions/transactions_feature.dart' show transactionChangesProvider;
import '../data/projects_api.dart';
import '../domain/project.dart';
import 'work_loading.dart';

/// The writes on projects and their stages. The state is the last one. Whatever shows a project listens to it: also the
/// amounts of a project follow its stages. A stage the client owes is a due, so the lists of dues load again too.
class ProjectChanges extends WorkChanges<Project> {
  ProjectsApi get _api => ref.read(projectsApiProvider);

  void _dues() => ref.read(contactsChangesProvider.notifier).reload();

  Future<SavedProject> create(Json body) => write(() => _api.createProject(body), saved: (answer) => answer.project);

  Future<SavedProject> save(String id, Json changes) =>
      write(() => _api.updateProject(id, changes), saved: (answer) => answer.project);

  Future<void> delete(String id) => remove(id, () => _api.deleteProject(id));

  Future<Milestone> addMilestone(String projectId, Json body) => write(() => _api.createMilestone(projectId, body));

  Future<Milestone> saveMilestone(String projectId, String id, Json changes) =>
      write(() => _api.updateMilestone(projectId, id, changes), also: _dues);

  Future<void> deleteMilestone(String projectId, String id) =>
      // The project stays: only its answer is old.
      remove(null, () => _api.deleteMilestone(projectId, id));

  Future<Milestone> markDue(String projectId, String id, {required IdempotencyKey once}) =>
      write(() => _api.markDue(projectId, id, once: once), also: _dues);

  Future<Milestone> undoDue(String projectId, String id) => write(() => _api.undoDue(projectId, id), also: _dues);
}

final projectChangesProvider = NotifierProvider<ProjectChanges, WorkChange<Project>?>(ProjectChanges.new);

/// Loads again what a project says when a payment, an expense or the name of its client changed.
void _followMoney(Ref ref) {
  ref.listen(contactsChangesProvider, (_, _) => ref.invalidateSelf());
  ref.listen(transactionChangesProvider, (_, _) => ref.invalidateSelf());
}

// ---------------------------------------------------------------------------------------------------------------
// Lists

class ProjectFeedLoader extends WorkFeedLoader<Project> {
  ProjectFeedLoader(this.query);

  final ProjectQuery query;

  @override
  void listen() {
    ref.listen(projectChangesProvider, (_, change) => follow(change));
    _followMoney(ref);
  }

  @override
  Future<Json> page(String? cursor) => ref.read(projectsApiProvider).projectsRaw(query, cursor: cursor);

  @override
  Project parse(Json json) => Project.fromJson(json);

  @override
  Json forPhone(Json json) => Project.forPhone(json);

  /// The list the screen opens with.
  @override
  String? get cacheName => query == (show: ProjectShow.active, contactId: null, search: '') ? 'projects' : null;

  @override
  bool get isOfOneWorkspace => query.contactId != null || query.search.isNotEmpty;

  @override
  String idOf(Project item) => item.id;

  @override
  bool matches(Project item) =>
      (query.show.statuses.isEmpty || query.show.statuses.contains(item.status)) &&
      (query.contactId == null || item.contact.id == query.contactId) &&
      // Which names a search finds only the API knows.
      query.search.isEmpty;
}

final projectFeedLoaderProvider = AsyncNotifierProvider.autoDispose
    .family<ProjectFeedLoader, Owned<WorkFeed<Project>>, ProjectQuery>(ProjectFeedLoader.new);

/// The projects of the current workspace that a query asks for. [projectFeedLoaderProvider] loads the next page.
final projectFeedProvider = Provider.autoDispose.family<AsyncValue<WorkFeed<Project>>, ProjectQuery>(
  (ref, query) => onlyOf(ref.watch(projectFeedLoaderProvider(query)), ref.watch(workOwnerProvider)),
);

// ---------------------------------------------------------------------------------------------------------------
// One project

/// One project by its id, with its stages. It stays in memory only.
class ProjectLoader extends WorkRecordLoader<Project> {
  ProjectLoader(this.id);

  final String id;

  @override
  bool get isOfOneWorkspace => true;

  @override
  void listen() {
    ref.listen(projectChangesProvider, (_, change) {
      // Its screen closes by itself.
      if (change?.goneId == id) return;
      if (change?.saved case final saved? when saved.id == id) put(change!.owner, saved);
      ref.invalidateSelf();
    });
    _followMoney(ref);
  }

  @override
  Future<Project> fetch(bool Function() goOn) => ref.read(projectsApiProvider).project(id);
}

final projectLoaderProvider = AsyncNotifierProvider.autoDispose.family<ProjectLoader, Owned<Loaded<Project>>, String>(
  ProjectLoader.new,
);

final projectProvider = Provider.autoDispose.family<AsyncValue<Loaded<Project>>, String>(
  (ref, id) => onlyOf(ref.watch(projectLoaderProvider(id)), ref.watch(workOwnerProvider)),
);

/// What a project brought in. Asked for only by a member with `transactions.view`.
class EarnedLoader extends WorkRecordLoader<Earned> {
  EarnedLoader(this.id);

  final String id;

  @override
  bool get isOfOneWorkspace => true;

  @override
  void listen() {
    ref.listen(projectChangesProvider, (_, change) => change?.goneId == id ? null : ref.invalidateSelf());
    _followMoney(ref);
  }

  @override
  Future<Earned> fetch(bool Function() goOn) => ref.read(projectsApiProvider).earned(id);
}

final earnedLoaderProvider = AsyncNotifierProvider.autoDispose.family<EarnedLoader, Owned<Loaded<Earned>>, String>(
  EarnedLoader.new,
);

final earnedProvider = Provider.autoDispose.family<AsyncValue<Loaded<Earned>>, String>(
  (ref, id) => onlyOf(ref.watch(earnedLoaderProvider(id)), ref.watch(workOwnerProvider)),
);

// ---------------------------------------------------------------------------------------------------------------
// The home page

class ActiveProjectsLoader extends HomeWidgetLoader {
  static const key = 'projects_active';

  @override
  String get cacheName => 'projects.home';

  @override
  void listen() {
    super.listen();
    ref.listen(projectChangesProvider, (_, _) => ref.invalidateSelf());
    _followMoney(ref);
  }

  @override
  Future<Json?> fetch() => ref.read(projectsApiProvider).widgetRaw(key);

  @override
  Json forPhone(Json json) => {'data': asJsonList(json['data']).map(Project.forPhone).toList()};
}

final activeProjectsLoaderProvider = AsyncNotifierProvider.autoDispose<ActiveProjectsLoader, Owned<Json?>>(
  ActiveProjectsLoader.new,
);

/// The projects of the home widget, or null when the API has no data for it.
final activeProjectsProvider = Provider.autoDispose<AsyncValue<List<Project>?>>(
  (ref) => onlyOf(
    ref.watch(activeProjectsLoaderProvider),
    ref.watch(workOwnerProvider),
  ).whenData((json) => json == null ? null : asJsonList(json['data']).map(Project.fromJson).toList()),
);
