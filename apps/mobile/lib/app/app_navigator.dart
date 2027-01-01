import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';

/// The navigator of the whole app, for what comes from outside a screen: a tap on a push. A screen uses
/// `Navigator.of(context)`.
final appNavigatorProvider = Provider<GlobalKey<NavigatorState>>((ref) => GlobalKey<NavigatorState>());
