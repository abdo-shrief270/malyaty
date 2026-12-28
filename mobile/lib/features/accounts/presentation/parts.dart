import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:lucide_icons_flutter/lucide_icons.dart';
import 'package:material_ui/material_ui.dart';

import '../../../app/app_strings.dart';
import '../../../core/api/api_failure.dart';
import '../../../core/privacy/balance_visibility.dart';
import '../../../core/widgets/widgets.dart';
import '../domain/account.dart';
import 'accounts_providers.dart';

IconData accountIcon(AccountType type) => switch (type) {
  AccountType.cash => LucideIcons.banknote,
  AccountType.bank => LucideIcons.landmark,
  AccountType.wallet => LucideIcons.smartphone,
  AccountType.creditCard => LucideIcons.creditCard,
  AccountType.custody => LucideIcons.handCoins,
};

/// "Bank account", "Cash".
String accountTypeName(AppStrings strings, AccountType type) => strings.t('accounts.type.${type.key}');

/// The round icon of an account's type, 40 wide.
class AccountIcon extends StatelessWidget {
  const AccountIcon(this.type, {super.key});

  final AccountType type;

  @override
  Widget build(BuildContext context) => ExcludeSemantics(
    child: Container(
      width: 40,
      height: 40,
      decoration: const BoxDecoration(color: AppColors.primarySoft, shape: BoxShape.circle),
      child: Icon(accountIcon(type), size: 20, color: AppColors.primaryStrong),
    ),
  );
}

/// The words that go with a balance, or null when the figure says it all. While balances are hidden there are none:
/// "you owe" and "below zero" would give away what the figure hides.
String? balanceWords(AppStrings strings, Account account, {required bool hidden}) {
  if (hidden) return null;
  final amount = account.balance.amount;
  if (account.isCard) {
    return strings.t(switch (amount) {
      < 0 => 'accounts.owed',
      0 => 'accounts.owed_nothing',
      _ => 'accounts.paid_over',
    });
  }
  return amount < 0 ? strings.t('accounts.below_zero') : null;
}

/// The figure of an account's balance in its own currency. What is owed on a card has no minus: [balanceWords] says it.
class AccountBalance extends StatelessWidget {
  const AccountBalance(this.account, {super.key, this.style = AppText.rowAmount});

  final Account account;
  final TextStyle style;

  @override
  Widget build(BuildContext context) =>
      MoneyText(account.balance, style: style, sign: account.isCard ? MoneySign.none : MoneySign.auto);
}

/// "Only you see it", with a lock: a private account.
class PrivateMark extends StatelessWidget {
  const PrivateMark({super.key});

  @override
  Widget build(BuildContext context) => Row(
    mainAxisSize: MainAxisSize.min,
    children: [
      const Icon(LucideIcons.lock, size: 14, color: AppColors.primaryStrong),
      const SizedBox(width: AppSpacing.xs),
      Flexible(child: StatusText(context.t('accounts.private'), color: AppColors.primaryStrong)),
    ],
  );
}

/// `•••• 1234`, left to right in both languages and never on two lines.
String maskedNumber(String lastFour) => '\u2066••••\u00A0$lastFour\u2069';

/// One account in a list or a picker: its icon, its name, what tells it from the others, and the balance. With enlarged
/// text the balance goes under the name, so neither is squeezed.
class AccountRow extends ConsumerWidget {
  const AccountRow(this.account, {super.key, this.onTap, this.faded = false, this.showArchived = false, this.trailing});

  final Account account;
  final VoidCallback? onTap;

  /// Shown in `muted`: it is in the archive.
  final bool faded;

  /// Says that it is in the archive, where that is not clear from the place.
  final bool showArchived;

  /// After the balance: the mark of the chosen one.
  final Widget? trailing;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final strings = context.strings;
    final hidden = ref.watch(balanceHiddenProvider);
    final words = balanceWords(strings, account, hidden: hidden);
    final caption = [
      if (account.holder case final holder?) strings.t('accounts.held_by', {'name': holder.name}),
      ?account.institution,
      if (account.lastFour case final digits?) maskedNumber(digits),
    ].join(' · ');
    final stacked = MediaQuery.textScalerOf(context).scale(16) > 19;

    final names = Column(
      crossAxisAlignment: CrossAxisAlignment.start,
      mainAxisSize: MainAxisSize.min,
      children: [
        Text(account.name, style: faded ? AppText.rowTitle.copyWith(color: AppColors.muted) : AppText.rowTitle),
        if (caption.isNotEmpty) Text(caption, style: AppText.caption),
        if (account.isPrivate) const PrivateMark(),
        if (showArchived && account.isArchived) StatusText(context.t('accounts.in_archive'), color: AppColors.muted),
      ],
    );
    final balance = Column(
      crossAxisAlignment: stacked ? CrossAxisAlignment.start : CrossAxisAlignment.end,
      mainAxisSize: MainAxisSize.min,
      children: [
        AccountBalance(account, style: faded ? AppText.rowAmount.copyWith(color: AppColors.muted) : AppText.rowAmount),
        if (words != null)
          Text(
            words,
            textAlign: stacked ? TextAlign.start : TextAlign.end,
            style: AppText.status.copyWith(
              color: !account.isCard && account.balance.isNegative ? AppColors.attention : AppColors.muted,
            ),
          ),
      ],
    );

    return InkWell(
      onTap: onTap,
      child: ConstrainedBox(
        constraints: const BoxConstraints(minHeight: AppSpacing.rowMinHeight),
        child: Padding(
          padding: const EdgeInsetsDirectional.symmetric(horizontal: AppSpacing.cardPadding, vertical: AppSpacing.md),
          child: Row(
            children: [
              AccountIcon(account.type),
              const SizedBox(width: AppSpacing.md),
              Expanded(
                child: stacked
                    ? Column(crossAxisAlignment: CrossAxisAlignment.start, children: [names, balance])
                    : LayoutBuilder(
                        builder: (context, constraints) => Row(
                          children: [
                            Expanded(child: names),
                            const SizedBox(width: AppSpacing.md),
                            // As wide as it is, and a very large amount shrinks before the name does.
                            ConstrainedBox(
                              constraints: BoxConstraints(maxWidth: constraints.maxWidth * 0.5),
                              child: balance,
                            ),
                          ],
                        ),
                      ),
              ),
              if (trailing != null)
                Padding(
                  padding: const EdgeInsetsDirectional.only(start: AppSpacing.md),
                  child: trailing,
                ),
            ],
          ),
        ),
      ),
    );
  }
}

/// The mark at the end of the row that is chosen now.
class ChosenMark extends StatelessWidget {
  const ChosenMark({super.key});

  @override
  Widget build(BuildContext context) => Semantics(
    label: context.t('common.selected'),
    child: const Icon(LucideIcons.check, color: AppColors.primary),
  );
}

/// The error of a list, without "Try again" for a refusal: asking once more brings the same answer.
class AccountsLoadError extends StatelessWidget {
  const AccountsLoadError(this.error, {super.key, required this.onRetry});

  final Object error;
  final VoidCallback onRetry;

  @override
  Widget build(BuildContext context) =>
      ErrorState.of(context, error, onRetry: error is ForbiddenFailure ? null : onRetry);
}

/// Shown above accounts that come from the phone because the API could not be reached.
class AccountsOfflineNotice extends StatelessWidget {
  const AccountsOfflineNotice({super.key});

  @override
  Widget build(BuildContext context) => Padding(
    padding: const EdgeInsetsDirectional.only(bottom: AppSpacing.md),
    child: NoticeCard(icon: LucideIcons.wifiOff, message: context.t('home.offline')),
  );
}

/// The sentence above the button for [error]. Shows nothing without one.
class AccountError extends StatelessWidget {
  const AccountError(this.error, {super.key, this.fields = const [], this.adding = false, this.deleting = false});

  final Object? error;

  /// The fields that show a message of their own. The sentence then only sends the user to them.
  final List<String> fields;
  final bool adding;
  final bool deleting;

  @override
  Widget build(BuildContext context) {
    final error = this.error;
    if (error == null) return const SizedBox.shrink();
    final atField = error is ValidationFailure && error.fields.keys.any(fields.contains);
    return Padding(
      padding: const EdgeInsetsDirectional.symmetric(vertical: AppSpacing.md),
      child: Semantics(
        liveRegion: true,
        child: Text(
          atField
              ? context.t('accounts.error.check')
              : accountFailureMessage(context.strings, error, adding: adding, deleting: deleting),
          key: const Key('form-error'),
          style: AppText.body.copyWith(color: AppColors.danger),
        ),
      ),
    );
  }
}

/// What to say about a write that failed. [adding]: after a lost answer the account may be there already, and a second
/// try would add it twice. `account_in_use` means another thing when [deleting] than when saving.
String accountFailureMessage(AppStrings strings, Object error, {bool adding = false, bool deleting = false}) {
  if (adding && isAnswerLost(error)) return strings.t('accounts.error.maybe_added');
  if (error is ValidationFailure && error.fields.isNotEmpty) return error.first(error.fields.keys.first)!;
  return switch (error is ApiFailure ? error.code : '') {
    'account_in_use' => strings.t(deleting ? 'accounts.error.in_use' : 'accounts.error.currency_in_use'),
    'balance_out_of_range' => strings.t('accounts.error.out_of_range'),
    'not_found' => strings.t('accounts.gone'),
    _ => failureMessage(strings, error),
  };
}
