import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart' show BuildContext;

import '../../../app/app_strings.dart';
import '../../../core/session/session_providers.dart';
import '../domain/transaction.dart';

/// What projects do for transactions. That feature knows this one, so this one does not import it.
abstract interface class EntryProjects {
  /// Picks a project in a sheet. Null when it was closed without a choice.
  Future<Named?> pick(BuildContext context, {String? currentId});

  /// Opens the screen of the project [id].
  void open(BuildContext context, String id);

  /// The name of the project [id], watched with [ref]. Null while it loads, and empty when it cannot be known.
  String? nameOf(WidgetRef ref, String id);
}

/// Null until projects hand themselves in with `use`, from the `onStart` of their `Feature`.
class EntryProjectsDoor extends Notifier<EntryProjects?> {
  @override
  EntryProjects? build() => null;

  void use(EntryProjects projects) => state = projects;
}

final entryProjectsDoorProvider = NotifierProvider<EntryProjectsDoor, EntryProjects?>(EntryProjectsDoor.new);

/// The projects a transaction can be for and a list can be narrowed to, or null for whoever may not see them.
final entryProjectsProvider = Provider<EntryProjects?>(
  (ref) => ref.watch(canProvider('projects.view')) ? ref.watch(entryProjectsDoorProvider) : null,
);

/// [entryProjectsProvider] where the forms ask for a project.
final pickedProjectsProvider = Provider<EntryProjects?>((ref) {
  final asks = ref.watch(capabilitiesProvider).value?.field('transaction.project') ?? false;
  return asks ? ref.watch(entryProjectsProvider) : null;
});

/// What [EntryProjects.nameOf] says, in words: also that it is on its way, or cannot be known.
String nameOrWhy(BuildContext context, String? name) => switch (name) {
  null => '…',
  '' => context.t('transactions.no_name'),
  _ => name,
};
