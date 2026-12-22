import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:lucide_icons_flutter/lucide_icons.dart';
import 'package:material_ui/material_ui.dart';

import '../../app/app_strings.dart';
import '../money/money.dart';
import '../money/money_formatter.dart';
import '../privacy/balance_visibility.dart';
import '../theme/app_theme.dart';
import 'app_button.dart';

export '../money/money.dart';
export '../money/money_formatter.dart' show MoneyFraction, MoneySign;

/// The one widget that shows money. Every feature uses it for every amount, so that:
///
/// - integer minor units are rendered with the currency's exponent (no float anywhere);
/// - "hide balances" masks the figure everywhere at once;
/// - the number is laid out left to right in both languages, with the currency smaller and `muted`: after the
///   number in Arabic (`4,250 ج.م`), before it in English (`EGP 4,250`) (design system §5).
///
/// For an amount inside a sentence, use `ref.watch(moneyFormatterProvider).format(money)`, which follows the same
/// rules.
class MoneyText extends ConsumerWidget {
  const MoneyText(
    this.money, {
    super.key,
    this.style = AppText.rowAmount,
    this.sign = MoneySign.auto,
    this.fraction = MoneyFraction.whenNeeded,
    this.showCurrency = true,
  });

  final Money money;

  /// One of the figure styles of [AppText]: `heroFigure`, `statFigure` or `rowAmount`.
  final TextStyle style;
  final MoneySign sign;
  final MoneyFraction fraction;
  final bool showCurrency;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final parts = ref.watch(moneyFormatterProvider).parts(money, sign: sign, fraction: fraction);
    // Incoming money is `positive` and always carries its `+`: the colour never stands alone.
    final incoming = sign == MoneySign.incoming || (sign == MoneySign.signed && money.amount > 0);
    final numberStyle = incoming && !parts.hidden ? style.copyWith(color: AppColors.positive) : style;
    final size = style.fontSize ?? AppText.rowAmount.fontSize!;
    final currencyStyle = AppText.caption.copyWith(fontSize: size >= 40 ? size * 0.48 : 13.5, height: 1.2);

    final number = Text(parts.number, style: numberStyle, textDirection: TextDirection.ltr, maxLines: 1);
    final currency = Text(parts.currency, style: currencyStyle, maxLines: 1);
    final gap = SizedBox(width: size >= 40 ? AppSpacing.md : 6);

    return Semantics(
      label: parts.hidden ? context.t('privacy.amount_hidden') : parts.text,
      excludeSemantics: true,
      child: FittedBox(
        fit: BoxFit.scaleDown,
        alignment: AlignmentDirectional.centerStart,
        child: Row(
          mainAxisSize: MainAxisSize.min,
          crossAxisAlignment: CrossAxisAlignment.baseline,
          textBaseline: TextBaseline.alphabetic,
          // The row follows the reading direction, so the first child is at the start in both languages.
          children: [
            if (!showCurrency)
              number
            else if (parts.currencyFirst) ...[
              currency,
              gap,
              number,
            ] else ...[
              number,
              gap,
              currency,
            ],
          ],
        ),
      ),
    );
  }
}

/// The quick toggle for "hide balances": an eye that every screen with amounts can put in its header.
class BalanceToggleButton extends ConsumerWidget {
  const BalanceToggleButton({super.key});

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final hidden = ref.watch(balanceHiddenProvider);
    return AppIconButton(
      icon: hidden ? LucideIcons.eyeOff : LucideIcons.eye,
      label: context.t(hidden ? 'privacy.show_balances' : 'privacy.hide_balances'),
      onPressed: () => ref.read(balanceHiddenProvider.notifier).toggle(),
    );
  }
}
