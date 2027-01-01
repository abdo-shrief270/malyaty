import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:lucide_icons_flutter/lucide_icons.dart';
import 'package:material_ui/material_ui.dart';

import '../../../app/app_strings.dart';
import '../../../core/api/api_failure.dart';
import '../../../core/money/money_formatter.dart';
import '../../../core/widgets/widgets.dart';
import '../../projects/projects_feature.dart' show counted, isolate, wholeUnits;
import '../domain/cost_center.dart';

IconData costCenterIcon(CostCenterType type) => switch (type) {
  CostCenterType.vehicle => LucideIcons.car,
  CostCenterType.property => LucideIcons.house,
  CostCenterType.equipment => LucideIcons.laptop,
  CostCenterType.general => LucideIcons.package,
};

final _reminderIcons = [
  (RegExp(r'\boil\b|زيت', caseSensitive: false), LucideIcons.droplet),
  (RegExp('licen[cs]e|registration|رخصة|ترخيص', caseSensitive: false), LucideIcons.idCard),
  (RegExp('insurance|تأمين', caseSensitive: false), LucideIcons.shieldCheck),
];

/// A picture for the usual ones, by their title; a tool for everything else.
IconData reminderIcon(String title) =>
    _reminderIcons.where((one) => one.$1.hasMatch(title)).firstOrNull?.$2 ?? LucideIcons.wrench;

/// `90,750`, `1,250.5`
String _grouped(String number) {
  final [whole, ...fraction] = number.split('.');
  return [whole.replaceAllMapped(RegExp(r'(?<=\d)(?=(\d{3})+$)'), (_) => ','), ...fraction].join('.');
}

/// The words about cars and other things with running costs, the same on every screen.
class AssetWords {
  const AssetWords(this.strings, this._format);

  factory AssetWords.of(BuildContext context, WidgetRef ref) =>
      AssetWords(context.strings, ref.watch(moneyFormatterProvider));

  /// For a message, outside of a build.
  factory AssetWords.now(BuildContext context, WidgetRef ref) =>
      AssetWords(context.strings, ref.read(moneyFormatterProvider));

  final AppStrings strings;
  final MoneyFormatter _format;

  String _t(String key, [Map<String, Object?> values = const {}]) => strings.t(key, values);
  String money(Money money) => _format.format(money);

  /// Of an average the nearest whole amount.
  String roundMoney(Money amount) => money(wholeUnits(amount, _format.exponentOf(amount.currency)));

  String day(String day) => formatIsoDay(strings, day);
  String km(int value) => _t('cost_centers.km', {'count': _grouped('$value')});

  /// `42 litres`, `41.5 litres`. Arabic counts whole ones each their own way.
  String litres(String value) {
    final plain = plainDecimal(value);
    return plain.contains('.')
        ? _t('cost_centers.litres.other', {'count': _grouped(plain)})
        : counted(strings, 'cost_centers.litres', int.tryParse(plain) ?? 0);
  }

  /// What it is, its model and its plate.
  String about(CostCenter one) =>
      [_t('cost_centers.types.${one.type.name}'), if (one.about.isNotEmpty) isolate(one.about)].join(' · ');

  // --- logs ---------------------------------------------------------------------------------------------------

  String logTitle(AssetLog log) => log.litres == null ? _t('cost_centers.odometer') : litres(log.litres!);

  String logCaption(AssetLog log) => [day(log.day), if (log.odometer != null) km(log.odometer!)].join(' · ');

  /// Why an odometer was refused, when it does not fit that of another day. Null when that is not why.
  String? misfit(Object? why, int? typed) {
    final neighbour = why is ApiFailure ? why.details['neighbour'] : null;
    if (typed == null || neighbour is! Map) return null;
    final (on, odometer) = (neighbour['logged_on'], neighbour['odometer']);
    if (on is! String || odometer is! int) return null;
    return _t(typed < odometer ? 'cost_centers.log.below' : 'cost_centers.log.above', {
      'distance': km(odometer),
      'date': day(on),
    });
  }

  // --- reminders ----------------------------------------------------------------------------------------------

  /// `3 Mar 2027`, `at 92,000 km`, or both.
  String due(AssetReminder reminder) {
    final AssetReminder(:dueOn, :dueOdometer) = reminder;
    final at = dueOdometer == null ? null : _t('cost_centers.reminder.at', {'distance': km(dueOdometer)});
    if (dueOn == null) return at ?? '';
    return at == null ? day(dueOn) : _t('cost_centers.reminder.either', {'date': day(dueOn), 'distance': at});
  }

  /// `in 1,250 km`, `5 days late`. Null when nobody knows how far it is, and when it is done.
  String? left(AssetReminder reminder) {
    if (reminder.isDone) return null;
    if (reminder.state == ReminderState.snoozed) {
      final until = reminder.snoozedUntil;
      return until == null ? null : _t('cost_centers.reminder.snoozed', {'date': day(until)});
    }
    final nearer = reminder.nearer;
    if (nearer == null) return null;
    final (:isDistance, :left, isSoon: _) = nearer;
    if (isDistance) {
      if (left == 0) return _t('cost_centers.reminder.reached');
      return _t(left > 0 ? 'cost_centers.reminder.in_distance' : 'cost_centers.reminder.distance_late', {
        'distance': km(left.abs()),
      });
    }
    return switch (left) {
      0 => _t('cost_centers.reminder.today'),
      1 => _t('cost_centers.reminder.tomorrow'),
      > 0 => counted(strings, 'cost_centers.reminder.in_days', left),
      _ => counted(strings, 'cost_centers.reminder.days_late', -left),
    };
  }

  String everyMonths(int count) => counted(strings, 'cost_centers.reminder.every_months', count);

  /// `every 12 months`, `every 10,000 km`, or both. Empty when it is for once.
  String repeats(AssetReminder reminder) => [
    if (reminder.repeatMonths case final months?) everyMonths(months),
    if (reminder.repeatDistance case final distance?)
      _t('cost_centers.reminder.every_distance', {'distance': km(distance)}),
  ].join(' · ');
}
