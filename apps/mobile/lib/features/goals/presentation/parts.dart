import 'dart:async';

import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:lucide_icons_flutter/lucide_icons.dart';
import 'package:material_ui/material_ui.dart';

import '../../../app/app_strings.dart';
import '../../../core/api/api_failure.dart';
import '../../../core/money/money_formatter.dart';
import '../../../core/widgets/widgets.dart';
import '../../projects/projects_feature.dart' show WorkProgress, WorkTried, counted, leftWorkMessage;
import '../../transactions/transactions_feature.dart' show maxEntryAmount, mayBeRecorded, todayOnPhone;
import '../domain/goal.dart';

// The words and the looks of a goal, the same in the list, on its page and on the home page.

/// The refusals of goals.yaml in the words of the app.
const goalCodes = {
  'goal_has_contributions': 'goals.error.has_contributions',
  'goal_is_archived': 'goals.error.is_archived',
};

/// What to say about a write that failed after its form was left. [lost] is the key for one nobody knows the end of, when
/// it made something new.
String leftGoalMessage(AppStrings strings, ApiFailure failure, {String? lost, WorkTried tried = WorkTried.act}) =>
    lost != null && mayBeRecorded(failure)
    ? strings.t(lost)
    : leftWorkMessage(strings, failure, tried: tried, codes: goalCodes);

/// `by Mar 1, 2027`, or that it has no date.
String goalDay(AppStrings strings, Goal goal) =>
    goal.day == null ? strings.t('goals.no_day') : strings.t('goals.by', {'date': formatIsoDay(strings, goal.day!)});

/// What it takes from here.
String goalHint(BuildContext context, WidgetRef ref, Goal goal) {
  final format = ref.watch(moneyFormatterProvider).format;
  final Goal(:missing, :monthly, :monthsLeft) = goal;
  if (goal.isReached) return context.t('goals.reached');
  if (goal.hasPassed(todayOnPhone(ref))) return context.t('goals.hint.passed', {'amount': format(missing)});
  if (monthly == null) return context.t('goals.hint.missing', {'amount': format(missing)});
  return context.t((monthsLeft ?? 0) > 0 ? 'goals.hint.monthly' : 'goals.hint.this_month', {'amount': format(monthly)});
}

/// `of EGP 24,000, with 5 months to go`
String goalAbout(BuildContext context, WidgetRef ref, Goal goal) {
  final amount = ref.watch(moneyFormatterProvider).format(goal.target);
  final day = goal.day;
  if (goal.isReached || day == null) return context.t('goals.of', {'amount': amount});
  final values = {'amount': amount, 'date': formatIsoDay(context.strings, day)};
  if (goal.hasPassed(todayOnPhone(ref))) return context.t('goals.about.passed', values);
  final months = goal.monthsLeft ?? 0;
  return months > 0
      ? counted(context.strings, 'goals.about.months', months, {'amount': amount})
      : context.t('goals.about.this_month', values);
}

/// The name of the month of [day] (`YYYY-MM` or a whole day), with its year when that is not the one of [today].
String monthName(AppStrings strings, String day, {required String today}) {
  final (year, month) = (day.substring(0, 4), int.parse(day.substring(5, 7)));
  final name = strings.t('month.$month');
  return today.startsWith(year) ? name : '$name $year';
}

/// How much of it is there. The amounts beside it say the same.
class GoalProgress extends StatelessWidget {
  const GoalProgress(this.goal, {super.key});

  final Goal goal;

  @override
  Widget build(BuildContext context) =>
      WorkProgress(goal.percent.clamp(0, 100), color: goal.isReached ? AppColors.positive : AppColors.primary);
}

/// What it takes, or that it is reached, which is said with more than its colour.
class GoalHint extends ConsumerWidget {
  const GoalHint(this.goal, {super.key, this.style});

  final Goal goal;
  final TextStyle? style;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final words = goalHint(context, ref, goal);
    return goal.isReached
        ? Row(
            mainAxisSize: MainAxisSize.min,
            children: [
              const Icon(LucideIcons.circleCheck, size: 18, color: AppColors.positive),
              const SizedBox(width: 6),
              Flexible(child: StatusText(words, color: AppColors.positive)),
            ],
          )
        : Text(words, style: style ?? AppText.button.copyWith(color: AppColors.ink));
  }
}

/// Which sentence of [words] says what may have become of something new after [failure].
String unsureGoalKey(String words, ApiFailure failure, {required bool isStuck}) => isStuck
    ? '$words.stuck'
    : failure.code == 'idempotency_in_progress'
    ? '$words.running'
    : '$words.lost';

/// What is wrong with an amount that has to be above zero, or null.
String? amountProblem(AppStrings strings, Money? amount) => switch (amount?.amount) {
  null => strings.t('validation.required'),
  <= 0 => strings.t('transactions.error.amount'),
  > maxEntryAmount => strings.t('amount.too_large'),
  _ => null,
};

/// To what is wrong, or to what is said at the top of a form.
void toTheTop(BuildContext context) {
  final scroll = PrimaryScrollController.maybeOf(context);
  if (scroll?.hasClients ?? false) {
    unawaited(scroll!.animateTo(0, duration: const Duration(milliseconds: 200), curve: Curves.easeOut));
  }
}
