import 'dart:async';

import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:lucide_icons_flutter/lucide_icons.dart';
import 'package:material_ui/material_ui.dart';

import '../../../app/app_strings.dart';
import '../../../core/api/api_failure.dart';
import '../../../core/session/session_providers.dart';
import '../../../core/widgets/widgets.dart';
import '../../contacts/contacts_feature.dart' show isAloneProvider;
import '../../holdings/holdings_feature.dart' show WorthGaps, openOwned, typeMetalPrice;
import '../../people_ledger/people_ledger_feature.dart' show FactRow, QuietLine;
import '../../projects/projects_feature.dart' show Loaded, MoreButton, WorkFeed, workOwnerProvider;
import '../../transactions/transactions_feature.dart'
    show EyeAction, LoadError, Loading, OfflineNotice, RecordRow, RoundIcon;
import '../domain/zakat.dart';
import 'parts.dart';
import 'zakat_payment_screen.dart';
import 'zakat_profile_screen.dart';
import 'zakat_providers.dart';

/// Opens somebody's own zakat as a page. It needs `zakat.view`.
Future<void> openZakat(BuildContext context) => openOwned<void>(context, const ZakatScreen());

/// The `zakat` entry of the navigation: what somebody's zakat would be today and when it is due, how that is worked out, what
/// was paid of it, and the years before. Everything here is an estimate and says so. Nobody else sees it.
class ZakatScreen extends ConsumerWidget {
  const ZakatScreen({super.key});

  // Another workspace starts anew.
  @override
  Widget build(BuildContext context, WidgetRef ref) => _Zakat(key: ValueKey(ref.watch(workOwnerProvider)));
}

class _Zakat extends ConsumerWidget {
  const _Zakat({super.key});

  static Future<void> _refresh(WidgetRef ref) => Future.wait([
    ref.read(zakatLoaderProvider.notifier).refresh(),
    ref.read(zakatYearsLoaderProvider.notifier).refresh(),
  ]);

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final zakat = ref.watch(zakatProvider);
    final title = context.t('zakat.title');
    void retry() => ref.invalidate(zakatLoaderProvider);
    if (!zakat.hasValue && zakat.error is ForbiddenFailure) {
      return AppPage(
        title: title,
        children: [LoadError(zakat.error!, onRetry: retry)],
      );
    }
    final loaded = zakat.value;
    // Nothing is paid of what may be out of date.
    final toPay = loaded == null || loaded.stale || !ref.watch(mayPayZakatProvider) ? null : loaded.value.toPay;
    final fixed = loaded?.value.fixed;
    return AppPage(
      title: title,
      actions: const [EyeAction()],
      onRefresh: () => _refresh(ref),
      bottom: toPay == null
          ? null
          : Row(
              spacing: AppSpacing.md,
              children: [
                Expanded(
                  flex: 3,
                  child: AppButton(
                    key: const Key('zakat-paid'),
                    label: context.t(fixed == null ? 'zakat.paid' : 'zakat.paid_rest'),
                    icon: LucideIcons.check,
                    onPressed: () => payZakat(context, toPay, of: fixed),
                  ),
                ),
                Expanded(
                  flex: 2,
                  child: AppButton(
                    key: const Key('zakat-part'),
                    label: context.t('zakat.paid_part'),
                    kind: AppButtonKind.secondary,
                    onPressed: () => payZakat(context, toPay, of: fixed, isPart: true),
                  ),
                ),
              ],
            ),
      children: [
        Loading<Loaded<ZakatEstimate>>(
          value: zakat,
          onRetry: retry,
          builder: (context, loaded) => Column(
            crossAxisAlignment: CrossAxisAlignment.stretch,
            children: [
              if (loaded.stale) OfflineNotice(onRetry: () => unawaited(_refresh(ref))),
              ..._content(context, ref, loaded.value),
              _Years(without: loaded.value.notBefore, isStale: loaded.stale),
            ],
          ),
        ),
      ],
    );
  }

  List<Widget> _content(BuildContext context, WidgetRef ref, ZakatEstimate now) {
    final strings = context.strings;
    final mayChange = ref.watch(canProvider('zakat.create'));
    final fixed = now.fixed;
    // What is fixed keeps the day and the calendar it was worked out with.
    final (:on, :calendar, :hijri) = now.dueOn != null && fixed != null
        ? (on: fixed.dueOn, calendar: fixed.calendar, hijri: fixed.dueOnHijri)
        : (on: now.dueOn, calendar: now.calendar, hijri: now.dueOnHijri);
    final isLeft = fixed != null && !fixed.isPaid;
    final figure = isLeft ? fixed.open : fixed?.due ?? now.due;
    return [
      MergeSemantics(
        child: Column(
          key: const Key('zakat-hero'),
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            Text(context.t(isLeft ? 'zakat.hero_left' : 'zakat.hero'), style: AppText.heroLabel),
            if (figure == null)
              Text(context.t('zakat.no_figure'), style: AppText.sectionTitle)
            else
              MoneyText(figure, style: AppText.heroFigure),
            if (fixed != null)
              Text(
                fixed.isPaid
                    ? context.t('zakat.all_paid')
                    : context.t('zakat.some_paid', {
                        'paid': moneyWords(ref, fixed.paid),
                        'due': moneyWords(ref, fixed.due),
                      }),
                style: AppText.body,
              ),
            if (on != null)
              Text(
                context.t(on.compareTo(now.day) < 0 ? 'zakat.was_due' : 'zakat.due', {
                  'date': bothWords(strings, on, calendar, hijri),
                }),
                key: const Key('zakat-when'),
                style: AppText.body.copyWith(color: AppColors.muted),
              ),
          ],
        ),
      ),
      if (!now.hasProfile || now.dueOn == null) ...[
        const SizedBox(height: AppSpacing.lg),
        NoticeCard(
          key: const Key('zakat-first'),
          icon: LucideIcons.calendarDays,
          message: context.t(mayChange ? 'zakat.first' : 'zakat.first_viewer'),
          actionLabel: mayChange ? context.t('zakat.start') : null,
          onAction: mayChange ? () => changeZakat(context) : null,
        ),
      ],
      if (fixed == null)
        WorthGaps(
          // Without a price of the metal the card about the least amount asks for it.
          withoutPrice: now.nisab == null ? const [] : now.withoutPrice,
          currencies: now.missingCurrencies,
          onRates: () => ref.invalidate(zakatLoaderProvider),
        ),
      const SectionGap(),
      SectionTitle(
        title: context.t('zakat.how'),
        actionLabel: mayChange ? context.t('zakat.change') : null,
        onAction: mayChange ? () => changeZakat(context) : null,
      ),
      const SizedBox(height: AppSpacing.sm),
      _Breakdown(now: now),
      const SectionGap(),
      SectionTitle(title: context.t('zakat.nisab.title')),
      const SizedBox(height: AppSpacing.sm),
      _Nisab(now: now),
      if (fixed != null) ...[
        const SectionGap(),
        SectionTitle(title: context.t('zakat.payments')),
        const SizedBox(height: AppSpacing.sm),
        ZakatPayments(fixed.payments),
      ],
      const SizedBox(height: AppSpacing.md),
      QuietLine(icon: LucideIcons.info, text: context.t('zakat.ask')),
      if (!ref.watch(isAloneProvider)) QuietLine(icon: LucideIcons.lock, text: context.t('zakat.only_you')),
    ];
  }
}

/// How it is worked out, line by line: of today, or as it was when something was paid.
class _Breakdown extends StatelessWidget {
  const _Breakdown({required this.now});

  final ZakatEstimate now;

  @override
  Widget build(BuildContext context) {
    final fixed = now.fixed;
    final (:counted, :deducted, :zakatable) = fixed == null
        ? (counted: now.counted, deducted: now.deducted, zakatable: now.zakatable)
        : (counted: fixed.counted, deducted: fixed.deducted, zakatable: fixed.zakatable);
    final due = fixed?.due ?? now.due;
    final off = deducted.fold(0, (sum, group) => sum + group.amount.amount);
    return Column(
      key: const Key('zakat-breakdown'),
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        AppListCard(
          children: [
            for (final group in counted)
              FactRow(
                key: ValueKey('counts-${group.kind}'),
                label: groupWords(context.strings, group),
                value: MoneyText(group.amount),
              ),
            if (deducted.isNotEmpty)
              FactRow(
                key: const Key('counts-owed'),
                label: context.t('zakat.owed'),
                value: MoneyText(Money(-off, zakatable.currency)),
              ),
            FactRow(
              key: const Key('counts-all'),
              label: context.t('zakat.counts'),
              value: MoneyText(zakatable),
              strong: true,
            ),
            if (due != null && due.amount > 0)
              FactRow(
                key: const Key('counts-due'),
                label: context.t('zakat.part', {'rate': fixed?.calendar.rate ?? now.rate}),
                value: MoneyText(due),
                strong: true,
              ),
          ],
        ),
        if (fixed != null)
          Padding(
            padding: const EdgeInsetsDirectional.only(top: AppSpacing.sm),
            child: Text(
              context.t('zakat.kept_on', {'date': formatIsoDay(context.strings, fixed.madeOn)}),
              style: AppText.caption,
            ),
          ),
      ],
    );
  }
}

/// Whether somebody has more than the least amount for zakat, or what is missing to say it.
class _Nisab extends ConsumerWidget {
  const _Nisab({required this.now});

  final ZakatEstimate now;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final mayPrice = ref.watch(canProvider('holdings.manage'));
    final amount = now.nisab;
    // By which metal somebody goes is only asked when the answer does not say it. Gold is what most go by.
    final basis = now.basis ?? ref.watch(zakatProfileProvider).value?.value.basis ?? NisabBasis.gold;
    return AppCard(
      key: const Key('nisab'),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          Text(
            amount == null
                ? context.t('zakat.nisab.unknown_${basis.name}')
                : context.t('zakat.nisab.${now.isDue ? 'more' : 'less'}_${basis.name}', {
                    'amount': moneyWords(ref, amount),
                  }),
            style: AppText.body,
          ),
          if (amount == null && mayPrice)
            Align(
              alignment: AlignmentDirectional.centerStart,
              child: AppButton(
                key: const Key('nisab-price'),
                label: context.t('worth.price.type_${basis.name}'),
                kind: AppButtonKind.text,
                expand: false,
                onPressed: () => typeMetalPrice(context, metal: basis.metal, karat: basis.karat),
              ),
            )
          else if (amount == null)
            Text(context.t('worth.missing.price_ask'), style: AppText.body.copyWith(color: AppColors.muted))
          else if (now.isBlocked && now.isDue && ref.watch(mayPayZakatProvider))
            Padding(
              padding: const EdgeInsetsDirectional.only(top: AppSpacing.sm),
              child: Text(context.t('zakat.blocked'), style: AppText.caption),
            ),
        ],
      ),
    );
  }
}

/// The years before, the latest first. What is left of one can still be paid.
class _Years extends ConsumerWidget {
  const _Years({required this.without, required this.isStale});

  /// The one that stands above.
  final String? without;
  final bool isStale;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final years = ref.watch(zakatYearsProvider);
    final shown = years.value?.items.where((one) => one.id != without).toList();
    // There is nothing to say about the first year.
    if (shown != null && shown.isEmpty && years.value!.nextCursor == null) return const SizedBox.shrink();
    final mayPay = ref.watch(mayPayZakatProvider) && !isStale && !(years.value?.fromCache ?? false);
    return Column(
      key: const Key('zakat-before'),
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        const SectionGap(),
        SectionTitle(title: context.t('zakat.before.title')),
        const SizedBox(height: AppSpacing.sm),
        Loading<WorkFeed<ZakatCalculation>>(
          value: years,
          rows: 1,
          onRetry: () => ref.invalidate(zakatYearsLoaderProvider),
          builder: (context, feed) => Column(
            crossAxisAlignment: CrossAxisAlignment.stretch,
            children: [
              if (shown!.isNotEmpty) AppListCard(children: [for (final one in shown) _year(context, ref, one, mayPay)]),
              MoreButton(feed: feed, onMore: ref.read(zakatYearsLoaderProvider.notifier).loadMore),
            ],
          ),
        ),
      ],
    );
  }

  Widget _year(BuildContext context, WidgetRef ref, ZakatCalculation one, bool mayPay) {
    final strings = context.strings;
    final payments = one.payments;
    return Column(
      key: ValueKey('year-${one.id}'),
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        RecordRow(
          leading: RoundIcon(one.isPaid ? LucideIcons.check : LucideIcons.heartHandshake),
          title: one.year,
          lines: [
            if (one.due.amount <= 0) Text(context.t('zakat.before.nothing_due'), style: AppText.caption),
            for (final payment in payments)
              Text(
                payments.length == 1
                    ? paidWords(strings, payment)
                    : context.t('zakat.before.payment', {
                        'paid': paidWords(strings, payment),
                        'amount': moneyWords(ref, payment.amount),
                      }),
                style: AppText.caption,
              ),
            if (one.open.amount > 0)
              Text(context.t('zakat.before.left', {'amount': moneyWords(ref, one.open)}), style: AppText.caption),
          ],
          amount: MoneyText(one.due),
          onTap: switch (payments) {
            [] => null,
            [final payment] => toPayment(context, ref, payment),
            _ => () => showAppSheet<void>(
              context,
              title: context.t('zakat.payments'),
              builder: (_) => ZakatPayments(payments),
            ),
          },
        ),
        if (mayPay && one.open.amount > 0)
          Padding(
            padding: const EdgeInsetsDirectional.only(start: AppSpacing.md, bottom: AppSpacing.sm),
            child: Align(
              alignment: AlignmentDirectional.centerStart,
              child: AppButton(
                key: ValueKey('pay-rest-${one.id}'),
                label: context.t('zakat.before.pay_rest'),
                kind: AppButtonKind.text,
                expand: false,
                onPressed: () => payZakat(context, one.open, of: one),
              ),
            ),
          ),
      ],
    );
  }
}
