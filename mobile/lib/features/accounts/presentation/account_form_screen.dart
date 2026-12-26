import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:lucide_icons_flutter/lucide_icons.dart';
import 'package:material_ui/material_ui.dart';

import '../../../app/app_strings.dart';
import '../../../app/workspace/choice_screen.dart' show currencyName;
import '../../../core/api/api_failure.dart';
import '../../../core/api/json.dart';
import '../../../core/privacy/balance_visibility.dart';
import '../../../core/session/session_providers.dart';
import '../../../core/text/digits.dart';
import '../../../core/widgets/widgets.dart';
import '../../currency/currency_feature.dart';
import '../domain/account.dart';
import 'accounts_providers.dart';
import 'holder_sheet.dart';
import 'module_notice.dart';
import 'parts.dart';

/// Opens the form for a new account and returns it once it is saved, or null.
Future<Account?> addAccount(BuildContext context) =>
    Navigator.of(context).push(MaterialPageRoute<Account>(builder: (_) => const AccountFormScreen()));

/// A new account, or another name, currency, opening balance or bank for one that exists. The type comes first, because
/// it decides what is asked: a card asks what is owed on it, a custody who holds it. The type and the holder are chosen
/// once. Who sees an account that exists is changed on its own screen, where that is explained.
class AccountFormScreen extends ConsumerStatefulWidget {
  const AccountFormScreen({super.key, this.account});

  /// Null for a new one.
  final Account? account;

  @override
  ConsumerState<AccountFormScreen> createState() => _AccountFormScreenState();
}

class _AccountFormScreenState extends ConsumerState<AccountFormScreen> {
  late final String _owner;
  late final _name = TextEditingController(text: widget.account?.name);
  late final _institution = TextEditingController(text: widget.account?.institution);
  late final _lastFour = TextEditingController(text: widget.account?.lastFour);
  late AccountType? _type = widget.account?.type;
  late String _currency;

  /// As it stands in the field: zero or more, or null while there is no amount in it. [_belowZero] and the type say which
  /// way it goes.
  late Money? _amount = switch (widget.account?.openingBalance) {
    null => null,
    final opening => Money(opening.amount.abs(), opening.currency),
  };
  late bool _belowZero = widget.account?.openingBalance.isNegative ?? false;

  /// Null for today, whichever day that is in the workspace.
  late String? _openingOn = widget.account?.openingOn;
  bool _private = false;

  /// Null until somebody chooses: it follows the type.
  late bool? _spend = widget.account?.inSafeToSpend;
  AccountHolder? _holder;

  /// While balances are hidden, the opening balance of an account shows only when it is asked for.
  bool _revealed = false;

  late final List<Object?> _untouched;
  bool _busy = false;
  Object? _error;

  static const _firstDay = '1900-01-01';

  /// As many digits as no name of a bank has and every card and account number has, as in the API.
  static const _numberDigits = 8;

  /// Everything somebody could be sorry to lose. A type alone is one tap.
  List<Object?> get _now => [
    _name.text,
    _institution.text,
    _lastFour.text,
    _currency,
    _amount,
    _belowZero,
    _openingOn,
    _private,
    _spend,
    _holder,
  ];

  bool get _isTouched {
    final now = _now;
    return now.indexed.any((entry) => entry.$2 != _untouched[entry.$1]);
  }

  @override
  void initState() {
    super.initState();
    _owner = ref.read(accountsOwnerProvider);
    _currency =
        widget.account?.currency ??
        ref.read(capabilitiesProvider).value?.baseCurrency ??
        ref.read(currentWorkspaceProvider)?.baseCurrency ??
        '';
    _untouched = _now;
    for (final field in [_name, _institution, _lastFour]) {
      // Whether something would be lost by leaving follows the typing.
      field.addListener(() => setState(() {}));
    }
  }

  @override
  void dispose() {
    _name.dispose();
    _institution.dispose();
    _lastFour.dispose();
    super.dispose();
  }

  /// The bank and the last digits are asked where there are any. What such a field holds counts only while it shows.
  bool get _showsInstitution => (_type?.hasInstitution ?? false) || widget.account?.institution != null;

  bool get _showsLastFour => (_type?.hasInstitution ?? false) || widget.account?.lastFour != null;

  bool get _inSafeToSpend => _spend ?? _type!.isSpendable;

  /// The opening balance with its sign: what is owed on a card and what is below zero is a negative number.
  Money? get _openingBalance => switch (_amount) {
    null => null,
    final amount => Money(_type == AccountType.creditCard || _belowZero ? -amount.amount : amount.amount, _currency),
  };

  static String? _orNull(TextEditingController field) => field.text.trim().isEmpty ? null : field.text.trim();

  /// The form as the API takes it. For an account that exists, only what is different.
  Json _body() {
    final before = widget.account;
    final institution = _showsInstitution ? _orNull(_institution) : null;
    final lastFour = _showsLastFour ? _orNull(_lastFour) : null;
    if (before == null) {
      return {
        'type': _type!.key,
        'name': _name.text.trim(),
        'currency': _currency,
        'opening_balance': _openingBalance!.toJson(),
        'opening_on': ?_openingOn,
        'institution': ?institution,
        'last_four': ?lastFour,
        if (_type == AccountType.custody)
          'holder_user_id': _holder!.id
        else
          'visibility': _private ? 'private' : 'workspace',
        'include_in_safe_to_spend': _inSafeToSpend,
      };
    }
    return {
      if (_name.text.trim() != before.name) 'name': _name.text.trim(),
      if (_currency != before.currency) 'currency': _currency,
      if (_openingBalance != before.openingBalance) 'opening_balance': _openingBalance!.toJson(),
      if (_openingOn != before.openingOn) 'opening_on': _openingOn,
      if (institution != before.institution) 'institution': institution,
      if (lastFour != before.lastFour) 'last_four': lastFour,
      if (_inSafeToSpend != before.inSafeToSpend) 'include_in_safe_to_spend': _inSafeToSpend,
    };
  }

  /// What the form itself can say no to. A whole card or account number never leaves the phone.
  Map<String, String> _problems() => {
    if (_name.text.trim().isEmpty) 'name': context.t('validation.required'),
    if (_type == AccountType.custody && widget.account == null && _holder == null)
      'holder_user_id': context.t('accounts.error.holder'),
    if (_amount == null) 'opening_balance': context.t('accounts.error.amount'),
    if (_showsInstitution && RegExp('[0-9]').allMatches(westernDigits(_institution.text)).length >= _numberDigits)
      'institution': context.t('accounts.error.institution'),
    if (_showsLastFour && _lastFour.text.isNotEmpty && _lastFour.text.length != 4)
      'last_four': context.t('accounts.error.last_four'),
  };

  final _places = {
    for (final field in [
      'name',
      'holder_user_id',
      'currency',
      'opening_balance',
      'opening_on',
      'institution',
      'last_four',
      'visibility',
      'include_in_safe_to_spend',
    ])
      field: GlobalKey(),
  };

  /// The fields that are on the screen, from top to bottom, and so can show a message of their own.
  List<String> get _shownFields => [
    for (final MapEntry(key: field, value: place) in _places.entries)
      if (place.currentContext != null) field,
  ];

  void _show(Object error) {
    setState(() => _error = error);
    if (error is! ValidationFailure) return;
    final field = _shownFields.where((field) => error.first(field) != null).firstOrNull;
    if (field == null) return;
    Scrollable.ensureVisible(
      _places[field]!.currentContext!,
      alignment: 0.1,
      duration: const Duration(milliseconds: 200),
      curve: Curves.easeOut,
    );
  }

  /// The message at [field] goes away once something else is in it.
  void _changed(String field) {
    final error = _error;
    if (error is! ValidationFailure || !error.fields.containsKey(field)) return;
    final others = {...error.fields}..remove(field);
    setState(() => _error = others.isEmpty ? null : ValidationFailure(message: error.message, fields: others));
  }

  Future<void> _save() async {
    final problems = _problems();
    if (problems.isNotEmpty) return _show(localValidation(problems));
    final account = widget.account;
    final body = _body();
    if (account != null && body.isEmpty) return Navigator.of(context).pop();

    // The answer may come after the user left the form or the workspace.
    final notices = AccountNotices(context);
    final container = ProviderScope.containerOf(context, listen: false);
    final strings = context.strings;
    final writer = ref.read(accountsLoaderProvider.notifier);
    bool isHere() => container.read(accountsOwnerProvider) == _owner;
    setState(() {
      _busy = true;
      _error = null;
    });
    try {
      final Account saved;
      if (account == null) {
        final answer = await writer.create(body);
        saved = answer.account;
        if (isHere()) notices.added(saved.name, answer.modulesEnabled);
      } else {
        saved = await writer.save(account.id, body);
        if (isHere()) notices.say(strings.t('common.saved'));
      }
      if (mounted) Navigator.of(context).pop(saved);
    } on ApiFailure catch (failure) {
      if (mounted) {
        _show(failure);
      } else if (isHere() && failure is! UnauthenticatedFailure) {
        notices.say(accountFailureMessage(strings, failure, adding: account == null));
      }
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  Future<void> _askToLeave(bool didPop) async {
    if (didPop) return;
    final leave = await showAppConfirm(
      context,
      title: context.t('accounts.leave_title'),
      message: context.t(_busy ? 'accounts.leave_busy' : 'accounts.leave_help'),
      confirmLabel: context.t('accounts.leave'),
      cancelLabel: context.t('accounts.stay'),
      danger: true,
    );
    if (leave && mounted) Navigator.of(context).pop();
  }

  /// Shows the fields of [type] from the top, or with null the types again. What was typed is kept.
  void _choose(AccountType? type) {
    setState(() {
      _type = type;
      _error = null;
    });
    final scroll = PrimaryScrollController.maybeOf(context);
    if (scroll?.hasClients ?? false) scroll!.jumpTo(0);
  }

  Future<void> _pickCurrency() async {
    // The field reads its digits again in the other currency, so it has to be there.
    setState(() => _revealed = true);
    final picked = await pickCurrency(context, current: _currency);
    if (picked == null || !mounted) return;
    _changed('currency');
    setState(() => _currency = picked.code);
  }

  Future<void> _pickDay(String today) async {
    final day = await pickDay(context, current: _openingOn ?? today, first: _firstDay, last: today, today: today);
    // Only the API knows which day it is in the workspace, so a new account of today names no day.
    if (day == null || !mounted) return;
    _changed('opening_on');
    setState(() => _openingOn = day == today && widget.account == null ? null : day);
  }

  Future<void> _pickHolder() async {
    final holder = await pickAccountHolder(context, currentId: _holder?.id);
    if (holder == null || !mounted) return;
    _changed('holder_user_id');
    setState(() => _holder = holder);
  }

  @override
  Widget build(BuildContext context) {
    final isNew = widget.account == null;
    final title = context.t(isNew ? 'accounts.add' : 'accounts.edit');
    // What was typed for one workspace must not be saved in another.
    if (ref.watch(accountsOwnerProvider) != _owner) {
      return AppPage(
        title: title,
        children: [EmptyState(message: context.t('accounts.moved'))],
      );
    }

    return PopScope(
      canPop: !_isTouched && !_busy,
      onPopInvokedWithResult: (didPop, _) => _askToLeave(didPop),
      child: AppPage(
        title: title,
        bottom: _type == null
            ? null
            : Column(
                mainAxisSize: MainAxisSize.min,
                crossAxisAlignment: CrossAxisAlignment.stretch,
                children: [
                  AccountError(_error, fields: _shownFields, adding: isNew),
                  AppButton(
                    key: const Key('account-save'),
                    label: context.t('common.save'),
                    loading: _busy,
                    onPressed: _save,
                  ),
                ],
              ),
        // One child, so that no field is thrown away with its text when it scrolls out of sight.
        children: [
          Column(
            crossAxisAlignment: CrossAxisAlignment.stretch,
            children: _type == null ? _types(context) : _form(context, _type!, isNew: isNew),
          ),
        ],
      ),
    );
  }

  List<Widget> _types(BuildContext context) {
    // The API takes a custody in a workspace of a company only.
    final isBusiness = ref.watch(capabilitiesProvider).value?.workspaceType == 'business';
    return [
      Semantics(header: true, child: Text(context.t('accounts.type_question'), style: AppText.sectionTitle)),
      Text(context.t('accounts.type_once'), style: AppText.caption),
      const SizedBox(height: AppSpacing.md),
      AppListCard(
        children: [
          for (final type in AccountType.values)
            if (type != AccountType.custody || isBusiness)
              AppListRow(
                key: ValueKey('account-type-${type.key}'),
                leading: AccountIcon(type),
                title: accountTypeName(context.strings, type),
                caption: context.t('accounts.type.${type.key}_help'),
                chevron: true,
                onTap: () => _choose(type),
              ),
        ],
      ),
    ];
  }

  List<Widget> _form(BuildContext context, AccountType type, {required bool isNew}) {
    final strings = context.strings;
    final isCard = type == AccountType.creditCard;
    final isCustody = type == AccountType.custody;
    final today = isoDay(ref.read(clockProvider)());
    final hidden = ref.watch(balanceHiddenProvider);
    const gap = SectionGap();

    Widget place(String field, Widget child) => KeyedSubtree(key: _places[field], child: child);
    AppListRow row(String field, String title, String caption, VoidCallback onTap, {Widget? trailing}) => AppListRow(
      key: Key('account-$field'),
      title: title,
      caption: caption,
      status: fieldError(_error, field),
      statusColor: AppColors.danger,
      trailing: trailing,
      chevron: trailing == null,
      onTap: onTap,
    );

    return [
      AppListCard(
        children: [
          AppListRow(
            key: const Key('account-type'),
            leading: AccountIcon(type),
            title: accountTypeName(strings, type),
            caption: context.t(isNew ? 'accounts.type_change' : 'accounts.type_fixed'),
            chevron: isNew,
            onTap: !isNew ? null : () => _choose(null),
          ),
          if (isCustody && isNew)
            place(
              'holder_user_id',
              row(
                'holder_user_id',
                context.t('accounts.holder'),
                '${_holder?.name ?? context.t('accounts.holder_choose')}\n${context.t('accounts.holder_once')}',
                _pickHolder,
              ),
            )
          else if (widget.account?.holder case final holder?)
            AppListRow(
              title: context.t('accounts.holder'),
              caption: '${holder.name}\n${context.t('accounts.holder_fixed')}',
            ),
        ],
      ),
      gap,
      place(
        'name',
        AppTextField(
          key: const Key('account-name'),
          controller: _name,
          label: context.t('accounts.name'),
          hint: context.t('accounts.name_hint.${type.key}'),
          error: fieldError(_error, 'name'),
          onChanged: (_) => _changed('name'),
          maxLength: 100,
          textInputAction: TextInputAction.done,
        ),
      ),
      gap,
      AppListCard(
        children: [
          place(
            'currency',
            row('currency', context.t('accounts.currency'), currencyName(strings, _currency), _pickCurrency),
          ),
        ],
      ),
      gap,
      if (hidden && !isNew && !_revealed)
        place(
          'opening_balance',
          NoticeCard(
            key: const Key('account-opening-hidden'),
            icon: LucideIcons.eyeOff,
            message: context.t('accounts.opening_hidden'),
            actionLabel: context.t('accounts.opening_reveal'),
            onAction: () => setState(() => _revealed = true),
          ),
        )
      else ...[
        place(
          'opening_balance',
          AmountField(
            key: const Key('account-opening_balance'),
            label: context.t(switch ((isNew, isCard)) {
              (true, true) => 'accounts.amount.card',
              (true, false) => 'accounts.amount',
              (false, true) => 'accounts.amount.card_edit',
              (false, false) => 'accounts.amount.edit',
            }),
            help: isNew ? null : context.t('accounts.amount.edit_help'),
            currency: _currency,
            initialAmount: _amount?.amount,
            error: fieldError(_error, 'opening_balance'),
            onChanged: (amount) {
              _changed('opening_balance');
              setState(() => _amount = amount);
            },
          ),
        ),
        if (!isCard) ...[
          const SizedBox(height: AppSpacing.sm),
          AppListCard(
            children: [
              AppSwitchRow(
                key: const Key('account-below-zero'),
                title: context.t('accounts.below_zero_choice'),
                caption: context.t('accounts.below_zero_help'),
                value: _belowZero,
                onChanged: (value) => setState(() => _belowZero = value),
              ),
            ],
          ),
        ],
      ],
      const SizedBox(height: AppSpacing.sm),
      AppListCard(
        children: [
          place(
            'opening_on',
            row(
              'opening_on',
              context.t('accounts.opening_on'),
              _openingOn == null ? context.t('accounts.today') : formatIsoDay(strings, _openingOn!),
              () => _pickDay(today),
              trailing: const Icon(LucideIcons.calendar, color: AppColors.primary),
            ),
          ),
        ],
      ),
      if (_showsInstitution) ...[
        gap,
        place(
          'institution',
          AppTextField(
            key: const Key('account-institution'),
            controller: _institution,
            label: context.t(
              type == AccountType.wallet ? 'accounts.provider_optional' : 'accounts.institution_optional',
            ),
            error: fieldError(_error, 'institution'),
            onChanged: (_) => _changed('institution'),
            maxLength: 100,
            textInputAction: TextInputAction.done,
          ),
        ),
      ],
      if (_showsLastFour) ...[
        gap,
        place(
          'last_four',
          AppTextField(
            key: const Key('account-last_four'),
            controller: _lastFour,
            label: context.t('accounts.last_four_optional'),
            help: context.t('accounts.last_four_help'),
            error: fieldError(_error, 'last_four'),
            onChanged: (_) => _changed('last_four'),
            keyboardType: TextInputType.number,
            // Never cut to four: whoever types a whole number is told that it does not belong here.
            inputFormatters: const [CodeDigitsFormatter()],
            leftToRight: true,
            textInputAction: TextInputAction.done,
          ),
        ),
      ],
      gap,
      AppListCard(
        children: [
          if (isNew && !isCustody)
            place(
              'visibility',
              AppSwitchRow(
                key: const Key('account-private'),
                title: context.t('accounts.private_choice'),
                caption: context.t(_private ? 'accounts.private_on' : 'accounts.private_off'),
                status: fieldError(_error, 'visibility'),
                statusColor: AppColors.danger,
                value: _private,
                onChanged: (value) => setState(() => _private = value),
              ),
            ),
          place(
            'include_in_safe_to_spend',
            AppSwitchRow(
              key: const Key('account-spend'),
              title: context.t('accounts.spend_choice'),
              caption: context.t(isCard ? 'accounts.spend_card' : 'accounts.spend_help'),
              status: fieldError(_error, 'include_in_safe_to_spend'),
              statusColor: AppColors.danger,
              value: _inSafeToSpend,
              onChanged: (value) => setState(() => _spend = value),
            ),
          ),
        ],
      ),
      if (isNew && isCustody) ...[
        const SizedBox(height: AppSpacing.sm),
        Text(context.t('accounts.custody_shared'), style: AppText.caption),
      ],
    ];
  }
}
