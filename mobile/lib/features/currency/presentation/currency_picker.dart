import 'dart:async';

import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:lucide_icons_flutter/lucide_icons.dart';
import 'package:material_ui/material_ui.dart';

import '../../../app/app_strings.dart';
import '../../../core/api/api_failure.dart';
import '../../../core/session/session_providers.dart';
import '../../../core/widgets/widgets.dart';
import '../domain/currency.dart';
import 'currency_providers.dart';
import 'parts.dart';

/// Picks a currency in a sheet: the workspace's base currency first, then the big ones and the region's, then the rest,
/// with a search by code and by name in both languages. [current] is marked; [exclude] holds codes that make no sense
/// here. Works while the module is off. Returns null when the sheet was closed without a choice.
Future<Currency?> pickCurrency(BuildContext context, {String? current, Set<String> exclude = const {}}) =>
    showModalBottomSheet<Currency>(
      context: context,
      isScrollControlled: true,
      useSafeArea: true,
      builder: (_) => _CurrencyPicker(current: current, exclude: exclude),
    );

class _CurrencyPicker extends ConsumerStatefulWidget {
  const _CurrencyPicker({required this.current, required this.exclude});

  final String? current;
  final Set<String> exclude;

  @override
  ConsumerState<_CurrencyPicker> createState() => _CurrencyPickerState();
}

class _CurrencyPickerState extends ConsumerState<_CurrencyPicker> {
  String _query = '';

  @override
  void initState() {
    super.initState();
    final loader = ref.read(currenciesProvider.notifier);
    scheduleMicrotask(loader.retryIfNeeded);
  }

  @override
  Widget build(BuildContext context) {
    const gutter = AppSpacing.gutter;
    final currencies = ref.watch(currenciesProvider);
    return Padding(
      padding: EdgeInsetsDirectional.only(bottom: MediaQuery.viewInsetsOf(context).bottom),
      child: SizedBox(
        height: MediaQuery.sizeOf(context).height * 0.9,
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            Padding(
              padding: const EdgeInsetsDirectional.symmetric(horizontal: gutter),
              child: Semantics(
                header: true,
                child: Text(context.t('rates.pick_currency'), style: AppText.sectionTitle),
              ),
            ),
            Padding(
              padding: const EdgeInsetsDirectional.fromSTEB(gutter, AppSpacing.sm, gutter, AppSpacing.sm),
              child: AppTextField(
                key: const Key('currency-search'),
                label: context.t('common.search'),
                textInputAction: TextInputAction.search,
                onChanged: (text) => setState(() => _query = text),
              ),
            ),
            Expanded(
              child: switch (currencies) {
                AsyncValue(:final value?) => _list(context, value),
                _ => SingleChildScrollView(
                  padding: const EdgeInsetsDirectional.symmetric(horizontal: gutter),
                  child: currencies.hasError && !currencies.isLoading
                      ? ErrorState.of(
                          context,
                          currencies.error!,
                          onRetry: currencies.error is ForbiddenFailure
                              ? null
                              : () => ref.invalidate(currenciesProvider),
                        )
                      : const LoadingBlocks(rows: 5),
                ),
              },
            ),
          ],
        ),
      ),
    );
  }

  Widget _list(BuildContext context, CurrencyList list) {
    final base = ref.watch(currentWorkspaceProvider)?.baseCurrency;
    final found = mainFirst(
      list.all.where((c) => !widget.exclude.contains(c.code) && currencyMatches(_query, c.code, c)),
      (currency) => currency.code,
      base: base,
    );
    final notice = list.fromCache ? 1 : 0;
    if (found.isEmpty) {
      return SingleChildScrollView(
        padding: const EdgeInsetsDirectional.symmetric(horizontal: AppSpacing.gutter),
        child: EmptyState(message: context.t('common.no_match')),
      );
    }
    return ListView.builder(
      padding: const EdgeInsetsDirectional.only(bottom: AppSpacing.lg),
      itemCount: found.length + notice,
      itemBuilder: (context, index) {
        if (index < notice) {
          return const Padding(
            padding: EdgeInsetsDirectional.symmetric(horizontal: AppSpacing.gutter),
            child: OfflineNotice(),
          );
        }
        final currency = found[index - notice];
        return AppListRow(
          key: ValueKey('pick-${currency.code}'),
          title: currency.name,
          caption: currency.code,
          status: currency.code == base ? context.t('workspace.base_currency') : null,
          statusColor: AppColors.muted,
          trailing: currency.code != widget.current
              ? null
              : Semantics(
                  label: context.t('common.selected'),
                  child: const Icon(LucideIcons.check, color: AppColors.primary),
                ),
          onTap: () => Navigator.of(context).pop(currency),
        );
      },
    );
  }
}
