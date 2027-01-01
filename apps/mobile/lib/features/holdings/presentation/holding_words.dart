import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:lucide_icons_flutter/lucide_icons.dart';
import 'package:material_ui/material_ui.dart';

import '../../../app/app_strings.dart';
import '../../../core/money/money_formatter.dart';
import '../../../core/widgets/widgets.dart';
import '../../contacts/contacts_feature.dart' show isAloneProvider;
import '../../projects/projects_feature.dart' show counted, isolate;
import '../../transactions/transactions_feature.dart' show Named, todayOnPhone;
import '../domain/holding.dart';

/// The icon of a type of holding, or of `accounts`.
IconData holdingIcon(String kind) => switch (kind) {
  'accounts' => LucideIcons.wallet,
  'gold' => LucideIcons.gem,
  'certificate' || 'deposit' => LucideIcons.landmark,
  'vehicle' => LucideIcons.car,
  'property' => LucideIcons.house,
  'equipment' => LucideIcons.wrench,
  _ => LucideIcons.package,
};

/// `12.5 g`. Arabic counts grams each their own way.
String weightWords(AppStrings strings, String grams) {
  final [whole, ...rest] = grams.split('.');
  final fraction = rest.join().replaceFirst(RegExp(r'0+$'), '');
  final count = int.tryParse(whole) ?? 0;
  if (fraction.isEmpty) return counted(strings, 'worth.grams', count);
  final grouped = whole.replaceAllMapped(RegExp(r'(?<=\d)(?=(\d{3})+$)'), (_) => ',');
  return strings.t('worth.grams.other', {'count': '$grouped.$fraction'});
}

/// The words of what somebody owns, the same in every list, on its page and on the home page.
class HoldingWords {
  const HoldingWords(this.strings, this._format, {required this.today, required this.isAlone});

  /// [today] is the day the API says it is in the workspace, where it does.
  factory HoldingWords.of(BuildContext context, WidgetRef ref, {String? today}) => HoldingWords(
    context.strings,
    ref.watch(moneyFormatterProvider).format,
    today: today ?? todayOnPhone(ref),
    isAlone: ref.watch(isAloneProvider),
  );

  final AppStrings strings;
  final String Function(Money money) _format;
  final String today;
  final bool isAlone;

  String _t(String key, [Map<String, Object?> values = const {}]) => strings.t(key, values);
  String money(Money money) => _format(money);
  String day(String day) => formatIsoDay(strings, day);

  /// `October 2026`
  String month(String day) => '${_t('date.month.${int.parse(day.substring(5, 7))}')} ${day.substring(0, 4)}';
  String weight(String grams) => weightWords(strings, grams);
  String join(Iterable<String?> parts) => parts.nonNulls.join(_t('worth.comma'));

  /// Names, each on its own beside the others.
  String names(Iterable<Named> named) => join(named.map((one) => isolate(one.name)));

  bool _isOfToday(String? day) => day == null || day.compareTo(today) >= 0;

  /// What a gram costs, and of which day when that is not today.
  String perGram(Money price, String? on) => _isOfToday(on)
      ? _t('worth.gram.today', {'price': money(price)})
      : _t('worth.gram.older', {'price': money(price), 'date': day(on!)});

  /// `12.5 g at EGP 6,200 a gram for 21 karat`, and the day of the price when that is not today.
  String reckoned(String grams, int karat, Money price, String? on) => _t(
    _isOfToday(on) ? 'worth.gram.reckoned' : 'worth.gram.reckoned_older',
    {'weight': weight(grams), 'price': money(price), 'karat': karat, if (on != null) 'date': day(on)},
  );

  String? pays(PayoutFrequency frequency, Money? amount) =>
      amount == null ? null : _t('worth.pays.${frequency.api}', {'amount': money(amount)});

  /// Where its worth comes from: an estimate, what was paid, or the price of gold.
  String basis(HoldingType type, HoldingWorth worth) {
    final HoldingWorth(basis: from, day: on, perGram: price) = worth;
    if (from == WorthBasis.price) return price == null ? _t('worth.gram.unknown') : perGram(price, on);
    final key = from == WorthBasis.estimate
        ? (isAlone ? 'estimate_own' : 'estimate')
        : type.isSavings
        ? 'put'
        : 'purchase';
    return on == null ? _t('worth.basis.${key}_undated') : _t('worth.basis.$key', {'month': month(on)});
  }

  /// One line under its name.
  String about(Holding holding) {
    final Holding(:type, :worth, :grams, :karat, :until, :payout) = holding;
    if (holding.isArchived) {
      return holding.endedOn == null ? _t('worth.ended') : _t('worth.ended_on', {'date': day(holding.endedOn!)});
    }
    if (grams != null && karat != null) {
      return join([
        _t('worth.gold', {'weight': weight(grams), 'karat': karat}),
        basis(type, worth),
      ]);
    }
    if (!type.isSavings) return basis(type, worth);
    if (holding.isOver(today)) return _t('worth.over', {'date': day(until!)});
    final paid = payout == null ? null : pays(payout.frequency, payout.amount);
    if (paid != null && payout!.frequency != PayoutFrequency.atEnd) {
      return until == null ? paid : _t('worth.until_year', {'pays': paid, 'year': until.substring(0, 4)});
    }
    final words = join([
      paid,
      if (until != null) _t('worth.until', {'date': day(until)}),
    ]);
    return words.isEmpty ? basis(type, worth) : words;
  }

  String ownedName(OwnedLine line) =>
      line.holding?.name ?? _t(line.isAccounts ? 'worth.accounts' : 'worth.types_many.${line.kind}');

  String ownedAbout(OwnedLine line) => switch (line.holding) {
    final holding? => about(holding),
    null => counted(strings, line.isAccounts ? 'worth.account_count' : 'worth.thing_count', line.count),
  };

  String owedName(OwedLine line) => line.name ?? counted(strings, 'worth.more_dues', line.count);

  String owedAbout(OwedLine line) {
    final OwedLine(:person, :paymentsLeft, day: on, :kind) = line;
    final words = join([
      // "Loan from Hany" says it already.
      if (person != null && !(line.name?.contains(person) ?? false)) isolate(person),
      if (paymentsLeft != null) counted(strings, 'worth.payments_left', paymentsLeft),
      if (on != null)
        _t(
          on.compareTo(today) < 0
              ? 'worth.was_due'
              : kind == 'due'
              ? 'worth.by'
              : 'worth.due',
          {'date': day(on)},
        ),
    ]);
    if (words.isNotEmpty) return words;
    return _t(switch (kind) {
      'account' => line.isCard ? 'worth.on_card' : 'worth.below_zero',
      'more' => 'worth.smaller',
      _ => 'worth.no_day',
    });
  }

  /// `EGP 31,200 more than a year ago`
  String? changed(Money? change) => change == null
      ? null
      : _t(
          change.amount > 0
              ? 'worth.change.more'
              : change.amount < 0
              ? 'worth.change.less'
              : 'worth.change.same',
          {'amount': money(Money(change.amount.abs(), change.currency))},
        );
}
