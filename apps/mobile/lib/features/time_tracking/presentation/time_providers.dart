import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../core/api/json.dart';
import '../../projects/projects_feature.dart';
import '../data/time_api.dart';
import '../domain/time_entry.dart';

/// The writes on time. The state is the last one, and whatever shows time listens to it. Projects say how many hours are
/// on them, so they load again too.
class TimeChanges extends WorkChanges<TimeEntry> {
  TimeApi get _api => ref.read(timeApiProvider);

  void _projects() => ref.read(projectChangesProvider.notifier).reload();

  Future<TimeEntry> create(Json body) => write(() => _api.create(body), saved: (entry) => entry, also: _projects);

  Future<TimeEntry> save(String id, Json changes) =>
      write(() => _api.update(id, changes), saved: (entry) => entry, also: _projects);

  Future<void> delete(String id) => remove(id, () => _api.delete(id), also: _projects);
}

final timeChangesProvider = NotifierProvider<TimeChanges, WorkChange<TimeEntry>?>(TimeChanges.new);
