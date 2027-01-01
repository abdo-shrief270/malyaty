import 'package:material_ui/material_ui.dart';

import '../../../app/app_strings.dart';
import '../../../core/widgets/widgets.dart';

/// The switches of a limit. One that is null is not the same for every limit: it stays as it is until somebody touches
/// it.
class AlertSwitches extends StatelessWidget {
  const AlertSwitches({
    super.key,
    required this.near,
    required this.used,
    required this.carry,
    required this.onNear,
    required this.onUsed,
    required this.onCarry,
  });

  final bool? near;
  final bool? used;
  final bool? carry;
  final ValueChanged<bool> onNear;
  final ValueChanged<bool> onUsed;

  /// Null where nothing can come along, for a limit that is no month's.
  final ValueChanged<bool>? onCarry;

  @override
  Widget build(BuildContext context) {
    final rows = [
      ('alert-near', 'budgets.alerts.near', near, onNear),
      ('alert-used', 'budgets.alerts.used', used, onUsed),
      if (onCarry case final onCarry?) ('carry-over', 'budgets.alerts.carry', carry, onCarry),
    ];
    return Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        SectionTitle(title: context.t('budgets.alerts.title')),
        const SizedBox(height: AppSpacing.sm),
        AppListCard(
          children: [
            for (final (key, label, value, onChanged) in rows)
              AppSwitchRow(key: Key(key), title: context.t(label), value: value ?? false, onChanged: onChanged),
          ],
        ),
        if (rows.any((row) => row.$3 == null))
          Padding(
            padding: const EdgeInsetsDirectional.only(top: AppSpacing.sm),
            child: Text(context.t('budgets.alerts.mixed'), key: const Key('alerts-mixed'), style: AppText.caption),
          ),
      ],
    );
  }
}
