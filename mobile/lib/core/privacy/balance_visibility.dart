import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../storage/storage_providers.dart';

/// "Hide balances": a setting of the person on this device. While it is on, every amount in the app is masked
/// (`MoneyFormatter`, `MoneyText`). It hides figures from someone looking at the screen; it is not access control.
class BalanceHidden extends Notifier<bool> {
  static const storageKey = 'privacy.hide_balances';

  @override
  bool build() => ref.watch(keyValueStoreProvider).read(storageKey) == '1';

  void set(bool hidden) {
    state = hidden;
    ref.read(keyValueStoreProvider).write(storageKey, hidden ? '1' : '0');
  }

  void toggle() => set(!state);
}

final balanceHiddenProvider = NotifierProvider<BalanceHidden, bool>(BalanceHidden.new);
