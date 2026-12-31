import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';

import '../../../app/app_strings.dart';
import '../../../core/widgets/widgets.dart';
import '../../transactions/transactions_feature.dart' show Loading, OwnerGuard;
import 'project_extras.dart';
import 'projects_providers.dart';

/// Opens the screen of the project [id]. It needs `projects.view`.
Future<void> openProject(BuildContext context, String id) =>
    Navigator.of(context).push(MaterialPageRoute<void>(builder: (_) => OwnerGuard(child: ProjectScreen(id))));

class ProjectScreen extends ConsumerWidget {
  const ProjectScreen(this.id, {super.key});

  final String id;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final loaded = ref.watch(projectProvider(id));
    return AppPage(
      title: loaded.value?.value.name ?? context.t('projects.one'),
      onRefresh: ref.read(projectLoaderProvider(id).notifier).refresh,
      children: [
        Loading(
          value: loaded,
          onRetry: () => ref.invalidate(projectLoaderProvider(id)),
          builder: (context, loaded) => Column(
            crossAxisAlignment: CrossAxisAlignment.stretch,
            children: [
              Text(loaded.value.contact.name, style: AppText.body),
              for (final extra in ref.watch(projectExtrasProvider)) extra(context, loaded.value),
            ],
          ),
        ),
      ],
    );
  }
}
