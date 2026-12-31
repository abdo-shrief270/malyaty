import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:lucide_icons_flutter/lucide_icons.dart';
import 'package:material_ui/material_ui.dart';

import '../../../app/app_strings.dart';
import '../../../core/session/session_providers.dart';
import '../../../core/widgets/widgets.dart';
import '../../currency/currency_feature.dart' show pickDay;
import '../domain/report_query.dart';
import 'parts.dart';
import 'reports_providers.dart';

/// The period of a report in a sheet: one of the usual ones, or days of one's own. Null when it was closed.
Future<ReportPeriod?> pickPeriod(BuildContext context, ReportPeriod now) => showAppSheet<ReportPeriod>(
  context,
  title: context.t('reports.period'),
  builder: (_) => OwnerGuard(isSheet: true, child: _Periods(now: now)),
);

class _Periods extends ConsumerStatefulWidget {
  const _Periods({required this.now});

  final ReportPeriod now;

  @override
  ConsumerState<_Periods> createState() => _PeriodsState();
}

class _PeriodsState extends ConsumerState<_Periods> {
  /// The days of one's own start with the ones on the screen.
  late String _from = widget.now.from;
  late String _to = widget.now.to;

  String get _today => todayOnPhone(ref.read(clockProvider));

  /// The other end moves along: the last day is never before the first, nor longer after it than the API takes.
  Future<void> _pick({required bool isFirst}) async {
    final picked = await pickDay(
      context,
      current: isFirst ? _from : _to,
      first: isFirst ? firstReportDay : _from,
      last: isFirst ? lastReportDay : lastDayFrom(_from),
      today: _today,
    );
    if (picked == null || !mounted) return;
    setState(() {
      if (!isFirst) {
        _to = picked;
        return;
      }
      _from = picked;
      final last = lastDayFrom(picked);
      if (_to.compareTo(picked) < 0) _to = picked;
      if (_to.compareTo(last) > 0) _to = last;
    });
  }

  @override
  Widget build(BuildContext context) {
    final strings = context.strings;
    return Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        AppListCard(
          children: [
            for (final choice in PeriodChoice.values)
              if (choice != PeriodChoice.own)
                Semantics(
                  selected: choice == widget.now.choice,
                  child: AppListRow(
                    key: ValueKey('period-${choice.name}'),
                    title: strings.t('reports.period.${choice.name}'),
                    trailing: choice == widget.now.choice
                        ? const Icon(LucideIcons.check, color: AppColors.primary)
                        : null,
                    onTap: () => Navigator.of(context).pop(ReportPeriod.of(choice, _today)),
                  ),
                ),
          ],
        ),
        const SectionGap(),
        Semantics(header: true, child: Text(strings.t('reports.period.own'), style: AppText.rowTitle)),
        const SizedBox(height: AppSpacing.sm),
        AppListCard(
          children: [
            PickRow(
              key: const Key('period-from'),
              title: strings.t('reports.period.first_day'),
              value: formatIsoDay(strings, _from),
              none: '',
              onPick: () => _pick(isFirst: true),
            ),
            PickRow(
              key: const Key('period-to'),
              title: strings.t('reports.period.last_day'),
              value: formatIsoDay(strings, _to),
              none: '',
              onPick: () => _pick(isFirst: false),
            ),
          ],
        ),
        const SizedBox(height: AppSpacing.md),
        AppButton(
          key: const Key('period-apply'),
          label: strings.t('reports.period.apply'),
          onPressed: () => Navigator.of(context).pop(ReportPeriod.own(_from, _to)),
        ),
      ],
    );
  }
}
