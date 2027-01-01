import 'package:lucide_icons_flutter/lucide_icons.dart';
import 'package:material_ui/material_ui.dart';

import '../../../core/widgets/widgets.dart';
import '../domain/draft.dart';

IconData purposeIcon(Purpose purpose) => switch (purpose) {
  Purpose.personal => LucideIcons.circleUser,
  Purpose.freelance => LucideIcons.laptop,
  Purpose.business => LucideIcons.building2,
};

IconData tileIcon(AccountTile tile) => switch (tile) {
  AccountTile.cash => LucideIcons.banknote,
  AccountTile.bank => LucideIcons.landmark,
  AccountTile.wallet => LucideIcons.smartphone,
  AccountTile.creditCard => LucideIcons.creditCard,
  AccountTile.foreign => LucideIcons.circleDollarSign,
};

/// One answer to tap. With [chosen] it is one of several that can be on together; without, a tap is the answer.
class AnswerTile extends StatelessWidget {
  const AnswerTile({
    super.key,
    this.icon,
    required this.title,
    this.text,
    this.chosen,
    this.marked = false,
    this.onTap,
  });

  final IconData? icon;
  final String title;
  final String? text;
  final bool? chosen;

  /// Looks chosen without being one of several: the likely answer.
  final bool marked;
  final VoidCallback? onTap;

  @override
  Widget build(BuildContext context) {
    final isOn = marked || (chosen ?? false);
    return MergeSemantics(
      child: Semantics(
        button: true,
        checked: chosen,
        selected: marked ? true : null,
        child: Material(
          color: isOn ? AppColors.primarySoft : AppColors.surface,
          borderRadius: BorderRadius.circular(AppRadius.tile),
          clipBehavior: Clip.antiAlias,
          child: InkWell(
            onTap: onTap,
            child: ConstrainedBox(
              constraints: const BoxConstraints(minHeight: AppSpacing.rowMinHeight),
              child: Padding(
                padding: const EdgeInsetsDirectional.symmetric(horizontal: AppSpacing.lg, vertical: AppSpacing.md),
                child: Row(
                  children: [
                    if (icon != null)
                      Container(
                        width: AppSpacing.touch,
                        height: AppSpacing.touch,
                        margin: const EdgeInsetsDirectional.only(end: AppSpacing.md),
                        decoration: BoxDecoration(
                          color: isOn ? AppColors.ground : AppColors.primarySoft,
                          shape: BoxShape.circle,
                        ),
                        child: Icon(icon, size: 22, color: AppColors.primaryStrong),
                      ),
                    Expanded(
                      child: Column(
                        crossAxisAlignment: CrossAxisAlignment.start,
                        mainAxisAlignment: MainAxisAlignment.center,
                        mainAxisSize: MainAxisSize.min,
                        children: [
                          Text(title, style: AppText.rowTitle),
                          if (text case final text?) Text(text, style: AppText.caption),
                        ],
                      ),
                    ),
                    if (chosen case final chosen?)
                      Padding(
                        padding: const EdgeInsetsDirectional.only(start: AppSpacing.md),
                        child: Icon(
                          chosen ? LucideIcons.circleCheck : LucideIcons.circle,
                          color: chosen ? AppColors.primary : AppColors.muted,
                        ),
                      ),
                  ],
                ),
              ),
            ),
          ),
        ),
      ),
    );
  }
}

/// How far somebody is: a bar for each question and "2 of 5".
class QuestionProgress extends StatelessWidget {
  const QuestionProgress({super.key, required this.at, required this.of, required this.label});

  /// From 0.
  final int at;
  final int of;
  final String label;

  @override
  Widget build(BuildContext context) => Row(
    children: [
      for (var i = 0; i < of; i++)
        Expanded(
          child: Container(
            height: 5,
            margin: const EdgeInsetsDirectional.only(end: 5),
            decoration: BoxDecoration(
              color: i <= at ? AppColors.primary : AppColors.line,
              borderRadius: BorderRadius.circular(AppRadius.pill),
            ),
          ),
        ),
      const SizedBox(width: AppSpacing.sm),
      Text(label, key: const Key('welcome-progress'), style: AppText.caption),
    ],
  );
}
