import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';

import '../../../app/app_strings.dart';
import '../../../core/session/session_providers.dart';
import '../../../core/widgets/widgets.dart';
import '../../accounts/accounts_feature.dart' show pickAccount;
import '../../categories/categories_feature.dart' show CategoryKind, TagSummary, pickCategory, pickTags;
import '../../contacts/contacts_feature.dart' show ContactSummary, pickContact;
import '../../transactions/transactions_feature.dart' show Named;
import '../domain/report_query.dart';
import 'parts.dart';

/// What narrows a report down. [kind] is of the category.
typedef ReportFilters = ({Named? account, Named? contact, Named? tag, Named? category, CategoryKind kind});

/// The rights the filters of [view] need, one each: without any of them there is nothing to choose.
List<String> filterRights(ReportView view) =>
    view == ReportView.cashFlow ? const ['accounts.view'] : const ['accounts.view', 'categories.view', 'contacts.view'];

/// The filters of [view] in a sheet. Null when it was closed.
Future<ReportFilters?> pickReportFilters(
  BuildContext context, {
  required ReportView view,
  required ReportFilters now,
}) => showAppSheet<ReportFilters>(
  context,
  title: context.t('reports.filter'),
  builder: (_) => OwnerGuard(
    isSheet: true,
    child: _Filters(view: view, now: now),
  ),
);

class _Filters extends ConsumerStatefulWidget {
  const _Filters({required this.view, required this.now});

  final ReportView view;
  final ReportFilters now;

  @override
  ConsumerState<_Filters> createState() => _FiltersState();
}

class _FiltersState extends ConsumerState<_Filters> {
  late Named? _account = widget.now.account;
  late Named? _contact = widget.now.contact;
  late Named? _tag = widget.now.tag;
  late Named? _category = widget.now.category;
  late CategoryKind _kind = widget.now.kind;

  Future<void> _pickAccount() async {
    final picked = await pickAccount(context, currentId: _account?.id);
    if (picked != null && mounted) setState(() => _account = (id: picked.id, name: picked.name));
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

  Future<void> _pickTag() async {
    final now = _tag;
    final picked = await pickTags(
      context,
      selected: [if (now != null) TagSummary(id: now.id, name: now.name)],
    );
    if (picked == null || !mounted) return;
    // A report takes one: the one that was ticked last.
    final tag = picked.lastOrNull;
    setState(() => _tag = tag == null ? null : (id: tag.id, name: tag.name));
  }

  Future<void> _pickCategory(CategoryKind kind) async {
    final picked = await pickCategory(context, kind: kind, currentId: kind == _kind ? _category?.id : null);
    if (picked?.category case final category? when mounted) {
      setState(() {
        _category = (id: category.id, name: category.name);
        _kind = kind;
      });
    }
  }

  @override
  Widget build(BuildContext context) {
    PickRow row(String name, Named? value, VoidCallback onPick, VoidCallback onClear) => PickRow(
      key: Key('report-filter-$name'),
      title: context.t('reports.filter.$name'),
      value: value?.name,
      none: context.t('reports.filter.any'),
      onPick: onPick,
      onClear: () => setState(onClear),
    );
    final isCashFlow = widget.view == ReportView.cashFlow;
    final seesCategories = !isCashFlow && ref.watch(canProvider('categories.view'));
    return Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        AppListCard(
          children: [
            if (ref.watch(canProvider('accounts.view'))) row('account', _account, _pickAccount, () => _account = null),
            if (seesCategories) ...[
              // What the report by category is about is chosen on the page, and its categories are of that kind.
              for (final kind in CategoryKind.values)
                if (widget.view == ReportView.trend || kind == widget.now.kind)
                  row(
                    'category_${kind.name}',
                    kind == _kind ? _category : null,
                    () => _pickCategory(kind),
                    () => _category = null,
                  ),
              row('tag', _tag, _pickTag, () => _tag = null),
            ],
            if (!isCashFlow && ref.watch(canProvider('contacts.view')))
              row('contact', _contact, _pickContact, () => _contact = null),
          ],
        ),
        const SectionGap(),
        AppButton(
          key: const Key('report-filter-apply'),
          label: context.t('reports.filter.apply'),
          onPressed: () =>
              Navigator.of(context)
                  .pop((account: _account, contact: _contact, tag: _tag, category: _category, kind: _kind)),
        ),
      ],
    );
  }
}
