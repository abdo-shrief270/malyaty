import 'dart:async';

import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:lucide_icons_flutter/lucide_icons.dart';

import '../../app/feature.dart';
import '../holdings/holdings_feature.dart' show openZakatProvider;
import 'l10n/strings_ar.dart';
import 'l10n/strings_en.dart';
import 'presentation/zakat_screen.dart';

export 'presentation/zakat_providers.dart' show zakatChangesProvider;
export 'presentation/zakat_screen.dart' show openZakat;

/// Somebody's own zakat (WP-306): the `zakat` entry of the navigation. Everything in it is an estimate. Other features import
/// this file for [openZakat]. It counts from what is owned, so its module needs `holdings`, and the page of that leads here.
final zakatFeature = Feature(
  key: 'zakat',
  strings: const {'ar': zakatAr, 'en': zakatEn},
  screens: {'zakat': (_) => const ZakatScreen()},
  icons: const {'heart-handshake': LucideIcons.heartHandshake},
  onStart: _addLinks,
);

void _addLinks(WidgetRef ref) =>
    ref.read(openZakatProvider.notifier).handIn((context) => unawaited(openZakat(context)));
