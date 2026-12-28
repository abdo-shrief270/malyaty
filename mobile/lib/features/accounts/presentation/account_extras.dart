import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart' show BuildContext, Widget;

import '../domain/account.dart';

/// What another feature adds to the screen of one account. It decides itself when it shows anything.
typedef AccountExtra = Widget Function(BuildContext context, Account account);

/// The parts other features add to the screen of one account, in the order they came. They know this feature and this one
/// does not know them, so none is imported here: each hands in its part once, from the `onStart` of its `Feature`.
class AccountExtras extends Notifier<List<AccountExtra>> {
  @override
  List<AccountExtra> build() => const [];

  void add(AccountExtra extra) => state = [...state, extra];
}

final accountExtrasProvider = NotifierProvider<AccountExtras, List<AccountExtra>>(AccountExtras.new);
