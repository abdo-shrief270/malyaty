import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:lucide_icons_flutter/lucide_icons.dart';
import 'package:material_ui/material_ui.dart';

import '../../../app/app_strings.dart';
import '../../../core/widgets/widgets.dart';
import '../domain/ai_consent.dart';
import 'claude_providers.dart';

/// Which way [text] is read, by its first letter: people write Arabic in the English app and the other way round. Null
/// without a letter, which leaves it to the language of the app.
TextDirection? writtenDirection(String text) {
  final first = RegExp(r'[A-Za-z\u00C0-\u024F]|[\u0590-\u08FF\uFB1D-\uFDFF\uFE70-\uFEFC]').firstMatch(text)?.group(0);
  if (first == null) return null;
  return first.codeUnitAt(0) < 0x0590 ? TextDirection.ltr : TextDirection.rtl;
}

/// What the user wrote, on their side of the page. [photo] stands over the words.
class ClaudeBubble extends StatelessWidget {
  const ClaudeBubble({super.key, required this.text, this.photo});

  /// Can be empty beside a [photo].
  final String text;
  final Widget? photo;

  @override
  Widget build(BuildContext context) => Align(
    alignment: AlignmentDirectional.centerEnd,
    child: FractionallySizedBox(
      widthFactor: 0.85,
      child: Align(
        alignment: AlignmentDirectional.centerEnd,
        child: Container(
          key: const Key('claude-bubble'),
          padding: const EdgeInsetsDirectional.symmetric(horizontal: AppSpacing.lg, vertical: 10),
          decoration: const BoxDecoration(
            color: AppColors.primarySoft,
            borderRadius: BorderRadiusDirectional.only(
              topStart: Radius.circular(AppRadius.tile),
              topEnd: Radius.circular(AppRadius.tile),
              bottomStart: Radius.circular(AppRadius.tile),
              bottomEnd: Radius.circular(6),
            ),
          ),
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.start,
            mainAxisSize: MainAxisSize.min,
            spacing: AppSpacing.sm,
            children: [
              ?photo,
              if (text.isNotEmpty) Text(text, style: AppText.body, textDirection: writtenDirection(text)),
            ],
          ),
        ),
      ),
    ),
  );
}

/// Claude is on it, which takes some seconds. The dots stand still for whoever asked their phone for less movement.
class ClaudeThinking extends StatefulWidget {
  const ClaudeThinking({super.key, required this.text});

  final String text;

  @override
  State<ClaudeThinking> createState() => _ClaudeThinkingState();
}

class _ClaudeThinkingState extends State<ClaudeThinking> with SingleTickerProviderStateMixin {
  late final _turn = AnimationController(vsync: this, duration: const Duration(milliseconds: 1200));

  @override
  void didChangeDependencies() {
    super.didChangeDependencies();
    if (MediaQuery.disableAnimationsOf(context)) {
      _turn
        ..stop()
        ..value = 0;
    } else if (!_turn.isAnimating) {
      _turn.repeat();
    }
  }

  @override
  void dispose() {
    _turn.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) => Semantics(
    liveRegion: true,
    child: ConstrainedBox(
      key: const Key('claude-thinking'),
      constraints: const BoxConstraints(minHeight: AppSpacing.touch),
      child: Row(
        children: [
          for (var i = 0; i < 3; i++)
            Padding(
              padding: const EdgeInsetsDirectional.only(end: AppSpacing.xs),
              child: FadeTransition(
                opacity: _turn.drive(_Pulse(i / 3)),
                child: const SizedBox.square(
                  dimension: 8,
                  child: DecoratedBox(
                    decoration: BoxDecoration(color: AppColors.primary, shape: BoxShape.circle),
                  ),
                ),
              ),
            ),
          const SizedBox(width: AppSpacing.sm),
          Expanded(
            child: Text(widget.text, style: AppText.body.copyWith(color: AppColors.muted)),
          ),
        ],
      ),
    ),
  );
}

/// Bright once in a turn, [offset] of a turn after the first.
class _Pulse extends Animatable<double> {
  const _Pulse(this.offset);

  final double offset;

  @override
  double transform(double t) {
    final at = (t - offset) % 1.0;
    return 0.35 + 0.65 * (at < 0.5 ? 1 - at * 2 : at * 2 - 1);
  }
}

/// What the user agrees to before anything of theirs goes to Claude. Change its words together with [claudeTextVersion].
class ClaudeConsentCard extends ConsumerStatefulWidget {
  const ClaudeConsentCard({
    super.key,
    required this.agreeLabel,
    required this.refuseLabel,
    required this.onRefused,
    this.onAgreed,
  });

  final String agreeLabel;
  final String refuseLabel;
  final VoidCallback onRefused;

  /// Only a parent that keeps the card on the screen hears it. Others follow [claudeProvider].
  final VoidCallback? onAgreed;

  @override
  ConsumerState<ClaudeConsentCard> createState() => _ClaudeConsentCardState();
}

class _ClaudeConsentCardState extends ConsumerState<ClaudeConsentCard> {
  static const _points = {
    'claude.consent.sent': LucideIcons.messageCircle,
    'claude.consent.asks': LucideIcons.shieldCheck,
    'claude.consent.undo': LucideIcons.undo2,
  };

  bool _busy = false;
  Object? _error;

  Future<void> _agree() async {
    setState(() {
      _busy = true;
      _error = null;
    });
    try {
      await ref.read(claudeLoaderProvider.notifier).agree();
      if (!mounted) return;
      setState(() => _busy = false);
      widget.onAgreed?.call();
    } on Exception catch (error) {
      if (!mounted) return;
      setState(() {
        _busy = false;
        _error = error;
      });
    }
  }

  @override
  Widget build(BuildContext context) {
    final consent = ref.watch(claudeProvider).value;
    final isTextKnown = consent?.isTextKnown ?? true;
    return AppCard(
      key: const Key('claude-consent'),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          Semantics(header: true, child: Text(context.t('claude.consent.title'), style: AppText.sectionTitle)),
          // With words this app does not have, what to do about them says it.
          if (isTextKnown && (consent?.agreedBefore ?? false))
            Padding(
              padding: const EdgeInsetsDirectional.only(top: AppSpacing.sm),
              child: Text(context.t('claude.consent.again'), key: const Key('claude-again'), style: AppText.body),
            ),
          for (final MapEntry(key: words, value: icon) in _points.entries)
            Padding(
              padding: const EdgeInsetsDirectional.only(top: AppSpacing.md),
              child: Row(
                crossAxisAlignment: CrossAxisAlignment.start,
                spacing: AppSpacing.md,
                children: [
                  Padding(
                    padding: const EdgeInsetsDirectional.only(top: 2),
                    child: Icon(icon, size: 20, color: AppColors.primaryStrong),
                  ),
                  Expanded(child: Text(context.t(words), style: AppText.body)),
                ],
              ),
            ),
          if (isTextKnown)
            FormError(_error)
          else
            Padding(
              padding: const EdgeInsetsDirectional.only(top: AppSpacing.md),
              child: NoticeCard(key: const Key('claude-text-old'), message: context.t('claude.consent.old_app')),
            ),
          const SizedBox(height: AppSpacing.lg),
          if (isTextKnown) ...[
            AppButton(key: const Key('claude-agree'), label: widget.agreeLabel, loading: _busy, onPressed: _agree),
            const SizedBox(height: AppSpacing.sm),
          ],
          AppButton(
            key: const Key('claude-refuse'),
            label: widget.refuseLabel,
            kind: AppButtonKind.secondary,
            onPressed: _busy ? null : widget.onRefused,
          ),
        ],
      ),
    );
  }
}
