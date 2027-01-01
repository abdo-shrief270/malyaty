import 'dart:async';

import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:lucide_icons_flutter/lucide_icons.dart';
import 'package:material_ui/material_ui.dart';

import '../../../app/app_strings.dart';
import '../../../core/api/api_failure.dart';
import '../../../core/session/session_providers.dart';
import '../../../core/widgets/widgets.dart';
import '../../accounts/accounts_feature.dart' show AccountScreen, accountsFeature;
import '../../contacts/contacts_feature.dart' show contactsFeature, openDue;
import '../../projects/projects_feature.dart' show Loaded, workOwnerProvider;
import '../../scheduled/scheduled_feature.dart' show openScheduledItem;
import '../../transactions/transactions_feature.dart' show EyeAction, LoadError, Loading, OfflineNotice;
import '../domain/holding.dart';
import 'holding_form_screen.dart';
import 'holding_screen.dart';
import 'holding_words.dart';
import 'holdings_list_screen.dart';
import 'holdings_providers.dart';
import 'parts.dart';
import 'saving.dart';
import 'worth_chart.dart';

/// Opens what somebody owns as a page. It needs `holdings.view`.
Future<void> openWorth(BuildContext context) => openOwned<void>(context, const WorthScreen());

/// Opens the form for something new, and its page once it is there.
Future<void> addOwned(BuildContext context) async {
  final added = await addHolding(context);
  if (added != null && context.mounted) await openHolding(context, added.id);
}

/// The `holdings` entry of the navigation: all somebody owns less what they owe, how it went in a year, and what it is made
/// of. Each line leads to its record.
class WorthScreen extends ConsumerWidget {
  const WorthScreen({super.key});

  // Another workspace starts anew.
  @override
  Widget build(BuildContext context, WidgetRef ref) => _Worth(key: ValueKey(ref.watch(workOwnerProvider)));
}

class _Worth extends ConsumerWidget {
  const _Worth({super.key});

  static Future<void> _refresh(WidgetRef ref) => Future.wait([
    ref.read(netWorthLoaderProvider.notifier).refresh(),
    ref.read(netWorthHistoryLoaderProvider.notifier).refresh(),
  ]);

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final worth = ref.watch(netWorthProvider);
    final title = context.t('worth.title');
    void retry() => ref.invalidate(netWorthLoaderProvider);
    if (!worth.hasValue && worth.error is ForbiddenFailure) {
      return AppPage(
        title: title,
        children: [LoadError(worth.error!, onRetry: retry)],
      );
    }
    final canAdd = ref.watch(canProvider('holdings.create'));
    final toZakat = ref.watch(maySeeZakatProvider);
    final buttons = [
      if (canAdd)
        AppButton(
          key: const Key('worth-add'),
          label: context.t('worth.add'),
          icon: LucideIcons.plus,
          onPressed: () => addOwned(context),
        ),
      if (toZakat != null)
        AppButton(
          key: const Key('worth-zakat'),
          label: context.t('worth.to_zakat'),
          kind: AppButtonKind.secondary,
          icon: LucideIcons.heartHandshake,
          onPressed: () => toZakat(context),
        ),
    ];
    return AppPage(
      title: title,
      actions: const [EyeAction()],
      onRefresh: () => _refresh(ref),
      bottom: buttons.isEmpty
          ? null
          : Row(
              spacing: AppSpacing.md,
              children: [for (final (at, button) in buttons.indexed) Expanded(flex: 3 - at, child: button)],
            ),
      children: [
        Loading<Loaded<NetWorth>>(
          value: worth,
          onRetry: retry,
          builder: (context, loaded) => Column(
            crossAxisAlignment: CrossAxisAlignment.stretch,
            children: [
              if (loaded.stale) OfflineNotice(onRetry: () => unawaited(_refresh(ref))),
              ..._content(context, ref, loaded.value, canAdd: canAdd),
              const SectionGap(),
              Align(
                alignment: AlignmentDirectional.centerStart,
                child: AppButton(
                  key: const Key('worth-ended'),
                  label: context.t('worth.list.ended'),
                  kind: AppButtonKind.text,
                  icon: LucideIcons.archive,
                  expand: false,
                  onPressed: () => openHoldings(context, isArchived: true),
                ),
              ),
            ],
          ),
        ),
      ],
    );
  }

  List<Widget> _content(BuildContext context, WidgetRef ref, NetWorth worth, {required bool canAdd}) {
    final gaps = WorthGaps(
      withoutPrice: worth.withoutPrice,
      currencies: worth.missingCurrencies,
      leavesOut: worth.leavesOut,
      onRates: () => ref.invalidate(netWorthLoaderProvider),
    );
    if (worth.isNothing) {
      return [EmptyState(message: context.t(canAdd ? 'worth.empty' : 'worth.empty_viewer')), gaps];
    }
    final words = HoldingWords.of(context, ref, today: worth.day);
    final changed = words.changed(worth.change);
    return [
      MergeSemantics(
        child: Column(
          key: const Key('net-worth'),
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            Text(context.t('worth.net'), style: AppText.heroLabel),
            MoneyText(worth.net, style: AppText.heroFigure),
            if (changed != null) Text(changed, style: AppText.body.copyWith(color: AppColors.muted)),
          ],
        ),
      ),
      gaps,
      const SectionGap(),
      const _YearCard(),
      const SectionGap(factor: 1.5),
      _Lines(
        key: const Key('owns'),
        title: context.t('worth.owns'),
        total: worth.assets,
        empty: context.t('worth.owns_nothing'),
        rows: [
          for (final line in worth.owns)
            WorthRow(
              key: ValueKey('owned-${line.holding?.id ?? line.kind}'),
              icon: holdingIcon(line.kind),
              name: words.ownedName(line),
              about: [words.ownedAbout(line)],
              amount: line.amount,
              isPrivate: line.holding?.isPrivate ?? false,
              onTap: _owned(context, ref, line),
            ),
        ],
      ),
      const SectionGap(factor: 1.5),
      _Lines(
        key: const Key('owes'),
        title: context.t('worth.owes'),
        total: worth.liabilities,
        empty: context.t('worth.owes_nothing'),
        rows: [
          for (final (at, line) in worth.owes.indexed)
            WorthRow(
              key: ValueKey('owed-${line.id ?? '${line.kind}-$at'}'),
              icon: switch (line) {
                OwedLine(kind: 'account', isCard: false) => LucideIcons.wallet,
                OwedLine(kind: 'account' || 'scheduled') => LucideIcons.creditCard,
                OwedLine(paymentsLeft: _?) => LucideIcons.creditCard,
                _ => LucideIcons.handshake,
              },
              name: words.owedName(line),
              about: [words.owedAbout(line)],
              amount: line.amount,
              onTap: _owed(context, ref, line),
            ),
        ],
      ),
    ];
  }

  VoidCallback? _owned(BuildContext context, WidgetRef ref, OwnedLine line) {
    if (line.isAccounts) {
      return ref.watch(canProvider('accounts.view'))
          ? () => openOwned<void>(context, accountsFeature.screens['accounts']!(context))
          : null;
    }
    final type = HoldingType.values.asNameMap()[line.kind];
    return switch (line.holding) {
      final holding? => () => openHolding(context, holding.id),
      null when type != null => () => openHoldings(context, type: type),
      _ => null,
    };
  }

  /// What is of a kind that is not known here leads nowhere.
  VoidCallback? _owed(BuildContext context, WidgetRef ref, OwedLine line) {
    bool can(String right) => ref.watch(canProvider(right));
    return switch (line) {
      OwedLine(kind: 'account', :final id?) when can('accounts.view') => () async {
        await openOwned<void>(context, AccountScreen(id: id));
        // It may have another name now.
        if (context.mounted) ref.invalidate(netWorthLoaderProvider);
      },
      OwedLine(kind: 'scheduled', :final id?) when can('scheduled.view') => () => openScheduledItem(context, id),
      OwedLine(kind: 'due', :final id?) when can('dues.view') => () => openDue(context, id),
      OwedLine(kind: 'more') when can('dues.view') => () => openOwned<void>(
        context,
        contactsFeature.screens['dues']!(context),
      ),
      _ => null,
    };
  }
}

/// The lines of one side with their total.
class _Lines extends StatelessWidget {
  const _Lines({super.key, required this.title, required this.total, required this.empty, required this.rows});

  final String title;
  final Money total;
  final String empty;
  final List<Widget> rows;

  @override
  Widget build(BuildContext context) => Column(
    crossAxisAlignment: CrossAxisAlignment.stretch,
    children: [
      MergeSemantics(
        child: Row(
          spacing: AppSpacing.md,
          children: [
            Expanded(
              child: Semantics(header: true, child: Text(title, style: AppText.sectionTitle)),
            ),
            Expanded(
              child: Align(
                alignment: AlignmentDirectional.centerEnd,
                child: MoneyText(total, style: AppText.statFigure),
              ),
            ),
          ],
        ),
      ),
      const SizedBox(height: AppSpacing.sm),
      if (rows.isEmpty)
        Text(empty, style: AppText.body.copyWith(color: AppColors.muted))
      else
        AppListCard(children: rows),
    ],
  );
}

/// The net worth of the last twelve months, as a line or as a list of the same numbers.
class _YearCard extends ConsumerStatefulWidget {
  const _YearCard();

  @override
  ConsumerState<_YearCard> createState() => _YearCardState();
}

class _YearCardState extends ConsumerState<_YearCard> {
  bool _isList = false;

  @override
  Widget build(BuildContext context) {
    final history = ref.watch(netWorthHistoryProvider);
    final words = HoldingWords.of(context, ref);
    final points = history.value?.value.points ?? const <NetWorthPoint>[];
    return Column(
      key: const Key('worth-year'),
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        SectionTitle(
          title: context.t('worth.chart.title'),
          actionLabel: points.length > 1 ? context.t(_isList ? 'worth.chart.as_line' : 'worth.chart.as_table') : null,
          onAction: () => setState(() => _isList = !_isList),
        ),
        const SizedBox(height: AppSpacing.sm),
        Loading<Loaded<NetWorthHistory>>(
          value: history,
          rows: 2,
          onRetry: () => ref.invalidate(netWorthHistoryLoaderProvider),
          builder: (context, loaded) {
            final NetWorthHistory(:points, :missingCurrencies, :withoutPrice) = loaded.value;
            return Column(
              crossAxisAlignment: CrossAxisAlignment.stretch,
              children: [
                if (points.length < 2)
                  Text(context.t('worth.chart.starts'), style: AppText.body.copyWith(color: AppColors.muted))
                else if (_isList)
                  AppListCard(
                    children: [
                      for (final point in points.reversed)
                        WorthRow(
                          key: ValueKey('point-${point.day}'),
                          name: words.day(point.day),
                          about: [
                            '${context.t('worth.owns')} ${words.money(point.assets)}',
                            '${context.t('worth.owes')} ${words.money(point.liabilities)}',
                          ],
                          amount: point.net,
                        ),
                    ],
                  )
                else
                  AppCard(
                    child: WorthChart(
                      points: [for (final point in points) (day: point.day, amount: point.net.amount)],
                      currency: points.last.net.currency,
                      label: context.t('worth.chart.label'),
                      // The API says that the last point is today.
                      endsToday: true,
                      lines: (at) => [
                        (text: context.t('worth.owns'), amount: points[at].assets),
                        (text: context.t('worth.owes'), amount: points[at].liabilities),
                      ],
                    ),
                  ),
                if (missingCurrencies.isNotEmpty)
                  _note('worth.chart.missing', {'currencies': words.join(missingCurrencies)}),
                if (withoutPrice.isNotEmpty) _note('worth.missing.price', {'names': words.names(withoutPrice)}),
              ],
            );
          },
        ),
      ],
    );
  }

  Widget _note(String key, Map<String, String> values) => Padding(
    padding: const EdgeInsetsDirectional.only(top: AppSpacing.sm, start: AppSpacing.xs),
    child: Text(context.t(key, values), key: ValueKey(key), style: AppText.caption),
  );
}
