import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:lucide_icons_flutter/lucide_icons.dart';
import 'package:material_ui/material_ui.dart';

import '../../core/api/api_failure.dart';
import '../../core/session/session_providers.dart';
import '../../core/widgets/widgets.dart';
import '../app_strings.dart';
import '../locale_controller.dart';

/// Changes the language of the app, and of the account (`PATCH /me`), which is the language of its emails.
Future<void> showLanguageSheet(BuildContext context) {
  return showAppSheet<void>(context, title: context.t('language.title'), builder: (_) => const _LanguageList());
}

class _LanguageList extends ConsumerWidget {
  const _LanguageList();

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final current = context.strings.languageCode;
    return AppListCard(
      children: [
        for (final code in const ['ar', 'en'])
          AppListRow(
            key: ValueKey('language-$code'),
            // Each language in its own words.
            title: AppStrings(Locale(code)).t('language.$code'),
            trailing: code == current
                ? Semantics(
                    label: context.t('common.selected'),
                    child: const Icon(LucideIcons.check, color: AppColors.primary),
                  )
                : null,
            onTap: () async {
              Navigator.of(context).pop();
              ref.read(localeProvider.notifier).set(Locale(code));
              if (!ref.read(sessionProvider).isSignedIn) return;
              try {
                await ref.read(sessionProvider.notifier).updateProfile(locale: code);
              } on ApiFailure {
                // The app already speaks the language; the account follows the next time this is saved.
              }
            },
          ),
      ],
    );
  }
}
