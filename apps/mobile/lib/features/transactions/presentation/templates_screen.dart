import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:lucide_icons_flutter/lucide_icons.dart';
import 'package:material_ui/material_ui.dart';

import '../../../app/app_strings.dart';
import '../../../core/api/api_failure.dart';
import '../../../core/api/json.dart';
import '../../../core/session/session_providers.dart';
import '../../../core/widgets/widgets.dart';
import '../../accounts/accounts_feature.dart' show accountsProvider;
import '../../currency/currency_feature.dart' show AmountField;
import '../domain/template.dart';
import '../domain/transaction.dart';
import 'entry_form_screen.dart';
import 'parts.dart';
import 'rate_part.dart';
import 'transactions_providers.dart';
import 'transactions_screen.dart';

/// Opens the templates. It needs `transactions.view`.
Future<void> openTemplates(BuildContext context) =>
    Navigator.of(context).push(MaterialPageRoute<void>(builder: (_) => const OwnerGuard(child: _Templates())));

/// Picks a template in a sheet, to fill a form with it. Null when the sheet was closed.
Future<Template?> pickTemplate(BuildContext context) => showAppSheet<Template>(
  context,
  title: context.t('templates.pick'),
  builder: (_) => const OwnerGuard(isSheet: true, child: _TemplatePicker()),
);

/// "Spent · For everyone here".
Widget _words(BuildContext context, Template template) => Text(
  [
    typeName(context.strings, template.type),
    if (template.isFavorite) context.t('templates.favorite'),
    context.t(template.isShared ? 'templates.for_all' : 'accounts.private_choice'),
  ].join(' · '),
  style: AppText.caption,
);

Widget? _figure(Template template) => template.amount == null
    ? null
    : MoneyText(template.amount!, sign: template.type == TransactionType.income ? MoneySign.incoming : MoneySign.none);

/// What is recorded often, favourites first. One tap records it; an amount that is not in the template is asked for.
class _Templates extends ConsumerStatefulWidget {
  const _Templates();

  @override
  ConsumerState<_Templates> createState() => _TemplatesState();
}

class _TemplatesState extends ConsumerState<_Templates> {
  /// The one that is being recorded, changed or deleted. While there is one, no other tap counts.
  String? _busyId;

  /// The one whose button shows that something is on its way to the API. Not yet while its amount is asked for.
  String? _sendingId;

  /// What went wrong, under the template it went wrong with. [used] is what the template was recorded with; null when it
  /// was about something else.
  ({String id, ApiFailure error, Json? used, bool isStuck})? _failed;

  /// One key for each template until it is recorded, so that "try again" after a lost answer never records it twice.
  final _once = <String, OnceKey>{};

  Future<void> _use(Template template) async {
    if (_busyId != null) return;
    // What was typed for a try that failed is there again.
    final typed = _failed?.id == template.id ? _failed!.used : null;
    setState(() {
      _busyId = template.id;
      _failed = null;
    });
    final body = await _ask(template, typed ?? const {});
    if (!mounted) return;
    if (body == null) return setState(() => _busyId = null);
    await _record(template, body);
  }

  /// Somebody looked, and it is not in the list.
  Future<void> _useAgain(Template template, Json body) async {
    if (_busyId != null) return;
    _once[template.id]?.forget();
    setState(() {
      _busyId = template.id;
      _failed = null;
    });
    await _record(template, body);
  }

  Future<void> _record(Template template, Json body) async {
    setState(() => _sendingId = template.id);
    final messages = LateMessages(context);
    final container = ProviderScope.containerOf(context, listen: false);
    final owner = container.read(transactionsOwnerProvider);
    bool isHere() => container.read(transactionsOwnerProvider) == owner;
    final once = _once.putIfAbsent(template.id, OnceKey.new);
    try {
      final saved = await ref.read(transactionChangesProvider.notifier).use(template, body, once: once);
      if (!isHere()) return;
      messages.say(
        messages.strings.t(
          saved.status == TransactionStatus.waiting ? 'transactions.needs_approval' : 'templates.used',
          {'name': template.name},
        ),
      );
      // It stays busy and closes: a second tap finds nothing to record.
      if (mounted) closePage(context);
    } on ApiFailure catch (failure) {
      if (mounted && isPageOpen(context)) {
        final isStuck = once.isStuck(failure, ref.read(clockProvider)());
        setState(() {
          _busyId = _sendingId = null;
          _failed = (id: template.id, error: failure, used: body, isStuck: isStuck);
        });
      } else if (isHere() && failure is! UnauthenticatedFailure) {
        messages.say(leftFormMessage(messages.strings, failure, Tried.record));
      }
    }
  }

  /// Opens the form with what the template says. When it is recorded there, this screen is done too.
  Future<void> _openInForm(Template template) async {
    final saved = await addFromTemplate(context, template);
    if (saved != null && mounted) closePage(context);
  }

  /// What the template leaves open, or null when the user thought better of it. What a small question cannot settle is
  /// looked at in the form.
  Future<Json?> _ask(Template template, Json typed) async {
    final accounts = ref.read(accountsProvider).value;
    final from = accounts?.find(template.accountId);
    final to = accounts?.find(template.toAccountId);
    final isTransfer = template.type == TransactionType.transfer;
    final isKnown = from != null && (!isTransfer || to != null);
    final hasTwo = isTransfer && isKnown && from.currency != to!.currency;
    final isComplete = template.amount != null && (!hasTwo || template.received != null);
    if (template.hasAccounts && isComplete) return const {};
    if (!isKnown || template.isSplit) {
      await _openInForm(template);
      return null;
    }
    return showAppSheet<Json>(
      context,
      title: template.name,
      builder: (_) => OwnerGuard(
        isSheet: true,
        child: _Amount(
          template: template.having(typed),
          currency: from.currency,
          received: hasTwo ? to.currency : null,
        ),
      ),
    );
  }

  Future<void> _run(Template template, Future<void> Function(TemplateChanges changes) write, String done) async {
    if (_busyId != null) return;
    setState(() {
      _busyId = template.id;
      _failed = null;
    });
    try {
      await write(ref.read(templateChangesProvider.notifier));
      if (!mounted) return;
      showAppMessage(context, done);
      setState(() => _busyId = null);
    } on ApiFailure catch (failure) {
      if (!mounted) return;
      setState(() {
        _busyId = null;
        _failed = (id: template.id, error: failure, used: null, isStuck: false);
      });
    }
  }

  Future<void> _delete(Template template) async {
    final confirmed = await showAppConfirm(
      context,
      title: context.t('templates.delete_title', {'name': template.name}),
      message: context.t('templates.delete_help'),
      confirmLabel: context.t('templates.delete'),
      danger: true,
    );
    if (!confirmed || !mounted) return;
    await _run(template, (changes) => changes.delete(template.id), context.t('templates.deleted'));
  }

  @override
  Widget build(BuildContext context) {
    // What is asked for depends on the currencies of the accounts.
    ref.watch(accountsProvider);
    final templates = ref.watch(templatesProvider);
    final canCreate = ref.watch(canProvider('transactions.create'));
    void retry() => ref.invalidate(templateFeedLoaderProvider);
    return AppPage(
      title: context.t('templates.title'),
      actions: const [EyeAction()],
      onRefresh: () => ref.read(templateFeedLoaderProvider.notifier).refresh(),
      bottom: canCreate && templates.hasValue
          ? AppButton(
              key: const Key('templates-add'),
              label: context.t('templates.add'),
              icon: LucideIcons.plus,
              onPressed: _busyId == null ? () => addTemplate(context) : null,
            )
          : null,
      children: [
        Text(context.t('templates.intro'), style: AppText.body.copyWith(color: AppColors.muted)),
        const SectionGap(),
        Loading<Feed<Template>>(
          value: templates,
          onRetry: retry,
          builder: (context, feed) => Column(
            crossAxisAlignment: CrossAxisAlignment.stretch,
            children: [
              if (feed.fromCache) OfflineNotice(onRetry: retry),
              if (feed.items.isEmpty) EmptyState(message: context.t('templates.empty')),
              for (final template in feed.items) ...[
                _card(context, template, canUse: canCreate && !feed.fromCache),
                const SizedBox(height: AppSpacing.md),
              ],
            ],
          ),
        ),
      ],
    );
  }

  Widget _problem(BuildContext context, Template template) {
    final (id: _, :error, :used, :isStuck) = _failed!;
    if (used != null && mayBeRecorded(error)) {
      return Padding(
        padding: const EdgeInsetsDirectional.only(bottom: AppSpacing.md),
        child: UnsureNotice(
          error,
          isStuck: isStuck,
          onLook: () => openTransactions(context),
          onAgain: _busyId == null ? () => _useAgain(template, used) : null,
        ),
      );
    }
    // Refused for what the template says, or for what became of it: that can be put right in the form.
    final isRefused =
        error is ValidationFailure ||
        error is UnprocessableFailure ||
        error is ConflictFailure ||
        error is NotFoundFailure;
    return Column(
      crossAxisAlignment: CrossAxisAlignment.start,
      children: [
        TransactionsError(error, tried: used == null ? Tried.change : Tried.record),
        if (used != null && isRefused)
          Padding(
            padding: const EdgeInsetsDirectional.only(bottom: AppSpacing.md),
            child: AppButton(
              key: ValueKey('open-${template.id}'),
              label: context.t('templates.in_form'),
              kind: AppButtonKind.secondary,
              onPressed: _busyId == null ? () => _openInForm(template.having(used)) : null,
            ),
          ),
      ],
    );
  }

  Widget _card(BuildContext context, Template template, {required bool canUse}) {
    final failed = _failed;
    final isIdle = _busyId == null;
    return Material(
      key: ValueKey('template-${template.id}'),
      color: AppColors.surface,
      borderRadius: BorderRadius.circular(AppRadius.card),
      clipBehavior: Clip.antiAlias,
      child: OnSurface(
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.stretch,
          children: [
            RecordRow(title: template.name, lines: [_words(context, template)], amount: _figure(template)),
            if (failed != null && failed.id == template.id)
              Padding(
                padding: const EdgeInsetsDirectional.symmetric(horizontal: AppSpacing.cardPadding),
                child: _problem(context, template),
              ),
            if (canUse || template.canUpdate || template.canDelete)
              Padding(
                padding: const EdgeInsetsDirectional.fromSTEB(AppSpacing.cardPadding, 0, AppSpacing.sm, AppSpacing.md),
                child: Row(
                  children: [
                    Expanded(
                      child: canUse
                          ? AppButton(
                              key: ValueKey('use-${template.id}'),
                              label: context.t('transactions.post'),
                              kind: AppButtonKind.secondary,
                              loading: _sendingId == template.id,
                              onPressed: isIdle ? () => _use(template) : null,
                            )
                          : const SizedBox.shrink(),
                    ),
                    if (template.canUpdate || template.canDelete)
                      PopupMenuButton<VoidCallback>(
                        key: ValueKey('more-${template.id}'),
                        tooltip: context.t('templates.actions', {'name': template.name}),
                        icon: const Icon(LucideIcons.ellipsisVertical),
                        enabled: isIdle,
                        onSelected: (run) => run(),
                        itemBuilder: (_) => _menu(context, template),
                      ),
                  ],
                ),
              ),
          ],
        ),
      ),
    );
  }

  List<PopupMenuEntry<VoidCallback>> _menu(BuildContext context, Template template) => [
    if (template.canUpdate) ...[
      PopupMenuItem(
        key: const Key('template-favor'),
        value: () => _run(
          template,
          (changes) => changes.save(template.id, {'is_favorite': !template.isFavorite}),
          context.t('common.saved'),
        ),
        child: Text(context.t(template.isFavorite ? 'templates.unfavor' : 'templates.favor')),
      ),
      PopupMenuItem(
        key: const Key('template-edit'),
        value: () => changeTemplate(context, template),
        child: Text(context.t('templates.edit')),
      ),
    ],
    if (template.canDelete)
      PopupMenuItem(
        key: const Key('template-delete'),
        value: () => _delete(template),
        child: Text(context.t('templates.delete'), style: AppText.body.copyWith(color: AppColors.danger)),
      ),
  ];
}

/// Asks for what a template leaves open: the amount, and what arrives in another currency.
class _Amount extends ConsumerStatefulWidget {
  const _Amount({required this.template, required this.currency, required this.received});

  final Template template;
  final String currency;

  /// The currency of the second account, when it is another one.
  final String? received;

  @override
  ConsumerState<_Amount> createState() => _AmountState();
}

class _AmountState extends ConsumerState<_Amount> {
  late Money? _amount = widget.template.amount;
  late Money? _received = widget.template.received;
  Object? _error;

  void _go() {
    String? problem(Money? money) => switch (money?.amount) {
      null => context.t('validation.required'),
      <= 0 => context.t('transactions.error.amount'),
      > maxEntryAmount => context.t('amount.too_large'),
      _ => null,
    };
    final missing = {'amount': ?problem(_amount), if (widget.received != null) 'received': ?problem(_received)};
    if (missing.isNotEmpty) return setState(() => _error = localValidation(missing));
    Navigator.of(context)
        .pop<Json>({'amount': _amount!.toJson(), if (widget.received != null) 'received': _received!.toJson()});
  }

  @override
  Widget build(BuildContext context) {
    final hasTwo = widget.received != null;
    return Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        AmountField(
          key: const Key('use-amount'),
          label: context.t(hasTwo ? 'transactions.sent' : 'transactions.amount'),
          currency: widget.currency,
          initialAmount: _amount?.amount,
          autofocus: true,
          error: fieldError(_error, 'amount'),
          onChanged: (amount) => setState(() => _amount = amount),
          onSubmitted: hasTwo ? null : (_) => _go(),
        ),
        if (hasTwo) ...[
          const SizedBox(height: AppSpacing.md),
          AmountField(
            key: const Key('use-received'),
            label: context.t('transactions.received'),
            currency: widget.received!,
            initialAmount: _received?.amount,
            error: fieldError(_error, 'received'),
            onChanged: (amount) => setState(() => _received = amount),
          ),
          UnitPrice(sent: _amount, received: _received),
        ],
        const SizedBox(height: AppSpacing.lg),
        AppButton(key: const Key('use-confirm'), label: context.t('transactions.post'), onPressed: _go),
      ],
    );
  }
}

class _TemplatePicker extends ConsumerWidget {
  const _TemplatePicker();

  @override
  Widget build(BuildContext context, WidgetRef ref) => Loading<Feed<Template>>(
    value: ref.watch(templatesProvider),
    onRetry: () => ref.invalidate(templateFeedLoaderProvider),
    builder: (context, feed) => feed.items.isEmpty || feed.fromCache
        ? EmptyState(message: context.t(feed.fromCache ? 'home.offline' : 'templates.empty'))
        : AppListCard(
            children: [
              for (final template in feed.items)
                RecordRow(
                  key: ValueKey('pick-template-${template.id}'),
                  title: template.name,
                  lines: [_words(context, template)],
                  amount: _figure(template),
                  onTap: () => Navigator.of(context).pop(template),
                ),
            ],
          ),
  );
}
