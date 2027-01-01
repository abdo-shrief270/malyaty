import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:lucide_icons_flutter/lucide_icons.dart';
import 'package:material_ui/material_ui.dart';

import '../../../app/app_strings.dart';
import '../../../core/api/api_failure.dart';
import '../../../core/widgets/widgets.dart';
import '../domain/app_notification.dart';
import 'push_controller.dart';

/// `9:00` today, "Yesterday", `Dec 28`, and with the year in another one. In the time of the phone.
String momentWords(AppStrings strings, DateTime moment, DateTime now) {
  final (at, today) = (moment.toLocal(), now.toLocal());
  bool isDay(DateTime day) => at.year == day.year && at.month == day.month && at.day == day.day;
  if (isDay(today)) return '${at.hour}:${at.minute.toString().padLeft(2, '0')}';
  if (isDay(DateTime(today.year, today.month, today.day - 1))) return strings.t('notifications.yesterday');
  if (at.year != today.year) return formatDay(strings, at);
  return strings.t('notifications.day', {'day': at.day, 'month': strings.t('date.month.${at.month}')});
}

/// `09:00` as people say it: "9:00 in the morning", "9 صباحًا".
String hourWords(AppStrings strings, String time) {
  final parts = time.split(':');
  final (hour, minute) = (int.tryParse(parts.first), parts.length > 1 ? int.tryParse(parts[1]) : 0);
  if (hour == null || minute == null) return time;
  final twelve = hour % 12 == 0 ? 12 : hour % 12;
  final short = minute == 0 && strings.locale.languageCode == 'ar';
  final said = short ? '$twelve' : '$twelve:${minute.toString().padLeft(2, '0')}';
  return strings.t(
    switch (hour) {
      < 12 => 'notifications.preferences.clock.morning',
      < 17 => 'notifications.preferences.clock.afternoon',
      _ => 'notifications.preferences.clock.evening',
    },
    {'time': said},
  );
}

/// A notification in the list. One that is not read is bold and has a dot, and a screen reader says so.
class NotificationRow extends StatelessWidget {
  const NotificationRow({super.key, required this.item, required this.icon, required this.when, this.onTap});

  final AppNotification item;
  final IconData icon;
  final String when;

  /// Null when a tap does nothing: there is nothing to open, and it is read.
  final VoidCallback? onTap;

  @override
  Widget build(BuildContext context) {
    final scale = MediaQuery.textScalerOf(context).scale(1);
    final isLate = item.tone == NotificationTone.attention;
    final amount = item.amount;
    final figure = amount == null
        ? null
        : MoneyText(
            amount,
            sign: item.tone == NotificationTone.positive ? MoneySign.incoming : MoneySign.none,
            style: AppText.rowAmount,
          );
    final time = Text(when, style: AppText.caption);
    final row = LayoutBuilder(
      builder: (context, constraints) {
        final beside = constraints.maxWidth / scale >= 300;
        return ConstrainedBox(
          constraints: const BoxConstraints(minHeight: AppSpacing.rowMinHeight),
          child: Padding(
            padding: const EdgeInsetsDirectional.symmetric(horizontal: AppSpacing.cardPadding, vertical: AppSpacing.md),
            child: Row(
              children: [
                // Said first: whether it is read.
                Semantics(
                  label: item.isRead ? null : context.t('notifications.unread'),
                  excludeSemantics: true,
                  child: Container(
                    width: 40,
                    height: 40,
                    alignment: Alignment.center,
                    decoration: BoxDecoration(
                      color: isLate ? AppColors.ground : AppColors.primarySoft,
                      shape: BoxShape.circle,
                    ),
                    child: Icon(icon, size: 20, color: isLate ? AppColors.attention : AppColors.primaryStrong),
                  ),
                ),
                const SizedBox(width: AppSpacing.md),
                Expanded(
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    mainAxisSize: MainAxisSize.min,
                    children: [
                      Text(
                        item.title,
                        style: AppText.rowTitle.copyWith(
                          fontWeight: item.isRead ? FontWeight.w500 : FontWeight.w700,
                          color: item.isAvailable ? null : AppColors.muted,
                        ),
                      ),
                      if (item.body case final body?) Text(body, style: AppText.caption),
                      if (!beside) ...[?figure, time],
                    ],
                  ),
                ),
                if (beside)
                  ConstrainedBox(
                    constraints: BoxConstraints(maxWidth: constraints.maxWidth * 0.42),
                    child: Padding(
                      padding: const EdgeInsetsDirectional.only(start: AppSpacing.md),
                      child: Column(
                        crossAxisAlignment: CrossAxisAlignment.end,
                        mainAxisSize: MainAxisSize.min,
                        children: [?figure, time],
                      ),
                    ),
                  ),
                SizedBox(
                  width: AppSpacing.lg,
                  child: item.isRead
                      ? null
                      : const Align(
                          alignment: AlignmentDirectional.centerEnd,
                          child: DecoratedBox(
                            key: Key('unread-dot'),
                            decoration: BoxDecoration(color: AppColors.primary, shape: BoxShape.circle),
                            child: SizedBox.square(dimension: 9),
                          ),
                        ),
                ),
              ],
            ),
          ),
        );
      },
    );
    return MergeSemantics(
      child: onTap == null ? row : InkWell(onTap: onTap, child: row),
    );
  }
}

/// Offers reminders on this phone, or says that the phone does not allow them. Nothing while they are on, and nothing
/// when they are not set up for this kind of phone. The system is asked only after a tap here.
class PushCard extends ConsumerStatefulWidget {
  const PushCard({super.key});

  @override
  ConsumerState<PushCard> createState() => _PushCardState();
}

class _PushCardState extends ConsumerState<PushCard> {
  bool _busy = false;

  Future<void> _turnOn() async {
    final messages = LateMessages(context);
    final strings = context.strings;
    setState(() => _busy = true);
    try {
      switch (await ref.read(pushControllerProvider.notifier).turnOn()) {
        case TurnedOn.yes:
          messages.say(strings.t('notifications.push.on'));
        case TurnedOn.failed:
          messages.say(strings.t('notifications.push.failed'));
        case TurnedOn.refused:
        // The card says it.
      }
    } on ApiFailure catch (failure) {
      messages.say(
        failure.code == 'push_unavailable'
            ? strings.t('notifications.push.unavailable')
            : failureMessage(strings, failure),
      );
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  Future<void> _phoneSettings() async {
    final messages = LateMessages(context);
    final words = context.t('notifications.push.no_phone_settings');
    if (!await ref.read(pushControllerProvider.notifier).openPhoneSettings()) messages.say(words);
  }

  @override
  Widget build(BuildContext context) {
    final status = ref.watch(pushControllerProvider.select((push) => push.status));
    final card = switch (status) {
      PushStatus.unavailable || PushStatus.on => null,
      PushStatus.refused => NoticeCard(
        key: const Key('push-refused'),
        icon: LucideIcons.bellOff,
        message: context.t('notifications.push.refused'),
        actionLabel: context.t('notifications.push.phone_settings'),
        onAction: _phoneSettings,
      ),
      PushStatus.off => Container(
        key: const Key('push-offer'),
        padding: const EdgeInsetsDirectional.all(AppSpacing.lg),
        decoration: BoxDecoration(color: AppColors.primarySoft, borderRadius: BorderRadius.circular(AppRadius.tile)),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            Row(
              children: [
                const Icon(LucideIcons.bell, color: AppColors.primaryStrong, size: 20),
                const SizedBox(width: AppSpacing.md),
                Expanded(
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    children: [
                      Text(context.t('notifications.push.offer'), style: AppText.rowTitle),
                      Text(
                        context.t('notifications.push.no_amounts'),
                        style: AppText.caption.copyWith(color: AppColors.ink),
                      ),
                    ],
                  ),
                ),
              ],
            ),
            const SizedBox(height: AppSpacing.md),
            AppButton(
              key: const Key('push-turn-on'),
              label: context.t('notifications.push.turn_on'),
              expand: false,
              loading: _busy,
              onPressed: _turnOn,
            ),
          ],
        ),
      ),
    };
    return card == null
        ? const SizedBox.shrink()
        : Padding(
            padding: const EdgeInsetsDirectional.only(bottom: AppSpacing.section),
            child: card,
          );
  }
}
