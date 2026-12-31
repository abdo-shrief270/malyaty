import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';

import '../../../app/app_strings.dart';
import '../../../core/session/session_providers.dart';
import '../../../core/widgets/widgets.dart';
import '../../projects/projects_feature.dart';
import '../../transactions/transactions_feature.dart' show RecordRow, dayName, todayOnPhone;
import '../domain/time_entry.dart';
import 'time_form_screen.dart';

/// What the API refuses about time, by its code.
const timeCodes = {'time_entry_invoiced': 'time.error.invoiced'};

/// Whether the member may add time: a new entry needs a project to choose too.
final canAddTimeProvider = Provider<bool>(
  (ref) => ref.watch(canProvider('time_tracking.create')) && ref.watch(canProvider('projects.view')),
);

/// "Today", "Yesterday", or "Wednesday, 16 Dec 2026".
String workDayName(BuildContext context, String day, String today) {
  if (day == today || day == addDays(today, -1)) return dayName(context, day, today);
  return context.t('time.day', {
    'weekday': context.t('time.weekday.${DateTime.parse(day).weekday}'),
    'date': formatIsoDay(context.strings, day),
  });
}

/// Time worked in a list. It opens to be changed, or leads to the invoice it is on. [withDay] shows the day instead of the
/// project, on the screen of one.
class TimeRow extends ConsumerWidget {
  const TimeRow({super.key, required this.entry, this.withDay = false});

  final TimeEntry entry;
  final bool withDay;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final TimeEntry(:project, :user, :invoice, :note) = entry;
    final openInvoice = ref.watch(maySeeInvoiceProvider);
    final isMine = user.id == ref.watch(currentUserProvider)?.id;
    final about = [
      withDay ? dayName(context, entry.workedOn, todayOnPhone(ref)) : isolate(project.name),
      if (!isMine) isolate(user.name),
    ].join(' · ');
    final status = invoice != null
        ? invoiceName(context.strings, invoice)
        : entry.isInvoiced
        ? context.t('time.invoiced')
        : entry.isBillable
        ? null
        : context.t('work.not_paid_for');
    return RecordRow(
      title: note ?? context.t('time.of_project.no_note'),
      lines: [
        Text(about, style: AppText.caption),
        if (status != null)
          Text(
            status,
            style: AppText.caption.copyWith(
              color: invoice != null && openInvoice != null ? AppColors.primary : AppColors.muted,
            ),
          ),
      ],
      amount: Text(duration(context.strings, entry.minutes), style: AppText.rowAmount),
      onTap: entry.canUpdate || entry.canDelete
          ? () => changeTime(context, entry)
          : invoice != null && openInvoice != null
          ? () => openInvoice(context, invoice.id)
          : null,
    );
  }
}
