import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:lucide_icons_flutter/lucide_icons.dart';
import 'package:material_ui/material_ui.dart';

import '../../../app/app_strings.dart';
import '../../../core/api/api_failure.dart';
import '../../../core/session/session_providers.dart';
import '../../../core/widgets/widgets.dart';
import '../../currency/currency_feature.dart';
import '../domain/account.dart';
import 'accounts_providers.dart';
import 'module_notice.dart';
import 'parts.dart';

/// Whether the current workspace starts with this screen: nobody has added an account yet, and the user may.
final _startsHereProvider = Provider.autoDispose<AsyncValue<bool>>((ref) {
  final capabilities = ref.watch(capabilitiesProvider);
  if (!capabilities.hasValue) return capabilities.whenData((_) => false);
  if (!ref.watch(canProvider('accounts.create'))) return const AsyncData(false);
  return ref.watch(accountsProvider).whenData((list) => list.all.isEmpty);
});

/// One account that can be ticked.
class _Row {
  _Row(this.key, this.type, this.currency, {this.chosen = false}) : amount = Money(0, currency);

  /// Of its texts: `cash`, `bank`, `wallet`, `foreign`.
  final String key;
  final AccountType type;
  final name = TextEditingController();
  String currency;
  bool chosen;

  /// Null while what is typed is no amount.
  Money? amount;

  /// It is there and is not sent again.
  bool added = false;
}

/// The first accounts of a new workspace, a few at once: tick what you use and write what is in it. Everything else an
/// account can have is on its own form. What was added stays added when a later one fails. It closes itself where there
/// is nothing to start: somebody else was faster, or the user may not add accounts.
class FirstAccountsScreen extends ConsumerStatefulWidget {
  const FirstAccountsScreen({super.key});

  @override
  ConsumerState<FirstAccountsScreen> createState() => _FirstAccountsScreenState();
}

class _FirstAccountsScreenState extends ConsumerState<FirstAccountsScreen> {
  late final String _owner = ref.read(accountsOwnerProvider);
  late final List<_Row> _rows;
  bool _named = false;

  /// The form is open. It stays so while its own accounts are added.
  bool _ready = false;

  /// Somebody pressed the button: the fields that are missing say so.
  bool _checked = false;
  bool _busy = false;
  Object? _error;

  /// The row [_error] is about.
  _Row? _failed;

  @override
  void initState() {
    super.initState();
    final workspace = ref.read(currentWorkspaceProvider);
    final base = workspace?.baseCurrency ?? 'EGP';
    _rows = [
      _Row('cash', AccountType.cash, base, chosen: true),
      _Row('bank', AccountType.bank, base),
      _Row('wallet', AccountType.wallet, base),
      // Many are paid from abroad.
      if (workspace?.persona == 'freelancer') _Row('foreign', AccountType.bank, base == 'USD' ? 'EUR' : 'USD'),
    ];
  }

  @override
  void didChangeDependencies() {
    super.didChangeDependencies();
    if (_named) return;
    _named = true;
    for (final row in _rows) {
      row.name.text = context.t('accounts.start.name.${row.key}');
    }
  }

  @override
  void dispose() {
    for (final row in _rows) {
      row.name.dispose();
    }
    super.dispose();
  }

  List<_Row> get _toAdd => [
    for (final row in _rows)
      if (row.chosen && !row.added) row,
  ];

  bool get _isTouched => _toAdd.any((row) => row.amount == null || row.amount!.amount != 0);

  /// No answer came back: whether the account is there all the same.
  static Future<bool> _arrived(ProviderContainer container, _Row row, String name) async {
    try {
      final list = (await container.read(accountsLoaderProvider.future)).value;
      return !list.fromCache &&
          list.inUse.any((a) => a.name == name && a.type == row.type && a.currency == row.currency);
    } on ApiFailure {
      return false;
    }
  }

  Future<void> _save() async {
    setState(() {
      _checked = true;
      _error = null;
    });
    final rows = _toAdd;
    if (rows.any((row) => row.name.text.trim().isEmpty || row.amount == null)) return;

    // The answers may come after the user left the page or the workspace.
    final notices = AccountNotices(context);
    final container = ProviderScope.containerOf(context, listen: false);
    final writer = ref.read(accountsLoaderProvider.notifier);
    bool isHere() => container.read(accountsOwnerProvider) == _owner;
    final modules = <String>{};
    setState(() => _busy = true);
    _Row? now;
    try {
      for (final row in rows) {
        // Nothing typed for one workspace is sent to another.
        if (!isHere()) return;
        now = row;
        final name = row.name.text.trim();
        try {
          final answer = await writer.create({
            'type': row.type.key,
            'name': name,
            'currency': row.currency,
            'opening_balance': row.amount!.toJson(),
          });
          modules.addAll(answer.modulesEnabled);
        } on ApiFailure catch (failure) {
          if (!isAnswerLost(failure) || !await _arrived(container, row, name)) rethrow;
        }
        row.added = true;
        if (mounted) setState(() {});
      }
      if (!isHere()) return;
      notices.started(modules.toList());
      if (mounted) closePage<void>(context);
    } on ApiFailure catch (failure) {
      if (mounted && isPageOpen(context)) {
        setState(() {
          _error = failure;
          _failed = now;
        });
      } else if (isHere() && failure is! UnauthenticatedFailure) {
        notices.failed(failure, adding: true);
      }
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  Future<void> _pickCurrency(_Row row) async {
    final picked = await pickCurrency(context, current: row.currency);
    if (picked != null && mounted) setState(() => row.currency = picked.code);
  }

  @override
  Widget build(BuildContext context) {
    final title = context.t('accounts.start.title');
    final later = AppButton(
      key: const Key('start-later'),
      label: context.t('accounts.start.later'),
      kind: AppButtonKind.text,
      onPressed: () => Navigator.of(context).maybePop(),
    );
    // What was typed for one workspace must not be saved in another.
    if (ref.watch(accountsOwnerProvider) != _owner) {
      return AppPage(
        title: title,
        children: [EmptyState(message: context.t('accounts.moved'))],
      );
    }
    if (!_ready) {
      final startsHere = ref.watch(_startsHereProvider);
      _ready = startsHere.value ?? false;
      if (startsHere.value == false) {
        WidgetsBinding.instance.addPostFrameCallback((_) {
          if (mounted) closePage<void>(context);
        });
      }
      if (!_ready) {
        return AppPage(
          title: title,
          bottom: later,
          children: [
            if (startsHere.hasError)
              ErrorState.of(
                context,
                startsHere.error!,
                onRetry: () => ref
                  ..invalidate(capabilitiesLoaderProvider)
                  ..invalidate(accountsLoaderProvider),
              )
            else
              Semantics(
                label: context.t('common.loading'),
                child: const Column(
                  children: [
                    SkeletonBlock(height: 68),
                    SizedBox(height: AppSpacing.md),
                    SkeletonBlock(height: 68),
                  ],
                ),
              ),
          ],
        );
      }
    }

    return LeaveGuard(
      unsaved: _isTouched,
      saving: _busy,
      child: AppPage(
        title: title,
        bottom: Column(
          mainAxisSize: MainAxisSize.min,
          crossAxisAlignment: CrossAxisAlignment.stretch,
          children: [
            AccountError(_error, fields: const ['name', 'currency', 'opening_balance'], adding: true),
            AppButton(
              key: const Key('start-save'),
              label: context.t('accounts.start.submit'),
              loading: _busy,
              onPressed: _toAdd.isEmpty ? null : _save,
            ),
            later,
          ],
        ),
        // One child, so that no field is thrown away with its text when it scrolls out of sight.
        children: [
          Column(
            crossAxisAlignment: CrossAxisAlignment.stretch,
            children: [
              Text(context.t('accounts.start.text'), style: AppText.body.copyWith(color: AppColors.muted)),
              const SizedBox(height: AppSpacing.lg),
              for (final row in _rows) ...[_card(context, row), const SizedBox(height: AppSpacing.md)],
            ],
          ),
        ],
      ),
    );
  }

  Widget _card(BuildContext context, _Row row) {
    String? error(String field) => identical(_failed, row) ? fieldError(_error, field) : null;
    void change(VoidCallback apply) => setState(() {
      apply();
      if (identical(_failed, row)) _error = null;
    });
    final toggle = row.added || _busy ? null : () => change(() => row.chosen = !row.chosen);
    return Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        AppListCard(
          children: [
            MergeSemantics(
              child: AppListRow(
                key: ValueKey('start-${row.key}'),
                leading: AccountIcon(row.type),
                title: context.t('accounts.start.row.${row.key}'),
                caption: context.t('accounts.start.row.${row.key}_help'),
                status: row.added ? context.t('accounts.added', {'name': row.name.text.trim()}) : null,
                statusColor: AppColors.positive,
                trailing: row.added
                    ? const Icon(LucideIcons.circleCheck, color: AppColors.positive)
                    : Checkbox(value: row.chosen, onChanged: toggle == null ? null : (_) => toggle()),
                onTap: toggle,
              ),
            ),
          ],
        ),
        if (row.chosen && !row.added)
          Padding(
            // Under the row and not in its card: a field has the colour of a card.
            padding: const EdgeInsetsDirectional.only(top: AppSpacing.md, bottom: AppSpacing.md),
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.stretch,
              children: [
                AppTextField(
                  key: ValueKey('start-${row.key}-name'),
                  controller: row.name,
                  label: context.t('accounts.name'),
                  error: _checked && row.name.text.trim().isEmpty ? context.t('validation.required') : error('name'),
                  enabled: !_busy,
                  onChanged: (_) => change(() {}),
                  maxLength: 100,
                  textInputAction: TextInputAction.next,
                ),
                const SizedBox(height: AppSpacing.md),
                AmountField(
                  key: ValueKey('start-${row.key}-amount'),
                  label: context.t('accounts.amount'),
                  help: context.t('accounts.amount.help'),
                  currency: row.currency,
                  initialAmount: row.amount?.amount == 0 ? null : row.amount?.amount,
                  emptyIsZero: true,
                  enabled: !_busy,
                  onCurrencyTap: row.key == 'foreign' ? () => _pickCurrency(row) : null,
                  error: _checked && row.amount == null
                      ? context.t('accounts.error.amount')
                      : error('opening_balance') ?? error('currency'),
                  onChanged: (amount) => change(() => row.amount = amount),
                ),
              ],
            ),
          ),
      ],
    );
  }
}
