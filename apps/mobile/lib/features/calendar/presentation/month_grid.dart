import 'package:material_ui/material_ui.dart';

import '../../../app/app_strings.dart';
import '../../../core/widgets/widgets.dart';
import '../../forecast/forecast_feature.dart' show AheadWords, Movement, monthOf;
import '../../projects/projects_feature.dart' show counted;
import '../domain/calendar.dart';

/// A month as weeks from Saturday to Friday. A day with something on it is a button with a dot for each of the first three:
/// muted for what is done, `positive` for what comes in, `primary` for what goes out. A swipe goes to the month beside it.
class MonthGrid extends StatelessWidget {
  const MonthGrid({
    super.key,
    required this.month,
    required this.days,
    required this.words,
    required this.chosen,
    required this.onChoose,
    required this.onBefore,
    required this.onAfter,
  });

  final String month;
  final List<CalendarDay> days;
  final AheadWords words;
  final String? chosen;
  final ValueChanged<String> onChoose;
  final VoidCallback onBefore;

  /// Null in the last month there is.
  final VoidCallback? onAfter;

  void _swipe(BuildContext context, DragEndDetails details) {
    final speed = details.primaryVelocity ?? 0;
    if (speed.abs() < 250) return;
    // The next month comes from where the lines end.
    final isAfter = (speed < 0) == (Directionality.of(context) == TextDirection.ltr);
    isAfter ? onAfter?.call() : onBefore();
  }

  @override
  Widget build(BuildContext context) {
    final weeks = weeksOf(month);
    final byDay = {for (final day in days) day.on: day};
    return MediaQuery(
      // Large text gets larger here too, as far as seven days have room.
      data: MediaQuery.of(context).copyWith(textScaler: MediaQuery.textScalerOf(context).clamp(maxScaleFactor: 1.3)),
      child: Semantics(
        key: const Key('month-grid'),
        container: true,
        explicitChildNodes: true,
        label: words.month(month),
        child: GestureDetector(
          onHorizontalDragEnd: (details) => _swipe(context, details),
          child: Container(
            padding: const EdgeInsetsDirectional.all(AppSpacing.md),
            decoration: BoxDecoration(color: AppColors.surface, borderRadius: BorderRadius.circular(AppRadius.card)),
            child: Column(
              children: [
                ExcludeSemantics(
                  child: Row(
                    children: [
                      for (final day in weeks.first)
                        Expanded(
                          child: Text(
                            context.t('calendar.letter.${DateTime.parse(day).weekday}'),
                            textAlign: TextAlign.center,
                            style: AppText.caption,
                          ),
                        ),
                    ],
                  ),
                ),
                const SizedBox(height: AppSpacing.xs),
                for (final week in weeks)
                  Row(
                    children: [
                      for (final day in week)
                        Expanded(
                          child: Padding(
                            padding: const EdgeInsetsDirectional.all(1.5),
                            child: monthOf(day) == month
                                ? _DayCell(
                                    day,
                                    about: byDay[day],
                                    words: words,
                                    isChosen: day == chosen,
                                    onTap: () => onChoose(day),
                                  )
                                : _number(day, AppColors.muted),
                          ),
                        ),
                    ],
                  ),
              ],
            ),
          ),
        ),
      ),
    );
  }

  static Widget _number(String day, Color color) => ExcludeSemantics(
    child: SizedBox(
      height: 50,
      // As high as the numbers of the month, which have room for dots under them.
      child: Align(
        alignment: const Alignment(0, -0.3),
        child: Text('${int.parse(day.substring(8))}', style: AppText.caption.copyWith(color: color)),
      ),
    ),
  );
}

class _DayCell extends StatelessWidget {
  const _DayCell(this.day, {required this.about, required this.words, required this.isChosen, required this.onTap});

  final String day;

  /// Null when there is nothing on it: then it is no button.
  final CalendarDay? about;
  final AheadWords words;
  final bool isChosen;
  final VoidCallback onTap;

  static Color _dot(Movement entry) => entry.isDone
      ? AppColors.muted.withValues(alpha: 0.6)
      : entry.isIn
      ? AppColors.positive
      : AppColors.primary;

  @override
  Widget build(BuildContext context) {
    // Of an old answer nobody knows which day is today.
    final isToday = day == words.today && !words.isOld;
    final about = this.about;
    final number = Text(
      '${int.parse(day.substring(8))}',
      style: isToday
          ? AppText.caption.copyWith(color: AppColors.onPrimary, fontWeight: FontWeight.w700)
          : AppText.caption.copyWith(color: AppColors.ink),
    );
    final cell = Material(
      color: AppColors.ground,
      shape: RoundedRectangleBorder(
        borderRadius: BorderRadius.circular(AppRadius.field),
        side: isChosen ? const BorderSide(color: AppColors.primary, width: 2) : BorderSide.none,
      ),
      clipBehavior: Clip.antiAlias,
      child: InkWell(
        onTap: about == null ? null : onTap,
        child: SizedBox(
          height: 50,
          child: Column(
            mainAxisAlignment: MainAxisAlignment.center,
            children: [
              Container(
                constraints: const BoxConstraints(minWidth: 28, minHeight: 26),
                alignment: Alignment.center,
                decoration: isToday ? const BoxDecoration(color: AppColors.primary, shape: BoxShape.circle) : null,
                child: number,
              ),
              const SizedBox(height: 2),
              SizedBox(
                height: 7,
                child: Row(
                  mainAxisAlignment: MainAxisAlignment.center,
                  spacing: 3,
                  children: [
                    for (final entry in about?.entries.take(3) ?? const <Movement>[])
                      Container(
                        width: 6,
                        height: 6,
                        decoration: BoxDecoration(color: _dot(entry), shape: BoxShape.circle),
                      ),
                  ],
                ),
              ),
            ],
          ),
        ),
      ),
    );
    if (about == null) return ExcludeSemantics(child: cell);
    return Semantics(
      key: ValueKey('day-$day'),
      container: true,
      button: true,
      selected: isChosen,
      onTap: onTap,
      excludeSemantics: true,
      label: [
        if (isToday) context.t('forecast.when.today'),
        '${words.weekday(day)}: ${counted(context.strings, 'calendar.entries', about.entries.length + about.more)}',
      ].join(context.t('common.list_separator')),
      child: cell,
    );
  }
}
