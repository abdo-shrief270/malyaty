import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';

import '../../core/widgets/widgets.dart';
import '../app_strings.dart';
import '../locale_controller.dart';

/// The frame of the screens a guest sees: the mark and the app's name, a title, the form, and the language switch.
class AuthScaffold extends ConsumerWidget {
  const AuthScaffold({super.key, required this.title, required this.children, this.intro, this.canPop = false});

  final String title;
  final String? intro;
  final List<Widget> children;

  /// Shows a back button (the screen was pushed).
  final bool canPop;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final other = context.strings.languageCode == 'ar' ? 'en' : 'ar';
    return Scaffold(
      appBar: canPop ? AppBar() : null,
      body: SafeArea(
        child: ListView(
          padding: const EdgeInsetsDirectional.fromSTEB(
            AppSpacing.gutter,
            AppSpacing.xl,
            AppSpacing.gutter,
            AppSpacing.xl,
          ),
          children: [
            Row(
              children: [
                const AppMark(),
                const SizedBox(width: AppSpacing.md),
                Expanded(
                  child: Text(context.t('app.name'), key: const Key('app-name'), style: AppText.pageTitle),
                ),
              ],
            ),
            const SectionGap(factor: 2),
            Semantics(header: true, child: Text(title, style: AppText.workspaceName)),
            if (intro != null) ...[
              const SizedBox(height: AppSpacing.xs),
              Text(intro!, style: AppText.body.copyWith(color: AppColors.muted)),
            ],
            const SectionGap(),
            ...children,
            const SectionGap(),
            // Each language is named in its own words, so it is found by someone who cannot read the other.
            AppButton(
              key: const Key('language-switch'),
              label: context.t('language.$other'),
              kind: AppButtonKind.text,
              onPressed: () => ref.read(localeProvider.notifier).set(Locale(other)),
            ),
          ],
        ),
      ),
    );
  }
}
