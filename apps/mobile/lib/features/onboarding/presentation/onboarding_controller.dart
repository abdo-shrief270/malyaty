import 'dart:convert';

import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../app/app_strings.dart';
import '../../../core/api/api_failure.dart';
import '../../../core/api/idempotency_key.dart';
import '../../../core/api/json.dart';
import '../../../core/money/money.dart';
import '../../../core/money/money_formatter.dart';
import '../../../core/session/session_providers.dart';
import '../../../core/session/workspace_api.dart';
import '../../accounts/accounts_feature.dart' show AccountType;
import '../data/onboarding_api.dart';
import '../domain/draft.dart';

/// "US dollar account", "Cash", or the name somebody gave it.
String accountNameIn(AppStrings strings, Draft draft, DraftAccount account) {
  if (account.name case final name?) return name;
  if (!account.isForeign) return strings.t('onboarding.accounts.${account.type.key}');
  final code = draft.currencyOf(account);
  return strings.t('onboarding.accounts.foreign_name', {'currency': strings.maybe('currency.$code') ?? code});
}

/// Other answers than those of an attempt that may still be running. Sent now, they could make a second workspace.
class TooSoonToChange implements Exception {
  const TooSoonToChange();
}

/// The answers of somebody who starts, held here until they approve them. Another user starts again.
class OnboardingController extends Notifier<Draft> {
  final _once = IdempotencyKey();
  int _lastId = 0;

  /// What was sent when no answer came, and when that was: it may have made the workspace, or may still.
  ({String answers, DateTime at})? _unsure;

  /// No request of ours runs on the API for as long as this.
  static const _longestRequest = Duration(minutes: 2);

  @override
  Draft build() {
    ref.watch(sessionProvider.select((s) => s.user?.id));
    return Draft(usual: ref.read(currentUserProvider)?.displayCurrency ?? 'EGP');
  }

  bool get isUnsure => _unsure != null;

  void choosePurpose(Purpose purpose) => state = state.copyWith(purpose: purpose);

  void setName(String name) => state = state.copyWith(name: name);

  void toggle(AccountTile tile) {
    final others = [...state.accounts.where((account) => account.tile != tile)];
    if (others.length == state.accounts.length) {
      if (others.length >= Draft.maxAccounts) return;
      others.add(DraftAccount(id: ++_lastId, type: tile.type, isForeign: tile == AccountTile.foreign));
    }
    // In the order of the tiles, whatever was tapped first.
    state = state.copyWith(
      accounts: [for (final tile in AccountTile.values) ...others.where((account) => account.tile == tile)],
    );
  }

  void accountsDone() => state = state.copyWith(accountsAsked: true);

  void chooseCurrency(String code) {
    final formatter = ref.read(moneyFormatterProvider);
    final before = state;
    final after = before.copyWith(currency: code);
    state = after.copyWith(
      accounts: [
        for (final account in before.accounts)
          if (account.amount case final amount?)
            // "1,500" stays 1,500 in dinars, which have three decimals. What does not fit is asked again.
            switch (sameNumber(
              amount,
              from: formatter.exponentOf(before.currencyOf(account)),
              to: formatter.exponentOf(after.currencyOf(account)),
            )) {
              final same => account.withAmount(same, isAsked: account.isAsked && same != null),
            }
          else
            account,
      ],
    );
  }

  void setAccountCurrency(int id, String code) =>
      state = state.withAccount(id, (account) => account.withCurrency(code));

  /// [amount] null is an empty field, or with [isReadable] false text that is no amount.
  void setAmount(int id, int? amount, {bool isReadable = true}) =>
      state = state.withAccount(id, (account) => account.withAmount(amount, isAsked: account.isAsked && isReadable));

  void setBelowZero(int id, bool value) => state = state.withAccount(id, (account) => account.withBelowZero(value));

  void balancesDone({required bool skip}) => state = state.copyWith(
    accounts: [for (final account in state.accounts) account.withAmount(skip ? null : account.amount, isAsked: true)],
  );

  Json _toApi(AppStrings strings, DraftAccount account) {
    final currency = state.currencyOf(account);
    final balance = account.balance;
    return {
      'type': account.type.key,
      'name': accountNameIn(strings, state, account).trim(),
      'currency': currency,
      if (balance != null) 'balance': Money(balance, currency).toJson(),
    };
  }

  // ---------------------------------------------------------------------------------------------------------------
  // What was typed

  Json _answers(AppStrings strings) => {
    'purpose': state.purpose?.name,
    'name': state.name.trim().isEmpty ? null : state.name.trim(),
    'currency': state.currency,
    'accounts': [for (final account in state.accounts) _toApi(strings, account)],
  };

  /// Claude reads [text]. Nothing changes before its answer goes to [fill].
  Future<Json> interpret(AppStrings strings, OnboardingStep question, String text) =>
      ref.read(onboardingApiProvider).interpret(question: question.name, text: text, answers: _answers(strings));

  /// Takes over the answer of [interpret], which holds the earlier answers too. False when it says nothing new.
  bool fill(AppStrings strings, Json answers) {
    final known = jsonEncode(_answers(strings));
    final before = state;
    final currency = asStringOrNull(answers['currency']);
    final next = Draft(
      usual: before.usual,
      purpose: Purpose.values.where((purpose) => purpose.name == answers['purpose']).firstOrNull,
      name: asString(answers['name']),
      currency: currency,
      accountsAsked: before.accountsAsked,
      wasTyped: true,
    );
    final asked = {
      for (final account in before.accounts)
        if (account.isAsked) accountNameIn(strings, before, account),
    };
    state = next.copyWith(
      accounts: [for (final json in asJsonList(answers['accounts'])) _read(strings, next, json, asked: asked)],
    );
    return jsonEncode(_answers(strings)) != known;
  }

  DraftAccount _read(AppStrings strings, Draft draft, Json json, {required Set<String> asked}) {
    final type = AccountType.of(json['type']);
    final given = asString(json['name']);
    final currency = asString(json['currency'], draft.main);
    final balance = json['balance'] == null ? null : Money.fromJson(asJson(json['balance'])).amount;
    DraftAccount account(String? name) => DraftAccount(
      id: _lastId,
      type: type,
      name: name,
      isForeign: currency != draft.main,
      currency: currency == draft.main ? null : currency,
      amount: balance?.abs(),
      belowZero: type != AccountType.creditCard && (balance ?? 0) < 0 ? true : null,
      isAsked: asked.contains(given),
    );
    _lastId++;
    // Names of ours stay names of ours, so that they follow the language and the currency.
    final ours = account(null);
    return given == accountNameIn(strings, draft, ours) ? ours : account(given);
  }

  // ---------------------------------------------------------------------------------------------------------------
  // The end

  /// Makes the workspace with its accounts and opens it: the root of the app then shows its home page.
  ///
  /// When no answer comes, the workspace may be there all the same, so the list of workspaces is asked every time before
  /// anything is sent. It may also be made a moment later: until that attempt must be over, only the same answers go out,
  /// which carry the same key, and others end with [TooSoonToChange]. Nobody gets two.
  Future<void> complete(AppStrings strings) async {
    final clock = ref.read(clockProvider);
    final now = clock();
    if (await _openIfMade()) return;
    if (!ref.mounted) return;
    final draft = state;
    final body = {
      'purpose': draft.purpose!.name,
      'name': draft.purpose == Purpose.business ? draft.name.trim() : null,
      'currency': draft.main,
      'accounts': [for (final account in draft.accounts) _toApi(strings, account)],
      'was_typed': draft.wasTyped,
    };
    final answers = jsonEncode(body);
    if (_unsure case final unsure?) {
      if (now.difference(unsure.at) >= _longestRequest) {
        _isOver();
      } else if (unsure.answers != answers) {
        throw const TooSoonToChange();
      }
    }
    final Workspace workspace;
    try {
      workspace = await ref.read(onboardingApiProvider).complete(body, _once);
    } on ApiFailure catch (failure) {
      if (!ref.mounted) rethrow;
      if (!_mayHaveWorked(failure)) {
        // These answers are refused, so they made nothing before either. Another refusal says nothing about that.
        if (failure is ValidationFailure) _unsure = null;
        rethrow;
      }
      // The one that is still running is the one before.
      if (_unsure == null || failure.code != 'idempotency_in_progress') _unsure = (answers: answers, at: clock());
      if (!await _look(failure)) rethrow;
      return;
    }
    if (ref.mounted) _open([workspace]);
  }

  /// The last attempt made nothing and never will. The API repeats its first answer to the same key for a day, so the next
  /// one needs a new key.
  void _isOver() {
    _once.renew();
    _unsure = null;
  }

  static bool _mayHaveWorked(ApiFailure failure) =>
      failure is NetworkFailure || failure is ServerFailure || failure.code == 'idempotency_in_progress';

  /// Whether the attempt that ended with [failure] made the workspace, which is then open.
  Future<bool> _look(ApiFailure failure) async {
    try {
      if (await _openIfMade()) return true;
    } on ApiFailure {
      return false;
    }
    // There is none. When the API itself answered, it is over (anything between it and the phone answers with other
    // numbers).
    if (ref.mounted && failure is ServerFailure && (failure.status == 500 || failure.status == 503)) _isOver();
    return false;
  }

  /// Nobody is here who had a workspace, so any in the list is new: ours, or one they joined meanwhile.
  Future<bool> _openIfMade() async {
    final made = WorkspaceApi.parseList(await ref.read(workspaceApiProvider).listRaw());
    if (!ref.mounted || made.isEmpty) return !ref.mounted;
    _open(made);
    return true;
  }

  void _open(List<Workspace> workspaces) {
    workspaces.forEach(ref.read(workspacesLoaderProvider.notifier).add);
    // For the next time somebody is without one.
    ref.invalidateSelf();
  }
}

final onboardingProvider = NotifierProvider<OnboardingController, Draft>(OnboardingController.new);
