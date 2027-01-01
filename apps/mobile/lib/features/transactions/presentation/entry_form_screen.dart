import 'dart:async';
import 'dart:convert';

import 'package:flutter/services.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:lucide_icons_flutter/lucide_icons.dart';
import 'package:material_ui/material_ui.dart';

import '../../../app/app_strings.dart';
import '../../../core/api/api_failure.dart';
import '../../../core/api/json.dart';
import '../../../core/money/money_formatter.dart';
import '../../../core/privacy/balance_visibility.dart';
import '../../../core/session/session_providers.dart';
import '../../../core/widgets/widgets.dart';
import '../../accounts/accounts_feature.dart' show AccountIcon, AccountList, accountsProvider, pickAccount;
import '../../attachments/attachments_feature.dart' show AttachmentFilesField, ChosenFile, uploadChosenFiles;
import '../../categories/categories_feature.dart' show CategoryIcon, categoriesProvider, pickCategory, pickTags;
import '../../contacts/contacts_feature.dart' show ContactSummary, pickContact;
import '../../currency/currency_feature.dart' show AmountField, currenciesProvider, pickDay;
import '../data/transactions_api.dart';
import '../domain/entry_draft.dart';
import '../domain/template.dart';
import '../domain/transaction.dart';
import 'entry_links.dart';
import 'entry_cost_centers.dart';
import 'entry_projects.dart';
import 'parts.dart';
import 'rate_part.dart';
import 'templates_screen.dart';
import 'transactions_providers.dart';
import 'transactions_screen.dart';

/// Opens the form for something that was spent, received or moved, with what is known already. It needs
/// `transactions.create`. Without an [accountId] it starts with the account that was used last on this phone. Returns
/// the transaction once it is saved, or null. The [project] and the [costCenter] are their ids, and are left out where the
/// form asks for none.
Future<Transaction?> addTransaction(
  BuildContext context, {
  TransactionType type = TransactionType.expense,
  String? accountId,
  Named? contact,
  String? project,
  String? costCenter,
}) => _open(
  context,
  _Record(type: type, accountId: accountId, contact: contact, project: project, costCenter: costCenter),
);

/// Opens the same form for money that is moved into the account [toId], such as what is to pay on a credit card. What
/// arrives there starts as [amount] and can be changed. [title] stands over the form, and [about] says what it is for.
Future<Transaction?> moveMoneyInto(
  BuildContext context,
  String toId, {
  required Money? amount,
  required String title,
  required String? about,
}) => _open(
  context,
  _Record(type: TransactionType.transfer, into: (id: toId, amount: amount, title: title, about: about)),
);

/// The same form filled with what [template] says, for one that has to be looked at before it can be recorded.
Future<Transaction?> addFromTemplate(BuildContext context, Template template) =>
    _open(context, _Record(type: template.type, template: template));

/// Changes [entry], as far as its `can` allows.
Future<Transaction?> changeTransaction(BuildContext context, Transaction entry) => _open(context, _Change(entry));

/// A new template by hand, or from what [entry] says.
Future<Template?> addTemplate(BuildContext context, {Transaction? entry}) =>
    _open(context, _MakeTemplate(entry: entry));

Future<Template?> changeTemplate(BuildContext context, Template template) =>
    _open(context, _MakeTemplate(template: template));

Future<T?> _open<T>(BuildContext context, _Purpose purpose) => Navigator.of(context).push(
  MaterialPageRoute<T>(
    builder: (_) => OwnerGuard(child: _EntryForm(purpose: purpose)),
  ),
);

/// What the form is open for.
sealed class _Purpose {
  const _Purpose();
}

class _Record extends _Purpose {
  const _Record({
    required this.type,
    this.accountId,
    this.contact,
    this.project,
    this.costCenter,
    this.template,
    this.into,
  });

  final TransactionType type;
  final String? accountId;
  final Named? contact;
  final String? project;
  final String? costCenter;
  final Template? template;

  /// Where a transfer goes, with what arrives there.
  final ({String id, Money? amount, String title, String? about})? into;
}

class _Change extends _Purpose {
  const _Change(this.entry);

  final Transaction entry;
}

class _MakeTemplate extends _Purpose {
  const _MakeTemplate({this.entry, this.template});

  /// What a new one is made from.
  final Transaction? entry;

  /// Null for a new one.
  final Template? template;
}

/// One form for a transaction and for a template. What an expense needs every day is in reach: the amount, an account
/// that is chosen already, and the button. The rest is below, and what is rarely needed is folded away.
class _EntryForm extends ConsumerStatefulWidget {
  const _EntryForm({required this.purpose});

  final _Purpose purpose;

  @override
  ConsumerState<_EntryForm> createState() => _EntryFormState();
}

class _EntryFormState extends ConsumerState<_EntryForm> {
  /// Null while a template is being read.
  EntryDraft? _draft;

  /// The transaction as it was, to send only what changes.
  EntryDraft? _before;

  /// The form as it opened.
  String _start = '';
  Object? _openError;

  final _description = TextEditingController();
  final _name = TextEditingController();
  late bool _isFavorite;
  late bool _isShared;

  /// The fields of the parts, by part.
  final _notes = <DraftPart, TextEditingController>{};

  /// Goes up when the form is filled from outside: the fields start anew.
  int _filled = 0;

  /// The same for the amount of a part.
  final _partFilled = <DraftPart, int>{};
  List<ChosenFile> _files = const [];
  final _once = OnceKey();

  /// The amounts of something that exists stay hidden here too, until the person wants to change them.
  late bool _amountsShown;

  /// Something was typed as an amount or a rate, also when it is none yet.
  bool _touched = false;

  /// The account the money goes into was looked up.
  bool _intoSettled = false;

  /// What was picked by hand is not replaced once the accounts are there.
  bool _accountPicked = false;
  String? _rateProblem;
  bool _more = false;
  bool _busy = false;
  Object? _error;

  /// Why nobody knows whether it was recorded. It stands there until it is, also when something else is refused later:
  /// what was sent then may still be there.
  ({ApiFailure failure, bool isStuck})? _unsure;

  /// The currency of an amount a template gave without an account.
  String? _openCurrency;

  static const _fields = [
    'name', 'type', 'account_id', 'from_account_id', 'to_account_id', 'amount', 'received', 'occurred_on', //
    'description', 'contact_id', 'tag_ids', 'fx_typed',
  ];

  _Purpose get _purpose => widget.purpose;
  bool get _isTemplate => _purpose is _MakeTemplate;
  bool get _isNew => _purpose is _Record;
  ({String id, Money? amount, String title, String? about})? get _into => switch (_purpose) {
    _Record(:final into) => into,
    _ => null,
  };
  Template? get _template => switch (_purpose) {
    _MakeTemplate(:final template) || _Record(:final template) => template,
    _Change() => null,
  };
  Tried get _tried => switch (_purpose) {
    _Record() => Tried.record,
    _MakeTemplate(template: null) => Tried.addTemplate,
    _ => Tried.change,
  };
  String get _base => ref.read(baseCurrencyProvider);

  /// What another record needs as it is: shown, and not open to change.
  Set<EntryPart> get _kept => switch (_purpose) {
    _Change(:final entry) => keptOf(ref, entry),
    _ => const {},
  };

  @override
  void initState() {
    super.initState();
    final made = _purpose is _MakeTemplate ? _template : null;
    _name.text = made?.name ?? '';
    _isFavorite = made?.isFavorite ?? false;
    _isShared = made?.isShared ?? false;
    _amountsShown = !ref.read(balanceHiddenProvider);
    if (_template == null) {
      switch (_purpose) {
        case _Record(:final type, :final contact, :final project, :final costCenter):
          _amountsShown = _amountsShown || _into?.amount == null;
          final draft = EntryDraft(type: type)
            ..amount = _into?.amount
            ..contact = contact == null ? null : ContactSummary(id: contact.id, name: contact.name);
          if (project != null && ref.read(pickedProjectsProvider) != null) draft.parts.single.setProject(project);
          if (costCenter != null && type == TransactionType.expense && ref.read(pickedCostCentersProvider) != null) {
            draft.parts.single.setCostCenter(costCenter);
          }
          _begin(draft);
        case _Change(:final entry):
          _before = EntryDraft.of(entry);
          _begin(EntryDraft.of(entry));
        case _MakeTemplate(:final entry):
          _amountsShown = _amountsShown || entry == null;
          _begin(entry == null ? EntryDraft(type: TransactionType.expense) : EntryDraft.of(entry));
          if (entry != null) _name.text = entry.description ?? '';
      }
    } else {
      _read();
    }
  }

  /// Reads the template: the names of what it holds come from the API.
  Future<void> _read() async {
    setState(() => _openError = null);
    try {
      final draft = await ref.read(templateDraftProvider)(_template!);
      if (mounted) setState(() => _begin(draft));
    } on ApiFailure catch (failure) {
      if (mounted) setState(() => _openError = failure);
    }
  }

  void _begin(EntryDraft draft) {
    _draft = draft;
    _description.text = draft.description;
    _filled++;
    // What is folded away and holds something is shown.
    _more =
        draft.contact != null ||
        draft.tags.isNotEmpty ||
        (!_isTemplate && {...draft.projectIds, ...draft.costCenterIds}.any((id) => id != null));
    // Without an account the amount says which currency it is in. It is never read in another one.
    _openCurrency = draft.account == null ? draft.amountCurrency : null;
    if (draft.to?.id == draft.account?.id) draft.to = null;
    if (ref.read(accountsProvider).value case final accounts?) _settle(accounts);
    // The template is older than the account it names.
    final currency = draft.account?.currency;
    if (currency != null && (draft.amountCurrency ?? currency) != currency) {
      draft.amount = null;
      for (final part in draft.parts) {
        part.amount = null;
      }
    }
    _start = _signature;
  }

  /// Chooses the accounts nobody chose yet.
  void _settle(AccountList accounts) {
    final draft = _draft;
    if (draft == null || !_isNew) return;
    final untouched = _signature == _start;
    if (_into case final into? when !_intoSettled) {
      _intoSettled = true;
      if (accounts.find(into.id) case final account?) draft.to = DraftAccount.of(account);
      if (into.amount case final amount?
          when !accounts.inUse.any((account) => account.id != into.id && account.currency == amount.currency)) {
        // It can only come from another currency: this is what arrives, and nobody knows yet what leaves.
        draft
          ..amount = null
          ..received = amount;
        _openCurrency = null;
        _amountsShown = true;
        _filled++;
      }
    }
    if (draft.account == null && !_accountPicked && _template == null) {
      final wanted = accounts.find((_purpose as _Record).accountId);
      final fitting = [
        for (final account in accounts.inUse)
          if (account.id != _into?.id && (_openCurrency == null || account.currency == _openCurrency)) account,
      ];
      final account = fitting.contains(wanted) ? wanted : ref.read(lastAccountProvider).choose(fitting);
      if (account != null) draft.account = DraftAccount.of(account);
    }
    if (draft.isTransfer && draft.to == null && draft.account != null) {
      // With two accounts there is only one way to go.
      final others = accounts.inUse.where((account) => account.id != draft.account!.id);
      if (others.length == 1) draft.to = DraftAccount.of(others.first);
    }
    if (untouched) _start = _signature;
  }

  @override
  void dispose() {
    _description.dispose();
    _name.dispose();
    for (final note in _notes.values) {
      note.dispose();
    }
    super.dispose();
  }

  String get _signature => _draft == null ? '' : '${_draft!.signature}\n${_name.text.trim()}\n$_isFavorite\n$_isShared';

  bool get _unsaved => _draft != null && (_touched || _files.isNotEmpty || _signature != _start);

  // What was entered ---------------------------------------------------------------------------------------------

  /// Whether the day has not come yet, as far as the phone knows.
  bool get _isAhead => (_draft!.day ?? '').compareTo(todayOnPhone(ref)) > 0;

  /// What a new one is saved as: a day that has not come cannot be recorded.
  TransactionStatus get _status =>
      _isAhead && _draft!.status == TransactionStatus.recorded ? TransactionStatus.waiting : _draft!.status;

  String get _accountField => _draft!.isTransfer ? 'from_account_id' : 'account_id';

  /// What keeps it from being sent, by the field of the API.
  Map<String, String> _missing() {
    final draft = _draft!;
    final required = context.t('validation.required');
    String? amount(Money? money) => switch (money?.amount) {
      null => required,
      <= 0 => context.t('transactions.error.amount'),
      > maxEntryAmount => context.t('amount.too_large'),
      _ => null,
    };
    if (_isTemplate) {
      return {
        if (_name.text.trim().isEmpty) 'name': required,
        for (final (field, money) in [('amount', draft.amount), ('received', draft.received)])
          if (money != null && amount(money) != null) field: amount(money)!,
        if (draft.isSplit && draft.parts.any((part) => part.amount == null && draft.categoryOf(part) == null))
          'lines': context.t('transactions.split.empty_part'),
      };
    }
    return {
      'amount': ?amount(draft.amount),
      if (draft.hasTwoAmounts) 'received': ?amount(draft.received),
      if (draft.account == null) _accountField: context.t('transactions.pick_account'),
      if (draft.isTransfer && draft.to == null) 'to_account_id': context.t('transactions.pick_account'),
      if (draft.isSplit)
        if (draft.parts.any((part) => (part.amount?.amount ?? 0) <= 0))
          'lines': context.t('transactions.split.every_amount')
        else if (draft.left != 0)
          'lines': context.t('transactions.split.not_even'),
      if (draft.foreignTo(_base) != null) 'fx_typed': ?_rateProblem,
      if (_isAhead && !_isNew && draft.status == TransactionStatus.recorded)
        'occurred_on': context.t('transactions.day_not_come'),
    };
  }

  /// What the API says about the [field] of a part (`lines.0.project_id`).
  String? _partProblem(String field) => switch (_error) {
    final ValidationFailure error => switch (error.fields.keys.where((key) => key.endsWith('.$field')).firstOrNull) {
      final key? => error.first(key),
      null => null,
    },
    _ => null,
  };

  void _show(Object error) {
    setState(() {
      _error = error;
      // Nothing that is wrong may be folded away.
      if (error is ValidationFailure &&
          (_partProblem('project_id') != null ||
              _partProblem('cost_center_id') != null ||
              error.fields.keys.any((key) => const {'contact_id', 'tag_ids'}.contains(fieldOf(key))))) {
        _more = true;
      }
    });
    // The fields a message can stand at are above, and the button is always in reach. What is wrong with the parts is
    // said over the button.
    if (error is ValidationFailure && error.fields.keys.any((key) => fieldOf(key) != 'lines')) _scrollUp();
  }

  void _scrollUp() {
    final scroll = PrimaryScrollController.maybeOf(context);
    if (scroll?.hasClients ?? false) {
      scroll!.animateTo(0, duration: const Duration(milliseconds: 200), curve: Curves.easeOut);
    }
  }

  Json _templateBody() {
    final draft = _draft!;
    final before = _purpose is _MakeTemplate ? _template : null;
    final content = draft.template();
    return {
      if (before == null || before.name != _name.text.trim()) 'name': _name.text.trim(),
      if (before == null || before.isShared != _isShared) 'is_shared': _isShared,
      if (before == null || before.isFavorite != _isFavorite) 'is_favorite': _isFavorite,
      if (before == null || jsonEncode(content) != _contentBefore) 'payload': content,
    };
  }

  /// The content of the template as it was read.
  late final String _contentBefore = jsonEncode(EntryDraft.ofTemplate(_template!, _known).template());

  DraftAccount? _known(String id) {
    final account = ref.read(accountsProvider).value?.find(id);
    return account == null ? null : DraftAccount.of(account);
  }

  /// Somebody looked, and it is not in the list: it is recorded as something new.
  void _saveAsNew() {
    _once.forget();
    unawaited(_save());
  }

  Future<void> _save() async {
    final draft = _draft!;
    final missing = _missing();
    if (missing.isNotEmpty) return _show(localValidation(missing));

    final purpose = _purpose;
    final status = _status;
    final Json body = switch (purpose) {
      _Record() => draft.created(base: _base, status: status),
      _Change() => draft.changedFrom(_before!, base: _base),
      _MakeTemplate() => _templateBody(),
    };
    if (body.isEmpty) return closePage<void>(context);

    setState(() {
      _busy = true;
      _error = null;
    });
    // The answer may come after the user left the form or the workspace.
    final messages = LateMessages(context);
    final container = ProviderScope.containerOf(context, listen: false);
    final owner = container.read(transactionsOwnerProvider);
    bool isHere() => container.read(transactionsOwnerProvider) == owner;
    final api = ref.read(transactionsApiProvider);
    final entries = ref.read(transactionChangesProvider.notifier);
    final templates = ref.read(templateChangesProvider.notifier);
    final last = ref.read(lastAccountProvider);
    final tried = _tried;
    try {
      final Object saved = switch (purpose) {
        _Record() => await entries.create(body, isTransfer: draft.isTransfer, once: _once),
        _Change(:final entry) => await entries.save(entry.id, body),
        _MakeTemplate(template: final template?) => await templates.save(template.id, body),
        _MakeTemplate() => await templates.create(body),
      };
      // From here on it exists: whatever happens to its files, the form is not sent again.
      if (!isHere()) return;
      if (purpose is _Record && draft.account != null) last.remember(draft.account!.id);
      final open = mounted && isPageOpen(context);
      final key = switch (saved) {
        Transaction() when purpose is _Record && !open && _files.isNotEmpty => 'transactions.added_no_files',
        Transaction(status: TransactionStatus.waiting)
            when purpose is _Record && status == TransactionStatus.recorded =>
          'transactions.needs_approval',
        Transaction(status: TransactionStatus.waiting) when purpose is _Record => 'transactions.added_waiting',
        Transaction(status: TransactionStatus.draft) when purpose is _Record => 'transactions.added_draft',
        Transaction() when purpose is _Record => 'transactions.added',
        _ => 'common.saved',
      };
      messages.say(messages.strings.t(key));
      if (!open || !mounted) return;
      if (_files.isNotEmpty && saved is Transaction) {
        // A question about leaving may still be open.
        closeAbove(context);
        await uploadChosenFiles(
          context,
          recordType: 'transaction',
          recordId: saved.id,
          files: _files,
          load: () async => (await api.entry(saved.id)).attachments,
        );
        if (!mounted || !isHere()) return;
      }
      closePage(context, saved);
    } on ApiFailure catch (failure) {
      if (mounted && isPageOpen(context)) {
        setState(() => _busy = false);
        if (purpose is _Record && mayBeRecorded(failure)) {
          final isStuck = _once.isStuck(failure, ref.read(clockProvider)());
          setState(() => _unsure = (failure: failure, isStuck: isStuck));
          return _scrollUp();
        }
        _show(failure);
      } else if (isHere() && failure is! UnauthenticatedFailure) {
        messages.say(leftFormMessage(messages.strings, failure, tried));
      }
    }
  }

  // Choosing -----------------------------------------------------------------------------------------------------

  void _setType(TransactionType type) => setState(() {
    _draft!.type = type;
    _fit();
    if (ref.read(accountsProvider).value case final accounts?) _settle(accounts);
  });

  /// Takes out what does not go with the type and the accounts any more, so that nothing is sent that is not on the
  /// screen. A field that is there reads its digits again in the new currency.
  void _fit() {
    final draft = _draft!;
    // Another account may have been chosen while there was only one to choose.
    if (draft.to?.id == draft.account?.id) draft.to = null;
    // The field of an unfinished rate is gone with the currency that needed one.
    if (_rateProblem != null && draft.foreignTo(_base) == null) _setRate(null, null);
    if (draft.amount?.currency != _currency) draft.amount = null;
    for (final part in draft.parts) {
      if (part.amount?.currency != _currency) part.amount = null;
    }
    if (draft.to != null && draft.received?.currency != draft.to!.currency) draft.received = null;
  }

  Future<void> _pickAccount({required bool isTo}) async {
    final draft = _draft!;
    final (now, other) = isTo ? (draft.to, draft.account) : (draft.account, draft.isTransfer ? draft.to : null);
    final picked = await pickAccount(
      context,
      title: context.t(
        !draft.isTransfer
            ? 'transactions.pick_account'
            : isTo
            ? 'transactions.pick_to'
            : 'transactions.pick_from',
      ),
      currentId: now?.id,
      exclude: {?other?.id},
    );
    if (picked == null || !mounted) return;
    setState(() {
      final account = DraftAccount.of(picked);
      if (!isTo && draft.account == null && _openCurrency != null && account.currency != _openCurrency) {
        // The amount of the template is in another currency: it has to be typed for this one.
        draft.amount = null;
        for (final part in draft.parts) {
          part.amount = null;
          _partFilled[part] = (_partFilled[part] ?? 0) + 1;
        }
        _filled++;
      }
      if (isTo) {
        if (draft.to?.currency != account.currency) _amountsShown = true;
        draft.to = account;
      } else {
        // A rate that was typed is the price of the other currency.
        if (draft.account?.currency != account.currency) {
          _setRate(null, null);
          // The digits mean another amount now, and only a field that is there reads them again.
          _amountsShown = true;
        }
        draft.account = account;
        _accountPicked = true;
      }
      _fit();
    });
  }

  void _setRate(TypedRate? rate, String? problem) {
    _draft!.typedRate = rate;
    _rateProblem = problem;
  }

  Future<void> _pickCategory(DraftPart part) async {
    final kind = _draft!.type.categoryKind!;
    final picked = await pickCategory(context, kind: kind, currentId: part.categories[kind]?.id, allowNone: true);
    if (picked == null || !mounted) return;
    setState(() {
      final category = picked.category;
      if (category == null) {
        part.categories.remove(kind);
      } else {
        part.categories[kind] = EntryCategory(
          id: category.id,
          name: category.name,
          icon: category.icon,
          color: category.color,
        );
      }
    });
  }

  Future<void> _pickDay() async {
    final today = todayOnPhone(ref);
    final picked = await pickDay(
      context,
      current: _draft!.day ?? today,
      first: firstEntryDay,
      last: lastEntryDay,
      today: today,
    );
    // Only a day nobody picked stays open: it can be another one already in the timezone of the workspace.
    if (picked != null && mounted) setState(() => _draft!.day = picked);
  }

  Future<void> _pickContact() async {
    final picked = await pickContact(
      context,
      current: _draft!.contact,
      allowNone: true,
      moneyIn: _draft!.type == TransactionType.income,
    );
    if (picked != null && mounted) setState(() => _draft!.contact = picked.contact);
  }

  Future<void> _pickProject(EntryProjects projects) async {
    final ids = _draft!.projectIds;
    final picked = await projects.pick(context, currentId: ids.length == 1 ? ids.single : null);
    if (picked != null && mounted) _setProject(picked.id);
  }

  /// It belongs to each part, and is chosen here for all of them.
  void _setProject(String? id) => setState(() {
    for (final part in _draft!.parts) {
      part.setProject(id);
    }
  });

  Future<void> _pickCostCenter(EntryProjects costCenters) async {
    final ids = _draft!.costCenterIds;
    final picked = await costCenters.pick(context, currentId: ids.length == 1 ? ids.single : null);
    if (picked != null && mounted) _setCostCenter(picked.id);
  }

  void _setCostCenter(String? id) => setState(() {
    for (final part in _draft!.parts) {
      part.setCostCenter(id);
    }
  });

  Future<void> _pickTags() async {
    final picked = await pickTags(context, selected: _draft!.tags);
    if (picked == null || !mounted) return;
    if (picked.length > maxTags) {
      showAppMessage(context, context.t('transactions.tags_limit', {'count': maxTags}));
    }
    setState(() => _draft!.tags = picked.take(maxTags).toList());
  }

  Future<void> _fillFromTemplate() async {
    final template = await pickTemplate(context);
    if (template == null || !mounted) return;
    if (_unsaved) {
      final sure = await showAppConfirm(
        context,
        title: context.t('templates.fill_title'),
        message: context.t('templates.fill_help'),
        confirmLabel: context.t('templates.fill_yes'),
      );
      if (!sure || !mounted) return;
    }
    try {
      final filled = await ref.read(templateDraftProvider)(template);
      if (!mounted) return;
      setState(() {
        final now = _draft!;
        final currency = filled.amountCurrency;
        // A template names nothing it is for: what was chosen stays.
        if (now.parts.first case DraftPart(:final projectId?)) {
          for (final part in filled.parts) {
            part.setProject(projectId);
          }
        }
        if (now.parts.first case DraftPart(:final costCenterId?) when filled.type == TransactionType.expense) {
          for (final part in filled.parts) {
            part.setCostCenter(costCenterId);
          }
        }
        final fits = now.account?.id != filled.to?.id && (currency == null || currency == now.account?.currency);
        _begin(
          filled
            ..account ??= fits ? now.account : null
            ..day = now.day
            ..status = now.status,
        );
        _touched = true;
        _error = null;
        _rateProblem = null;
      });
    } on ApiFailure catch (failure) {
      if (mounted) showAppMessage(context, transactionsFailureMessage(context.strings, failure, Tried.load));
    }
  }

  // Parts --------------------------------------------------------------------------------------------------------

  void _addPart() => setState(() {
    final draft = _draft!;
    final rest = draft.left;
    final part = DraftPart(amount: draft.isSplit && rest > 0 ? Money(rest, _currency) : null);
    // For the same as the others.
    if (draft.parts.first case DraftPart(saysProject: true, :final projectId)) part.setProject(projectId);
    if (draft.parts.first case DraftPart(saysCostCenter: true, :final costCenterId)) part.setCostCenter(costCenterId);
    draft.parts.add(part);
    _touched = true;
  });

  void _removePart(DraftPart part) => setState(() {
    final draft = _draft!;
    draft.parts.remove(part);
    // Its field is still in the tree until this frame is over.
    final note = _notes.remove(part);
    if (note != null) WidgetsBinding.instance.addPostFrameCallback((_) => note.dispose());
    // Undivided again: what is left has the whole amount.
    if (!draft.isSplit) draft.parts.single.amount = null;
    _touched = true;
  });

  String get _currency => _draft!.account?.currency ?? _openCurrency ?? _base;

  // The form -----------------------------------------------------------------------------------------------------

  @override
  Widget build(BuildContext context) {
    // The fields learn from it how many decimals a currency has.
    ref.watch(currenciesProvider);
    ref.listen(accountsProvider, (_, accounts) {
      if (accounts.value case final list?) setState(() => _settle(list));
    });
    final accounts = ref.watch(accountsProvider);
    final draft = _draft;
    final title =
        _into?.title ??
        context.t(switch (_purpose) {
          _Record() => 'transactions.add',
          _Change() => 'transactions.edit',
          _MakeTemplate(template: null) => 'templates.add',
          _MakeTemplate() => 'templates.edit',
        });
    if (draft == null) {
      return AppPage(
        title: title,
        children: [
          _openError == null ? const LoadingBlocks(rows: 4) : LoadError(_openError!, onRetry: () => unawaited(_read())),
        ],
      );
    }
    return LeaveGuard(
      unsaved: _unsaved,
      saving: _busy,
      savingMessage: _files.isEmpty ? null : context.t('transactions.leave_saving_files'),
      child: AppPage(
        title: title,
        bottom: Column(
          mainAxisSize: MainAxisSize.min,
          crossAxisAlignment: CrossAxisAlignment.stretch,
          children: [
            if (draft.isSplit && _amountsShown && draft.amount != null && !_kept.contains(EntryPart.categories))
              _left(context, draft),
            TransactionsError(_error, fields: _fields, tried: _tried),
            AppButton(key: const Key('entry-save'), label: context.t('common.save'), loading: _busy, onPressed: _save),
          ],
        ),
        // In one piece: a list would forget what is typed in a field that is scrolled away.
        children: [
          Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: _content(context, draft, accounts.value)),
        ],
      ),
    );
  }

  List<Widget> _content(BuildContext context, EntryDraft draft, AccountList? accounts) {
    final strings = context.strings;
    final foreign = _isTemplate ? null : draft.foreignTo(ref.watch(baseCurrencyProvider));
    final kept = _kept;
    final canSplit =
        !draft.isTransfer && !kept.contains(EntryPart.categories) && ref.watch(canProvider('categories.view'));
    // Whether an expense was an income can be corrected. A transfer stays one.
    final types = [
      for (final type in TransactionType.values)
        if (_purpose is! _Change || type != TransactionType.transfer) type,
    ];
    return [
      if (_unsure case (:final failure, :final isStuck)) ...[
        UnsureNotice(
          failure,
          isStuck: isStuck,
          onLook: () => openTransactions(context),
          onAgain: _busy ? null : _saveAsNew,
        ),
        const SectionGap(),
      ],
      if (_isTemplate) ...[
        AppTextField(
          key: const Key('template-name'),
          controller: _name,
          label: strings.t('templates.name'),
          hint: strings.t('templates.name_hint'),
          error: partError(_error, 'name'),
          maxLength: maxTemplateName,
          textInputAction: TextInputAction.next,
          onChanged: (_) => setState(() {}),
        ),
        const SectionGap(),
      ],
      if (_purpose case _Change(:final entry) when kept.isNotEmpty) ...[
        NoticeCard(key: const Key('entry-kept'), icon: LucideIcons.link, message: entry.heldBy!),
        const SectionGap(),
      ],
      if (_into?.about case final about?) ...[
        NoticeCard(key: const Key('entry-about'), message: about),
        const SectionGap(),
      ],
      if ((_purpose is! _Change || !draft.isTransfer) && _into == null && !kept.contains(EntryPart.type)) ...[
        Segments(
          choices: {for (final type in types) type: (key: 'type-${type.name}', label: typeName(strings, type))},
          selected: draft.type,
          onChanged: _setType,
        ),
        FieldProblem(partError(_error, 'type')),
        const SectionGap(),
      ],
      ..._amounts(context, draft),
      const SectionGap(),
      AppListCard(
        children: [
          _accountRow(context, draft.account, accounts, isTo: false),
          if (draft.isTransfer) _accountRow(context, draft.to, accounts, isTo: true),
          if (!draft.isTransfer && !draft.isSplit) _categoryRow(context, draft.parts.single),
          if (!_isTemplate)
            PickRow(
              key: const Key('entry-day'),
              title: strings.t('transactions.day'),
              value: dayName(context, draft.day ?? todayOnPhone(ref), todayOnPhone(ref)),
              error: partError(_error, 'occurred_on'),
              onPick: kept.contains(EntryPart.day) ? null : _pickDay,
            ),
        ],
      ),
      if (_isHalfPrivate(draft, accounts)) ...[
        const SizedBox(height: AppSpacing.md),
        NoticeCard(
          key: const Key('entry-half-private'),
          icon: LucideIcons.lock,
          message: strings.t('transactions.private_side'),
        ),
      ],
      if (_isNew && _isAhead) ...[
        const SizedBox(height: AppSpacing.md),
        NoticeCard(
          key: const Key('entry-ahead'),
          icon: LucideIcons.clock,
          message: strings.t(
            _status == TransactionStatus.draft ? 'transactions.ahead_draft' : 'transactions.ahead_waiting',
          ),
        ),
      ],
      if (foreign != null) ...[
        const SizedBox(height: AppSpacing.md),
        RatePart(
          // Another currency, or a template, starts with the rate of the day.
          key: ValueKey('rate-$foreign-$_filled'),
          foreign: foreign,
          base: ref.watch(baseCurrencyProvider),
          day: draft.day,
          typed: draft.typedRate,
          error:
              partError(_error, 'fx_typed') ??
              switch (_error) {
                ApiFailure(code: 'exchange_rate_missing') => strings.t('transactions.rate_needed'),
                _ => null,
              },
          onChanged: (rate, problem) => setState(() {
            _setRate(rate, problem);
            _touched = true;
          }),
        ),
      ],
      if (draft.isSplit && kept.contains(EntryPart.categories))
        _keptParts(context, draft)
      else if (draft.isSplit && _amountsShown)
        ..._parts(context, draft),
      const SectionGap(),
      AppTextField(
        key: const Key('entry-description'),
        controller: _description,
        label: strings.t('transactions.description'),
        hint: strings.t('transactions.description_hint'),
        error: partError(_error, 'description'),
        inputFormatters: [LengthLimitingTextInputFormatter(maxDescription)],
        textInputAction: TextInputAction.done,
        onChanged: (text) => setState(() => draft.description = text),
      ),
      const SizedBox(height: AppSpacing.sm),
      Align(
        alignment: AlignmentDirectional.centerStart,
        child: AppButton(
          key: const Key('entry-more'),
          label: strings.t(_more ? 'transactions.less' : 'transactions.more'),
          kind: AppButtonKind.text,
          icon: _more ? LucideIcons.chevronUp : LucideIcons.chevronDown,
          expand: false,
          onPressed: () => setState(() => _more = !_more),
        ),
      ),
      if (_more) ..._folded(context, draft, canSplit: canSplit),
      if (_isTemplate) ..._templateChoices(context),
      // Folded away, but kept: a file is not taken off the form by folding.
      if (_isNew && ref.watch(canProvider('transactions.update')))
        Offstage(
          offstage: !_more,
          child: Padding(
            padding: const EdgeInsetsDirectional.only(top: AppSpacing.section),
            child: AttachmentFilesField(files: _files, onChanged: (files) => setState(() => _files = files)),
          ),
        ),
    ];
  }

  // The amounts --------------------------------------------------------------------------------------------------

  List<Widget> _amounts(BuildContext context, EntryDraft draft) {
    if (_kept.contains(EntryPart.amount)) {
      // The amounts of the parts may still be open to change.
      final shows = draft.isSplit && !_amountsShown && !_kept.contains(EntryPart.categories);
      return [
        AppListCard(
          children: [
            RecordRow(
              key: const Key('entry-amount-kept'),
              title: context.t('transactions.amount'),
              lines: [if (shows) Text(context.t('transactions.amount_show'), style: AppText.caption)],
              amount: draft.amount == null ? null : MoneyText(draft.amount!, sign: MoneySign.none),
              onTap: shows ? () => setState(() => _amountsShown = true) : null,
            ),
          ],
        ),
      ];
    }
    if (!_amountsShown) {
      return [
        AppListCard(
          children: [
            RecordRow(
              key: const Key('entry-amount-hidden'),
              title: context.t('transactions.amount'),
              lines: [Text(context.t('transactions.amount_show'), style: AppText.caption)],
              amount: draft.amount == null ? null : MoneyText(draft.amount!, sign: MoneySign.none),
              onTap: () => setState(() => _amountsShown = true),
            ),
          ],
        ),
      ];
    }
    return [
      KeyedSubtree(
        key: ValueKey('amount $_filled'),
        child: AmountField(
          key: const Key('entry-amount'),
          label: context.t(draft.hasTwoAmounts ? 'transactions.sent' : 'transactions.amount'),
          currency: _currency,
          initialAmount: draft.amount?.amount,
          autofocus: _isNew && draft.amount == null,
          error: partError(_error, 'amount'),
          help: _isTemplate ? context.t('templates.amount_help') : null,
          onChanged: (amount) => setState(() {
            draft.amount = amount;
            _touched = true;
          }),
        ),
      ),
      if (draft.hasTwoAmounts) ...[
        const SizedBox(height: AppSpacing.md),
        KeyedSubtree(
          key: ValueKey('received $_filled'),
          child: AmountField(
            key: const Key('entry-received'),
            label: context.t('transactions.received'),
            currency: draft.to!.currency,
            initialAmount: draft.received?.amount,
            error: partError(_error, 'received'),
            onChanged: (amount) => setState(() {
              draft.received = amount;
              _touched = true;
            }),
          ),
        ),
        Padding(
          padding: const EdgeInsetsDirectional.only(top: AppSpacing.sm, start: AppSpacing.xs),
          child: UnitPrice(sent: draft.amount, received: draft.received),
        ),
      ],
    ];
  }

  // The rows ----------------------------------------------------------------------------------------------------

  bool _isPrivate(DraftAccount? account, AccountList? accounts) =>
      accounts?.find(account?.id)?.isPrivate ?? account?.isPrivate ?? false;

  /// Of a transfer between a private and a shared account the others see one side, with everything written here.
  bool _isHalfPrivate(EntryDraft draft, AccountList? accounts) =>
      draft.isTransfer &&
      draft.account != null &&
      draft.to != null &&
      _isPrivate(draft.account, accounts) != _isPrivate(draft.to, accounts);

  Widget _accountRow(BuildContext context, DraftAccount? account, AccountList? accounts, {required bool isTo}) {
    final draft = _draft!;
    final openCurrency = !isTo && !_isTemplate && account == null && draft.amountCurrency != null
        ? _openCurrency
        : null;
    return PickRow(
      key: Key(isTo ? 'entry-to' : 'entry-account'),
      leading: account == null ? null : AccountIcon(account.type),
      title: context.t(
        !draft.isTransfer
            ? 'transactions.account'
            : isTo
            ? 'transactions.to'
            : 'transactions.from',
      ),
      value: account?.name,
      none: context.t(
        accounts != null && accounts.inUse.isEmpty ? 'transactions.first_account' : 'transactions.pick_account',
      ),
      isPrivate: _isPrivate(account, accounts) && !_isHalfPrivate(draft, accounts),
      note: openCurrency == null
          ? null
          : context.t('templates.other_currency', {
              'currency': ref.watch(moneyFormatterProvider).currencyLabel(openCurrency),
            }),
      error: partError(_error, isTo ? 'to_account_id' : _accountField),
      onPick: _kept.contains(EntryPart.account) ? null : () => _pickAccount(isTo: isTo),
    );
  }

  /// A category a template names comes without its name and its look.
  EntryCategory? _categoryOf(DraftPart part) {
    final category = _draft!.categoryOf(part);
    if (category == null || category.name.isNotEmpty) return category;
    final known = ref.watch(categoriesProvider).value?.find(category.id);
    return known == null
        ? category
        : EntryCategory(id: known.id, name: known.name, icon: known.icon, color: known.color);
  }

  String _nameOr(BuildContext context, String name) => name.isEmpty ? context.t('transactions.no_name') : name;

  Widget _categoryRow(BuildContext context, DraftPart part, {int? index}) {
    final category = _categoryOf(part);
    final canPick = ref.watch(canProvider('categories.view')) && !_kept.contains(EntryPart.categories);
    return PickRow(
      key: Key(index == null ? 'entry-category' : 'part-category-$index'),
      leading: CategoryIcon(icon: category?.icon, color: category?.color),
      title: context.t('transactions.category'),
      value: category == null ? null : _nameOr(context, category.name),
      none: context.t('categories.pick_none'),
      onPick: canPick ? () => _pickCategory(part) : null,
    );
  }

  List<Widget> _folded(BuildContext context, EntryDraft draft, {required bool canSplit}) {
    final seesContacts = ref.watch(canProvider('contacts.view'));
    final seesTags = ref.watch(canProvider('categories.view'));
    final contact = draft.contact;
    final projects = ref.watch(pickedProjectsProvider);
    final has = draft.projectIds.any((id) => id != null);
    final showsProject = !_isTemplate && !draft.isTransfer && (projects != null || has);
    final costCenters = ref.watch(pickedCostCentersProvider);
    // Nothing that came in is a cost.
    final showsCostCenter =
        !_isTemplate &&
        ((costCenters != null && draft.type == TransactionType.expense) || draft.costCenterIds.any((id) => id != null));
    final tags = draft.tags.map((tag) => _nameOr(context, tag.name)).join(context.t('common.list_separator'));
    return [
      const SizedBox(height: AppSpacing.sm),
      if (seesContacts || contact != null || showsProject || showsCostCenter || seesTags || draft.tags.isNotEmpty)
        AppListCard(
          children: [
            if (seesContacts || contact != null)
              PickRow(
                key: const Key('entry-contact'),
                title: context.t('transactions.contact'),
                value: contact == null ? null : _nameOr(context, contact.name),
                none: context.t('contacts.pick_none'),
                error: partError(_error, 'contact_id'),
                onPick: seesContacts && !_kept.contains(EntryPart.contact) ? _pickContact : null,
              ),
            if (showsProject) _projectRow(context, draft, projects),
            if (showsCostCenter) _costCenterRow(context, draft, costCenters),
            if (seesTags || draft.tags.isNotEmpty)
              PickRow(
                key: const Key('entry-tags'),
                title: context.t('transactions.tags'),
                value: tags.isEmpty ? null : tags,
                none: context.t('transactions.tags_none'),
                error: partError(_error, 'tag_ids'),
                onPick: seesTags ? _pickTags : null,
              ),
          ],
        ),
      if (canSplit && !draft.isSplit) ...[
        const SizedBox(height: AppSpacing.md),
        AppButton(
          key: const Key('entry-split'),
          label: context.t('transactions.split'),
          kind: AppButtonKind.secondary,
          icon: LucideIcons.split,
          onPressed: () {
            _amountsShown = true;
            _addPart();
          },
        ),
      ],
      if (_isNew) ...[
        const SizedBox(height: AppSpacing.md),
        AppButton(
          key: const Key('entry-template'),
          label: context.t('templates.fill'),
          kind: AppButtonKind.secondary,
          icon: LucideIcons.star,
          onPressed: _fillFromTemplate,
        ),
        const SectionGap(),
        Text(context.t('transactions.filter.status'), style: AppText.caption),
        const SizedBox(height: AppSpacing.sm),
        Segments(
          choices: {
            for (final status in [
              if (!_isAhead) TransactionStatus.recorded,
              TransactionStatus.waiting,
              TransactionStatus.draft,
            ])
              status: (key: 'status-${status.name}', label: context.t('transactions.status.${status.name}')),
          },
          selected: _status,
          onChanged: (status) => setState(() => draft.status = status),
        ),
        Padding(
          padding: const EdgeInsetsDirectional.only(top: 6, start: AppSpacing.xs),
          child: Text(context.t('transactions.status.${_status.name}_help'), style: AppText.caption),
        ),
      ],
    ];
  }

  /// The project of all parts. Where the form does not ask for one, a record that has one still says so.
  Widget _projectRow(BuildContext context, EntryDraft draft, EntryProjects? projects) {
    final ids = draft.projectIds;
    final isMixed = ids.length > 1;
    final id = isMixed ? null : ids.single;
    final names = ref.watch(entryProjectsProvider);
    return PickRow(
      key: const Key('entry-project'),
      title: context.t('transactions.project'),
      value: id == null ? null : nameOrWhy(context, names == null ? '' : names.nameOf(ref, id)),
      none: isMixed ? '' : context.t('transactions.project_none'),
      note: isMixed ? context.t('transactions.projects_mixed') : null,
      error: _partProblem('project_id'),
      clearLabel: context.t('transactions.filter.clear_one'),
      onPick: projects == null ? null : () => _pickProject(projects),
      onClear: projects == null ? null : () => _setProject(null),
    );
  }

  /// What all parts are a cost of, in the same way.
  Widget _costCenterRow(BuildContext context, EntryDraft draft, EntryProjects? costCenters) {
    final ids = draft.costCenterIds;
    final isMixed = ids.length > 1;
    final id = isMixed ? null : ids.single;
    final names = ref.watch(entryCostCentersProvider);
    return PickRow(
      key: const Key('entry-cost-center'),
      title: context.t('transactions.cost_center'),
      value: id == null ? null : nameOrWhy(context, names == null ? '' : names.nameOf(ref, id)),
      none: isMixed ? '' : context.t('transactions.cost_center_none'),
      note: isMixed ? context.t('transactions.cost_centers_mixed') : null,
      error: _partProblem('cost_center_id'),
      clearLabel: context.t('transactions.filter.clear_one'),
      onPick: costCenters == null ? null : () => _pickCostCenter(costCenters),
      onClear: costCenters == null ? null : () => _setCostCenter(null),
    );
  }

  List<Widget> _templateChoices(BuildContext context) {
    final canShare = _purpose is _MakeTemplate && (_template?.canShare ?? true);
    return [
      const SizedBox(height: AppSpacing.sm),
      AppListCard(
        children: [
          AppSwitchRow(
            key: const Key('template-favorite'),
            title: context.t('templates.favorite'),
            caption: context.t('templates.favorite_help'),
            value: _isFavorite,
            onChanged: (on) => setState(() => _isFavorite = on),
          ),
          AppSwitchRow(
            key: const Key('template-shared'),
            title: context.t('templates.shared'),
            caption: context.t(_isShared ? 'templates.shared_on' : 'templates.shared_off'),
            value: _isShared,
            onChanged: canShare ? (on) => setState(() => _isShared = on) : null,
          ),
        ],
      ),
    ];
  }

  // The split ----------------------------------------------------------------------------------------------------

  /// The parts where another record says what they are.
  Widget _keptParts(BuildContext context, EntryDraft draft) => Padding(
    padding: const EdgeInsetsDirectional.only(top: AppSpacing.section),
    child: Column(
      key: const Key('entry-parts-kept'),
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        SectionTitle(title: context.t('transactions.split.title')),
        const SizedBox(height: AppSpacing.md),
        AppListCard(
          children: [
            for (final part in draft.parts)
              RecordRow(
                leading: CategoryIcon(icon: _categoryOf(part)?.icon, color: _categoryOf(part)?.color),
                title: _categoryOf(part)?.name ?? context.t('categories.pick_none'),
                amount: part.amount == null ? null : MoneyText(part.amount!, sign: MoneySign.none),
                onTap: null,
              ),
          ],
        ),
      ],
    ),
  );

  List<Widget> _parts(BuildContext context, EntryDraft draft) {
    final format = ref.watch(moneyFormatterProvider).format;
    final left = draft.left;
    return [
      const SectionGap(),
      SectionTitle(title: context.t('transactions.split.title')),
      for (final (index, part) in draft.parts.indexed) ...[
        const SizedBox(height: AppSpacing.md),
        Material(
          key: ObjectKey(part),
          color: AppColors.ground,
          shape: RoundedRectangleBorder(
            borderRadius: BorderRadius.circular(AppRadius.card),
            side: const BorderSide(color: AppColors.line),
          ),
          clipBehavior: Clip.antiAlias,
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.stretch,
            children: [
              _categoryRow(context, part, index: index),
              Padding(
                padding: const EdgeInsetsDirectional.fromSTEB(AppSpacing.lg, 0, AppSpacing.lg, AppSpacing.sm),
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    KeyedSubtree(
                      key: ValueKey(_partFilled[part]),
                      child: AmountField(
                        key: ValueKey('part-amount-$index'),
                        label: context.t('transactions.amount'),
                        currency: _currency,
                        initialAmount: part.amount?.amount,
                        onChanged: (amount) => setState(() {
                          part.amount = amount;
                          _touched = true;
                        }),
                      ),
                    ),
                    if (part.amount == null && left > 0)
                      AppButton(
                        key: ValueKey('part-rest-$index'),
                        label: context.t('transactions.split.rest', {'amount': format(Money(left, _currency))}),
                        kind: AppButtonKind.text,
                        expand: false,
                        onPressed: () => setState(() {
                          part.amount = Money(left, _currency);
                          _partFilled[part] = (_partFilled[part] ?? 0) + 1;
                          _touched = true;
                        }),
                      ),
                    const SizedBox(height: AppSpacing.md),
                    AppTextField(
                      key: ValueKey('part-note-$index'),
                      controller: _notes.putIfAbsent(part, () => TextEditingController(text: part.note)),
                      label: context.t('transactions.split.note'),
                      inputFormatters: [LengthLimitingTextInputFormatter(maxDescription)],
                      onChanged: (text) => setState(() => part.note = text),
                    ),
                    AppButton(
                      key: ValueKey('part-remove-$index'),
                      label: context.t('transactions.split.remove'),
                      kind: AppButtonKind.text,
                      icon: LucideIcons.x,
                      expand: false,
                      onPressed: () => _removePart(part),
                    ),
                  ],
                ),
              ),
            ],
          ),
        ),
      ],
      const SizedBox(height: AppSpacing.md),
      if (draft.parts.length < maxLines)
        AppButton(
          key: const Key('part-add'),
          label: context.t('transactions.split.add'),
          kind: AppButtonKind.secondary,
          icon: LucideIcons.plus,
          onPressed: _addPart,
        ),
    ];
  }

  /// What has no part yet: always in sight, over the button.
  Widget _left(BuildContext context, EntryDraft draft) {
    final left = draft.left;
    return Padding(
      padding: const EdgeInsetsDirectional.only(bottom: AppSpacing.md),
      child: MergeSemantics(
        child: Row(
          children: [
            Expanded(
              child: Text(
                context.t(left < 0 ? 'transactions.split.too_much' : 'transactions.split.left'),
                style: AppText.body.copyWith(color: left == 0 ? AppColors.positive : AppColors.attention),
              ),
            ),
            const SizedBox(width: AppSpacing.md),
            Flexible(
              child: Align(
                alignment: AlignmentDirectional.centerEnd,
                heightFactor: 1,
                child: MoneyText(Money(left.abs(), _currency), key: const Key('entry-left'), sign: MoneySign.none),
              ),
            ),
          ],
        ),
      ),
    );
  }
}
