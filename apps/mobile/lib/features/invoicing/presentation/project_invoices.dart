import 'dart:async';

import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:lucide_icons_flutter/lucide_icons.dart';
import 'package:material_ui/material_ui.dart';

import '../../../app/app_strings.dart';
import '../../../core/session/session_providers.dart';
import '../../../core/widgets/widgets.dart';
import '../../contacts/contacts_feature.dart' show dueOriginsProvider;
import '../../projects/projects_feature.dart'
    show MoreButton, Project, billWorkProvider, mayBillWorkProvider, openInvoiceProvider, projectExtrasProvider;
import '../../transactions/transactions_feature.dart' show Loading, OfflineNotice;
import '../domain/invoice.dart';
import 'invoice_form_screen.dart';
import 'invoice_screen.dart';
import 'invoicing_providers.dart';
import 'parts.dart';

/// Hands the other features their way to invoices: a project shows its own and bills its work, a stage and an hour name
/// the invoice they are on, and what a client owes leads to the invoice that asks for it.
void addInvoiceLinks(WidgetRef ref) {
  ref.read(projectExtrasProvider.notifier).add((_, project) => ProjectInvoices(project));
  ref
      .read(billWorkProvider.notifier)
      .handIn(
        (context, {required project, milestoneIds = const [], withTime = false}) =>
            unawaited(writeInvoice(context, project: project, milestoneIds: milestoneIds, withTime: withTime)),
      );
  ref.read(openInvoiceProvider.notifier).handIn((context, id) => unawaited(openInvoice(context, id)));
  ref.read(dueOriginsProvider.notifier).add('invoice', (
    labelKey: 'invoices.open',
    permission: 'invoicing.view',
    open: (context, id) => unawaited(openInvoice(context, id)),
  ));
}

/// The invoices of one project, on its own screen. Shows nothing to whoever may not see invoices.
class ProjectInvoices extends ConsumerWidget {
  const ProjectInvoices(this.project, {super.key});

  final Project project;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    if (!ref.watch(canProvider('invoicing.view'))) return const SizedBox.shrink();
    final query = (show: InvoiceShow.all, search: '', projectId: project.id);
    final bill = ref.watch(mayBillWorkProvider);
    void retry() => ref.invalidate(invoiceFeedLoaderProvider(query));
    return Padding(
      key: const Key('project-invoices'),
      padding: const EdgeInsetsDirectional.only(top: AppSpacing.section),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          SectionTitle(
            title: context.t('invoices.of_project'),
            actionLabel: bill == null ? null : context.t('invoices.add'),
            onAction: bill == null ? null : () => bill(context, project: project),
          ),
          const SizedBox(height: AppSpacing.sm),
          Loading<InvoiceFeed>(
            value: ref.watch(invoiceFeedProvider(query)),
            rows: 1,
            onRetry: retry,
            builder: (context, feed) => Column(
              crossAxisAlignment: CrossAxisAlignment.stretch,
              children: [
                if (feed.fromCache) OfflineNotice(onRetry: retry),
                if (feed.items.isEmpty)
                  AppCard(
                    child: Row(
                      children: [
                        const Icon(LucideIcons.fileText, size: 20, color: AppColors.muted),
                        const SizedBox(width: AppSpacing.md),
                        Expanded(
                          child: Text(
                            context.t('invoices.none_of_project'),
                            style: AppText.body.copyWith(color: AppColors.muted),
                          ),
                        ),
                      ],
                    ),
                  )
                else
                  AppListCard(
                    children: [
                      for (final invoice in feed.items)
                        InvoiceRow(
                          key: ValueKey('project-invoice-${invoice.id}'),
                          invoice: invoice,
                          withClient: false,
                          onTap: () => openInvoice(context, invoice.id),
                        ),
                    ],
                  ),
                MoreButton(feed: feed, onMore: ref.read(invoiceFeedLoaderProvider(query).notifier).loadMore),
              ],
            ),
          ),
        ],
      ),
    );
  }
}
