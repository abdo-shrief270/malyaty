import '../../../core/api/json.dart';
import '../../../core/money/money.dart';
import '../../scheduled/scheduled_feature.dart' show typedPercent;
import 'card.dart';

/// A percentage of the settings: how many decimals the API takes, and the most it may be.
enum CardPercent {
  least(decimals: 2, most: 100),
  interest(decimals: 4, most: 99.9999),
  cashFee(decimals: 2, most: 100),
  rewardRate(decimals: 4, most: 99.9999);

  const CardPercent({required this.decimals, required this.most});

  final int decimals;
  final double most;

  /// What somebody typed as the API takes it. An empty one is 0, but for the least, which has to be more. Null when it is
  /// none, or too much.
  String? read(String text) {
    if (text.trim().isEmpty) return this == least ? null : '0';
    final percent = typedPercent(text, decimals: decimals);
    if (percent == null) return null;
    final value = double.parse(percent);
    return value > most || (this == least && value == 0) ? null : percent;
  }
}

/// Without the zeros behind it: `18.5000` is `18.5`.
String _short(String percent) =>
    percent.contains('.') ? percent.replaceFirst(RegExp(r'0+$'), '').replaceFirst(RegExp(r'\.$'), '') : percent;

/// A cost of 0 is what an empty field means, so it is shown as one.
String _typed(String percent) => (double.tryParse(percent) ?? 0) == 0 ? '' : _short(percent);

Money? _above(Money? money) => (money?.amount ?? 0) > 0 ? money : null;

/// What the form about the settings of a card holds. Everything is sent, as the API replaces all of it.
class SettingsDraft {
  SettingsDraft(this.currency, CardSettings? settings)
    : limit = settings?.limit,
      statementDay = settings?.statementDay,
      dueDay = settings?.dueDay,
      least = _short(settings?.least ?? '5'),
      interest = _typed(settings?.interest ?? ''),
      annualFee = _above(settings?.annualFee),
      annualMonth = settings?.annualMonth,
      lateFee = _above(settings?.lateFee),
      cashFee = _typed(settings?.cashFee ?? ''),
      reward = settings?.reward ?? RewardType.none,
      rewardRate = _typed(settings?.rewardRate ?? '');

  final String currency;
  Money? limit;
  int? statementDay;
  int? dueDay;

  // Percentages as they are typed.
  String least;
  String interest;
  Money? annualFee;
  int? annualMonth;
  Money? lateFee;
  String cashFee;
  RewardType reward;
  String rewardRate;

  bool get hasAnnualFee => (annualFee?.amount ?? 0) > 0;

  /// What the API takes. Only of fields that are all right.
  Json toJson() {
    Json money(Money? money) => (money ?? Money(0, currency)).toJson();
    return {
      'limit': money(limit),
      'statement_day': statementDay,
      'due_day': dueDay,
      'min_payment_percent': CardPercent.least.read(least),
      'monthly_interest_rate': CardPercent.interest.read(interest),
      'annual_fee': money(annualFee),
      'annual_fee_month': hasAnnualFee ? annualMonth : null,
      'late_fee': money(lateFee),
      'cash_advance_fee_percent': CardPercent.cashFee.read(cashFee),
      'reward_type': reward.name,
      'reward_rate': reward == RewardType.none ? '0' : CardPercent.rewardRate.read(rewardRate),
    };
  }

  /// Whether the card has these settings already: somebody finds out after an answer that did not come.
  bool isSavedAs(CardSettings? now) {
    if (now == null) return false;
    final there = SettingsDraft(currency, now).toJson();
    final here = toJson();
    return here.entries.every((entry) => '${there[entry.key]}' == '${entry.value}');
  }
}
