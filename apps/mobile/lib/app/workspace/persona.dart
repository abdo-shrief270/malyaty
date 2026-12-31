import 'package:lucide_icons_flutter/lucide_icons.dart';
import 'package:material_ui/material_ui.dart';

import '../../core/widgets/widgets.dart';
import '../app_strings.dart';

/// The type a workspace for [persona] has: a company is a `business`, the others are `personal`.
String typeOfPersona(String persona) => persona == 'business' ? 'business' : 'personal';

/// Who a workspace is for, one row for each of [personas]: "Personal", "Freelance", "Company".
class PersonaChoice extends StatelessWidget {
  const PersonaChoice({
    super.key,
    required this.label,
    required this.personas,
    required this.value,
    required this.onChanged,
    this.help,
  });

  final String label;
  final String? help;
  final List<String> personas;
  final String value;

  /// Null shows the choice without letting anybody change it.
  final ValueChanged<String>? onChanged;

  static IconData _icon(String persona) => switch (persona) {
    'freelancer' => LucideIcons.laptop,
    'business' => LucideIcons.building2,
    _ => LucideIcons.user,
  };

  @override
  Widget build(BuildContext context) => Column(
    crossAxisAlignment: CrossAxisAlignment.start,
    mainAxisSize: MainAxisSize.min,
    children: [
      Text(label, style: AppText.sectionTitle),
      if (help case final help?) Text(help, style: AppText.caption),
      const SizedBox(height: AppSpacing.sm),
      AppListCard(
        children: [
          for (final persona in personas)
            AppListRow(
              key: ValueKey('workspace-persona-$persona'),
              leading: Icon(_icon(persona)),
              title: context.t('workspace.persona.$persona'),
              caption: context.t('workspace.persona.${persona}_help'),
              trailing: Semantics(
                selected: value == persona,
                child: Icon(
                  value == persona ? LucideIcons.circleCheck : LucideIcons.circle,
                  color: value == persona ? AppColors.primary : AppColors.muted,
                ),
              ),
              onTap: onChanged == null ? null : () => onChanged!(persona),
            ),
        ],
      ),
    ],
  );
}
