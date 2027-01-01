import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:lucide_icons_flutter/lucide_icons.dart';
import 'package:material_ui/material_ui.dart';

import '../../../app/app_strings.dart';
import '../../../core/api/api_failure.dart';
import '../../../core/widgets/widgets.dart';
import '../domain/ai_consent.dart';
import 'claude_parts.dart';
import 'claude_providers.dart';

/// "More", Claude: the agreement, and taking it back. Who agreed to an older text can do that too: their chats are still
/// there.
class ClaudeScreen extends ConsumerStatefulWidget {
  const ClaudeScreen({super.key});

  @override
  ConsumerState<ClaudeScreen> createState() => _ClaudeScreenState();
}

class _ClaudeScreenState extends ConsumerState<ClaudeScreen> {
  bool _busy = false;
  Object? _error;

  Future<void> _stop() async {
    final confirmed = await showAppConfirm(
      context,
      title: context.t('claude.settings.stop_title'),
      message: context.t('claude.settings.stop_text'),
      confirmLabel: context.t('claude.settings.stop'),
      danger: true,
    );
    if (!confirmed || !mounted) return;
    // The answer may come after the page was left.
    final messages = LateMessages(context);
    setState(() {
      _busy = true;
      _error = null;
    });
    try {
      await ref.read(claudeLoaderProvider.notifier).withdraw();
      messages.say(messages.strings.t('claude.settings.stopped'));
      if (mounted) setState(() => _busy = false);
    } on ApiFailure catch (failure) {
      if (!mounted) return messages.say(failureMessage(messages.strings, failure));
      setState(() {
        _busy = false;
        _error = failure;
      });
    }
  }

  @override
  Widget build(BuildContext context) => AppPage(
    title: context.t('claude.settings.title'),
    onRefresh: () async => ref.invalidate(claudeLoaderProvider),
    children: [
      Text(context.t('claude.settings.text'), style: AppText.body.copyWith(color: AppColors.muted)),
      const SectionGap(),
      AsyncBody<AiConsent>(
        value: ref.watch(claudeProvider),
        onRetry: () => ref.invalidate(claudeLoaderProvider),
        loading: const LoadingBlocks(rows: 1, rowHeight: 160),
        builder: (context, consent) => !consent.isAvailable
            ? Text(context.t('claude.settings.unavailable'), style: AppText.body)
            : consent.hasAgreed
            ? _agreed(context, consent)
            : Column(
                crossAxisAlignment: CrossAxisAlignment.stretch,
                children: [
                  if (!consent.agreedBefore) ...[
                    Text(context.t('claude.settings.not_agreed'), style: AppText.body),
                    const SizedBox(height: AppSpacing.md),
                  ],
                  ClaudeConsentCard(
                    agreeLabel: context.t('claude.settings.agree'),
                    refuseLabel: context.t('claude.settings.back'),
                    onRefused: () => closePage<void>(context),
                  ),
                  if (consent.agreedBefore) ..._stopParts(context),
                ],
              ),
      ),
    ],
  );

  Widget _agreed(BuildContext context, AiConsent consent) => AppCard(
    key: const Key('claude-agreed'),
    child: Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        Row(
          crossAxisAlignment: CrossAxisAlignment.start,
          spacing: AppSpacing.md,
          children: [
            const Padding(
              padding: EdgeInsetsDirectional.only(top: 2),
              child: Icon(LucideIcons.circleCheck, size: 20, color: AppColors.positive),
            ),
            Expanded(
              child: Text(
                consent.agreedAt == null
                    ? context.t('claude.settings.agreed_once')
                    : context.t('claude.settings.agreed', {
                        'date': formatDay(context.strings, consent.agreedAt!.toLocal()),
                      }),
                style: AppText.body,
              ),
            ),
          ],
        ),
        ..._stopParts(context),
      ],
    ),
  );

  List<Widget> _stopParts(BuildContext context) => [
    FormError(_error),
    const SizedBox(height: AppSpacing.lg),
    AppButton(
      key: const Key('claude-stop'),
      label: context.t('claude.settings.stop'),
      kind: AppButtonKind.danger,
      icon: LucideIcons.trash2,
      loading: _busy,
      onPressed: _stop,
    ),
  ];
}
