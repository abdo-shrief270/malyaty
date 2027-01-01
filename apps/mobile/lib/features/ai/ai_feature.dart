import 'package:lucide_icons_flutter/lucide_icons.dart';

import '../../app/feature.dart';
import 'l10n/strings_ar.dart';
import 'l10n/strings_en.dart';
import 'presentation/claude_providers.dart';
import 'presentation/claude_screen.dart';

export 'domain/ai_consent.dart' show AiConsent, claudeTextVersion;
export 'domain/speech.dart';
export 'presentation/claude_box.dart';
export 'presentation/claude_parts.dart';
export 'presentation/claude_providers.dart'
    show claudeAvailableProvider, claudeLoaderProvider, claudeProvider, speechProvider;
export 'presentation/in_front.dart';

/// What everything built on Claude shares (docs/01-architecture.md §15): whether it is there and whether the user agreed
/// ([claudeProvider]), the card that asks them ([ClaudeConsentCard]), the box to write in ([ClaudeBox]), and how a text
/// and the wait for an answer look. Other features import this file.
///
/// - Offer nothing while [claudeAvailableProvider] is false.
/// - Send nothing before `hasAgreed`: show the card first. After a `403 ai_consent_required` call
///   `ref.read(claudeLoaderProvider.notifier).forget()`, and the card comes back.
///
/// The row on "More" is there without a workspace too, and when the chat is switched off: the agreement can always be taken
/// back.
final aiFeature = Feature(
  key: 'ai',
  strings: const {'ar': aiAr, 'en': aiEn},
  settingsSections: [
    SettingsSection(
      key: 'claude',
      group: SettingsGroup.account,
      icon: LucideIcons.messageCircle,
      labelKey: 'claude.settings.title',
      order: 45,
      isShown: (ref) => ref.watch(claudeAvailableProvider),
      builder: (_) => const ClaudeScreen(),
    ),
  ],
);
