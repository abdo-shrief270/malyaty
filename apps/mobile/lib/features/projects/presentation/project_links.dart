import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart' show BuildContext;

import '../../transactions/transactions_feature.dart' show EntryProjects, Named, entryProjectsDoorProvider;
import 'project_picker.dart' as picker;
import 'project_screen.dart';
import 'projects_providers.dart';

/// Lets transactions name the project they are for, pick one and lead to it.
void addProjectLinks(WidgetRef ref) => ref.read(entryProjectsDoorProvider.notifier).use(const _EntryProjects());

class _EntryProjects implements EntryProjects {
  const _EntryProjects();

  @override
  Future<Named?> pick(BuildContext context, {String? currentId}) async {
    final picked = await picker.pickProject(context, currentId: currentId);
    return picked == null ? null : (id: picked.id, name: picked.name);
  }

  @override
  void open(BuildContext context, String id) => openProject(context, id);

  @override
  String? nameOf(WidgetRef ref, String id) {
    final loaded = ref.watch(projectProvider(id));
    return loaded.value?.value.name ?? (loaded.hasError ? '' : null);
  }
}
