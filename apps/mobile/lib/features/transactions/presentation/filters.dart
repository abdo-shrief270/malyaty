import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';

import '../../../app/app_strings.dart';
import '../../../core/money/money_formatter.dart';
import '../../../core/session/session_providers.dart';
import '../../../core/widgets/widgets.dart';
import '../../accounts/accounts_feature.dart' show pickAccount;
import '../../categories/categories_feature.dart'
    show CategoryKind, TagSummary, categoriesProvider, pickCategory, pickTags;
import '../../contacts/contacts_feature.dart' show ContactSummary, pickContact;
import '../../currency/currency_feature.dart' show AmountField, pickCurrency, pickDay;
import '../domain/transaction.dart';
import 'entry_cost_centers.dart';
import 'entry_projects.dart';
import 'parts.dart';
import 'transactions_providers.dart';

/// What [query] asks for beside the search and the type, in words.
List<String> filterWords(BuildContext context, WidgetRef ref, TransactionQuery query) {
  final strings = context.strings;
  final TransactionQuery(:account, :status, :category, :tag, :contact, :project, :costCenter, :from, :to, :amount) =
      query;
  String money(int minor) => ref.watch(moneyFormatterProvider).format(Money(minor, amount!.currency));
  return [
    ?account?.name,
    if (status != null) strings.t('transactions.status.${status.name}'),
    ?category?.name,
    if (query.withoutCategory) strings.t('categories.pick_none'),
    ?tag?.name,
    ?contact?.name,
    ?project?.name,
    ?costCenter?.name,
    if (from != null) strings.t('transactions.filter.from_day', {'date': formatIsoDay(strings, from)}),
    if (to != null) strings.t('transactions.filter.to_day', {'date': formatIsoDay(strings, to)}),
    if (amount?.least case final least?) strings.t('transactions.filter.from_amount', {'amount': money(least)}),
    if (amount?.most case final most?) strings.t('transactions.filter.to_amount', {'amount': money(most)}),
  ];
}

/// The filters of the list in a sheet. Returns the query with what was chosen, or null when the sheet was closed.
Future<TransactionQuery?> pickFilters(BuildContext context, TransactionQuery now) => showAppSheet<TransactionQuery>(
  context,
  title: context.t('transactions.filter'),
  builder: (_) => OwnerGuard(isSheet: true, child: _Filters(now: now)),
);

class _Filters extends ConsumerStatefulWidget {
  const _Filters({required this.now});

  final TransactionQuery now;

  @override
  ConsumerState<_Filters> createState() => _FiltersState();
}

class _FiltersState extends ConsumerState<_Filters> {
  late Named? _account = widget.now.account;
  late TransactionStatus? _status = widget.now.status;
  late Named? _category = widget.now.category;

  /// The kind of [_category].
  late CategoryKind? _kind =
      ref.read(categoriesProvider).value?.find(_category?.id)?.kind ??
      widget.now.type?.categoryKind ??
      CategoryKind.expense;
  late bool _withoutCategory = widget.now.withoutCategory;
  late Named? _tag = widget.now.tag;
  late Named? _contact = widget.now.contact;
  late Named? _project = widget.now.project;
  late Named? _costCenter = widget.now.costCenter;
  late String? _from = widget.now.from;
  late String? _to = widget.now.to;
  late String _currency = widget.now.amount?.currency ?? ref.read(baseCurrencyProvider);
  late Money? _least = _money(widget.now.amount?.least);
  late Money? _most = _money(widget.now.amount?.most);

  /// A field holds something that is no amount.
  bool _leastIsWrong = false;
  bool _mostIsWrong = false;
  String? _problem;

  Money? _money(int? minor) => minor == null ? null : Money(minor, _currency);

  Future<void> _pickAccount() async {
    final picked = await pickAccount(context, currentId: _account?.id);
    if (picked != null && mounted) setState(() => _account = (id: picked.id, name: picked.name));
  }

  Future<void> _pickCategory(CategoryKind kind) async {
    final picked = await pickCategory(context, kind: kind, currentId: kind == _kind ? _category?.id : null);
    if (picked?.category case final category? when mounted) {
      setState(() {
        _category = (id: category.id, name: category.name);
        _kind = kind;
        _withoutCategory = false;
      });
    }
  }

  Future<void> _pickTag() async {
    final now = _tag;
    final picked = await pickTags(
      context,
      selected: [if (now != null) TagSummary(id: now.id, name: now.name)],
    );
    if (picked == null || !mounted) return;
    // The list looks for one: the one that was ticked last.
    final tag = picked.lastOrNull;
    setState(() => _tag = tag == null ? null : (id: tag.id, name: tag.name));
  }

  Future<void> _pickContact() async {
    final now = _contact;
    final picked = await pickContact(
      context,
      current: now == null ? null : ContactSummary(id: now.id, name: now.name),
    );
    if (picked?.contact case final contact? when mounted) {
      setState(() => _contact = (id: contact.id, name: contact.name));
    }
  }

  Future<void> _pickProject(EntryProjects projects) async {
    final picked = await projects.pick(context, currentId: _project?.id);
    if (picked != null && mounted) setState(() => _project = picked);
  }

  Future<void> _pickCostCenter(EntryProjects costCenters) async {
    final picked = await costCenters.pick(context, currentId: _costCenter?.id);
    if (picked != null && mounted) setState(() => _costCenter = picked);
  }

  /// The last day is never before the first one.
  Future<void> _pickDay({required bool isFirst}) async {
    final today = todayOnPhone(ref);
    final picked = await pickDay(
      context,
      current: (isFirst ? _from : _to) ?? today,
      first: isFirst ? firstEntryDay : _from ?? firstEntryDay,
      last: isFirst ? _to ?? lastEntryDay : lastEntryDay,
      today: today,
    );
    if (picked != null && mounted) setState(() => isFirst ? _from = picked : _to = picked);
  }

  Future<void> _pickCurrency() async {
    final picked = await pickCurrency(context, current: _currency);
    if (picked != null && mounted) setState(() => _currency = picked.code);
  }

  void _apply() {
    final (least, most) = (_least?.amount, _most?.amount);
    if (_leastIsWrong || _mostIsWrong) return;
    if (least != null && most != null && least > most) {
      return setState(() => _problem = context.t('transactions.filter.amounts_turned'));
    }
    Navigator.of(context).pop(
      TransactionQuery(
        search: widget.now.search,
        type: widget.now.type,
        account: _account,
        status: _status,
        category: _category,
        withoutCategory: _withoutCategory,
        tag: _tag,
        contact: _contact,
        project: _project,
        costCenter: _costCenter,
        from: _from,
        to: _to,
        amount: least == null && most == null ? null : (currency: _currency, least: least, most: most),
      ),
    );
  }

  @override
  Widget build(BuildContext context) {
    final strings = context.strings;
    final any = strings.t('transactions.filter.any');
    final clear = strings.t('transactions.filter.clear_one');
    final type = widget.now.type;
    final seesCategories = ref.watch(canProvider('categories.view'));
    PickRow row(String key, String title, String? value, VoidCallback onPick, VoidCallback onClear) => PickRow(
      key: Key('filter-$key'),
      title: strings.t(title),
      value: value,
      none: any,
      clearLabel: clear,
      onPick: onPick,
      onClear: () => setState(onClear),
    );
    String? day(String? day) => day == null ? null : formatIsoDay(strings, day);
    return Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        Text(strings.t('transactions.filter.status'), style: AppText.caption),
        const SizedBox(height: AppSpacing.sm),
        FilterChips(
          label: strings.t('transactions.filter.status'),
          children: [
            FilterChoice(
              key: const Key('filter-status-any'),
              label: strings.t('transactions.filter.not_cancelled'),
              selected: _status == null,
              onTap: () => setState(() => _status = null),
            ),
            for (final status in TransactionStatus.values)
              FilterChoice(
                key: ValueKey('filter-status-${status.name}'),
                label: strings.t('transactions.status.${status.name}'),
                selected: _status == status,
                onTap: () => setState(() => _status = status),
              ),
          ],
        ),
        const SectionGap(),
        AppListCard(
          children: [
            if (ref.watch(canProvider('accounts.view')))
              row('account', 'transactions.account', _account?.name, _pickAccount, () => _account = null),
            if (type != TransactionType.transfer) ...[
              if (seesCategories)
                for (final kind in CategoryKind.values)
                  if (type == null || type.categoryKind == kind)
                    row(
                      'category-${kind.name}',
                      'transactions.filter.category_${kind.name}',
                      kind == _kind ? _category?.name : null,
                      () => _pickCategory(kind),
                      () => _category = null,
                    ),
              AppSwitchRow(
                key: const Key('filter-without-category'),
                title: strings.t('categories.pick_none'),
                value: _withoutCategory,
                onChanged: (on) => setState(() {
                  _withoutCategory = on;
                  if (on) _category = null;
                }),
              ),
            ],
            if (seesCategories) row('tag', 'transactions.tag', _tag?.name, _pickTag, () => _tag = null),
            if (ref.watch(canProvider('contacts.view')))
              row('contact', 'transactions.contact', _contact?.name, _pickContact, () => _contact = null),
            // A transfer is for no project, and a cost of nothing.
            if (ref.watch(entryProjectsProvider) case final projects? when type != TransactionType.transfer)
              row(
                'project',
                'transactions.project',
                _project?.name,
                () => _pickProject(projects),
                () => _project = null,
              ),
            if (ref.watch(entryCostCentersProvider) case final costCenters? when type != TransactionType.transfer)
              row(
                'cost-center',
                'transactions.cost_center',
                _costCenter?.name,
                () => _pickCostCenter(costCenters),
                () => _costCenter = null,
              ),
            row('from', 'transactions.filter.first_day', day(_from), () => _pickDay(isFirst: true), () => _from = null),
            row('to', 'transactions.filter.last_day', day(_to), () => _pickDay(isFirst: false), () => _to = null),
          ],
        ),
        const SectionGap(),
        // The currency is asked for once: both are in it.
        AmountField(
          key: const Key('filter-least'),
          label: strings.t('transactions.filter.least'),
          currency: _currency,
          initialAmount: _least?.amount,
          emptyIsZero: true,
          onCurrencyTap: _pickCurrency,
          onChanged: (amount) => setState(() {
            _leastIsWrong = amount == null;
            _least = (amount?.amount ?? 0) == 0 ? null : amount;
            _problem = null;
          }),
        ),
        const SizedBox(height: AppSpacing.md),
        AmountField(
          key: const Key('filter-most'),
          label: strings.t('transactions.filter.most'),
          currency: _currency,
          initialAmount: _most?.amount,
          emptyIsZero: true,
          error: _problem,
          onChanged: (amount) => setState(() {
            _mostIsWrong = amount == null;
            _most = (amount?.amount ?? 0) == 0 ? null : amount;
            _problem = null;
          }),
        ),
        const SectionGap(),
        AppButton(key: const Key('filter-apply'), label: strings.t('transactions.filter.apply'), onPressed: _apply),
      ],
    );
  }
}
