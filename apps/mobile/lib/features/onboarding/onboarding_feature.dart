import '../../app/feature.dart';
import 'l10n/strings_ar.dart';
import 'l10n/strings_en.dart';
import 'presentation/welcome_screen.dart';

/// The first minute (WP-601, docs/04-modules-and-onboarding.md §4): a few questions become the first workspace with its
/// accounts. Another workspace is made with the shell's own form.
final onboardingFeature = Feature(
  key: 'onboarding',
  strings: const {'ar': onboardingAr, 'en': onboardingEn},
  welcome: (_) => const WelcomeScreen(),
);
