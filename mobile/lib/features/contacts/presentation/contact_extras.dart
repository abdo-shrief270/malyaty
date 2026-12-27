import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart' show BuildContext, Widget;

import '../domain/contact.dart';

/// What another feature adds to the screen of one contact. It decides itself when it shows anything.
typedef ContactExtra = Widget Function(BuildContext context, Contact contact);

/// The parts other features add to the screen of one contact, in the order they came. They know this feature and this one
/// does not know them, so none is imported here: each hands in its part once, from the `onStart` of its `Feature`.
class ContactExtras extends Notifier<List<ContactExtra>> {
  @override
  List<ContactExtra> build() => const [];

  void add(ContactExtra extra) => state = [...state, extra];
}

final contactExtrasProvider = NotifierProvider<ContactExtras, List<ContactExtra>>(ContactExtras.new);
