import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart' show BuildContext;

/// The way from a due to the record that made it: the key of the words for it, the permission it needs, and what opens
/// the record by its id.
typedef DueOrigin = ({String labelKey, String permission, void Function(BuildContext context, String id) open});

/// The ways other features know, by the type the API gives a due's `origin` (`invoice`). They know this feature and this
/// one does not know them, so none is imported here: each hands in its own once, from the `onStart` of its `Feature`.
class DueOrigins extends Notifier<Map<String, DueOrigin>> {
  @override
  Map<String, DueOrigin> build() => const {};

  void add(String type, DueOrigin origin) => state = {...state, type: origin};
}

final dueOriginsProvider = NotifierProvider<DueOrigins, Map<String, DueOrigin>>(DueOrigins.new);
