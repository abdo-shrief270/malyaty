import '../../app/feature.dart';
import 'l10n/strings_ar.dart';
import 'l10n/strings_en.dart';
import 'presentation/active_projects.dart';
import 'presentation/project_links.dart';
import 'presentation/projects_screen.dart';

export 'data/projects_api.dart' show ProjectsApi, projectsApiProvider, recordOf;
export 'domain/project.dart';
export 'domain/work.dart';
export 'presentation/parts.dart';
export 'presentation/project_extras.dart';
export 'presentation/project_form_screen.dart' show addProject;
export 'presentation/project_picker.dart';
export 'presentation/project_screen.dart' show openProject;
export 'presentation/projects_providers.dart'
    show ProjectChanges, projectChangesProvider, projectFeedProvider, projectLoaderProvider, projectProvider;
export 'presentation/work_loading.dart';
export 'presentation/work_words.dart';

/// Projects and their stages (WP-204): the `projects` entry of the navigation and the `projects_active` widget. Expenses
/// and incomes get the project they are for. Other features import this file for [Project], [pickProject] and
/// [openProject]. After a write of their own that changes a stage, an amount or the hours of a project they call
/// `ref.read(projectChangesProvider.notifier).reload()`, and every list follows. What they add to the screen of a project
/// goes into [projectExtrasProvider] and [projectActionsProvider], and invoicing hands in [billWorkProvider] and
/// [openInvoiceProvider], all from their `Feature.onStart`.
///
/// How a list and a record about work load, follow a write and stay with their owner is in `work_loading.dart`, for them
/// too.
final projectsFeature = Feature(
  key: 'projects',
  strings: const {'ar': projectsAr, 'en': projectsEn},
  screens: {'projects': (_) => const ProjectsScreen()},
  homeWidgets: {'projects_active': (_, _) => const ActiveProjects()},
  onStart: addProjectLinks,
);
