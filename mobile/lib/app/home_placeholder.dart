import 'package:material_ui/material_ui.dart';

import 'app_config.dart';
import 'app_strings.dart';

/// Stands in for the app shell (WP-006) so the scaffold builds, runs and can be released.
class HomePlaceholder extends StatelessWidget {
  const HomePlaceholder({super.key});

  @override
  Widget build(BuildContext context) {
    final strings = AppStrings.of(context);
    final theme = Theme.of(context);
    return Scaffold(
      body: SafeArea(
        child: Padding(
          padding: const EdgeInsetsDirectional.all(24),
          child: Column(
            mainAxisAlignment: MainAxisAlignment.center,
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [
              Text(strings.t('app.name'), key: const Key('app-name'), style: theme.textTheme.headlineMedium),
              const SizedBox(height: 12),
              Text(strings.t('app.tagline'), style: theme.textTheme.titleMedium),
              const SizedBox(height: 12),
              Text(strings.t('shell.placeholder')),
              if (AppConfig.environment != 'production') ...[
                const SizedBox(height: 24),
                Text('${AppConfig.environment} · ${AppConfig.version}', style: theme.textTheme.bodySmall),
              ],
            ],
          ),
        ),
      ),
    );
  }
}
