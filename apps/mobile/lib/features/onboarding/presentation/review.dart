import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:lucide_icons_flutter/lucide_icons.dart';
import 'package:material_ui/material_ui.dart';

import '../../../app/app_strings.dart';
import '../../../app/workspace/choice_screen.dart' show currencyName;
import '../../../core/privacy/balance_visibility.dart';
import '../../../core/widgets/widgets.dart';
import '../../accounts/accounts_feature.dart' show AccountType;
import '../domain/draft.dart';
import 'onboarding_controller.dart';

/// Everything that will be made, to approve once. "Change an answer" makes the rows lead to their questions.
class Review extends ConsumerStatefulWidget {
  const Review({super.key, required this.onChange});

  /// Null while the answers are on their way.
  final ValueChanged<OnboardingStep>? onChange;

  @override
  ConsumerState<Review> createState() => _ReviewState();
}

class _ReviewState extends ConsumerState<Review> {
  bool _isChanging = false;

  @override
  Widget build(BuildContext context) {
    final draft = ref.watch(onboardingProvider);
    final strings = context.strings;
    // "You owe" would give away what a hidden figure hides.
    final hidden = ref.watch(balanceHiddenProvider);

    Widget row(String key, String label, Widget value, {OnboardingStep? step, String? caption}) {
      final change = widget.onChange;
      final onTap = _isChanging && step != null && change != null ? () => change(step) : null;
      final content = ConstrainedBox(
        constraints: const BoxConstraints(minHeight: 54),
        child: Padding(
          padding: const EdgeInsetsDirectional.symmetric(horizontal: AppSpacing.cardPadding, vertical: AppSpacing.sm),
          child: Row(
            children: [
              Expanded(
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    Text(label, style: AppText.body.copyWith(color: AppColors.muted)),
                    if (caption != null) Text(caption, style: AppText.caption),
                  ],
                ),
              ),
              const SizedBox(width: AppSpacing.md),
              Expanded(
                child: Align(alignment: AlignmentDirectional.centerEnd, child: value),
              ),
              if (_isChanging && step != null)
                Padding(
                  padding: const EdgeInsetsDirectional.only(start: AppSpacing.md),
                  child: Icon(
                    LucideIcons.pencil,
                    size: 18,
                    color: AppColors.primary,
                    semanticLabel: strings.t('onboarding.review.change_one', {'answer': label}),
                  ),
                ),
            ],
          ),
        ),
      );
      return MergeSemantics(
        key: ValueKey('review-$key'),
        child: onTap == null ? content : InkWell(onTap: onTap, child: content),
      );
    }

    Widget words(String text) => Text(text, style: AppText.rowTitle, textAlign: TextAlign.end);

    return Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        AppListCard(
          children: [
            row(
              'purpose',
              strings.t('onboarding.review.purpose'),
              words(strings.t('onboarding.purpose.${draft.purpose!.name}')),
              step: OnboardingStep.purpose,
            ),
            if (draft.purpose == Purpose.business)
              row('name', strings.t('onboarding.name.label'), words(draft.name.trim()), step: OnboardingStep.name),
            row(
              'currency',
              strings.t('onboarding.review.currency'),
              words(currencyName(strings, draft.main)),
              step: OnboardingStep.currency,
            ),
            if (draft.accounts.isEmpty)
              row(
                'accounts',
                strings.t('onboarding.review.accounts'),
                words(strings.t('onboarding.review.no_accounts')),
                step: OnboardingStep.accounts,
              ),
            for (final account in draft.accounts)
              row(
                'account-${account.tile.key}-${account.id}',
                accountNameIn(strings, draft, account),
                MoneyText(
                  Money(account.balance ?? 0, draft.currencyOf(account)),
                  sign: account.type == AccountType.creditCard ? MoneySign.none : MoneySign.auto,
                ),
                caption: !hidden && account.type == AccountType.creditCard && (account.amount ?? 0) != 0
                    ? strings.t('onboarding.review.owed')
                    : null,
                step: OnboardingStep.balances,
              ),
            if (draft.hasOtherCurrencies)
              row(
                'modules',
                strings.t('onboarding.review.modules'),
                words(strings.t('onboarding.review.other_currencies')),
              ),
          ],
        ),
        const SizedBox(height: AppSpacing.md),
        if (!_isChanging)
          AppButton(
            key: const Key('review-change'),
            label: strings.t('onboarding.review.change'),
            kind: AppButtonKind.secondary,
            icon: LucideIcons.pencil,
            onPressed: widget.onChange == null ? null : () => setState(() => _isChanging = true),
          )
        else if (draft.accounts.isNotEmpty)
          AppButton(
            key: const Key('review-accounts'),
            label: strings.t('onboarding.review.other_accounts'),
            kind: AppButtonKind.text,
            icon: LucideIcons.plus,
            onPressed: widget.onChange == null ? null : () => widget.onChange!(OnboardingStep.accounts),
          ),
        const SizedBox(height: AppSpacing.md),
        Text(strings.t('onboarding.review.note'), style: AppText.caption, textAlign: TextAlign.center),
      ],
    );
  }
}
