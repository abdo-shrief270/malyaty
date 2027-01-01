import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:lucide_icons_flutter/lucide_icons.dart';
import 'package:material_ui/material_ui.dart';

import '../../../app/app_strings.dart';
import '../../../core/api/api_failure.dart';
import '../../../core/widgets/widgets.dart';
import '../../ai/ai_feature.dart';
import '../domain/conversation.dart' show AnswerProblem;
import '../domain/insight.dart';
import 'assistant_box.dart';
import 'assistant_providers.dart';
import 'assistant_screen.dart';
import 'report.dart';
import 'waiting.dart';

/// The `ask_assistant` widget: a box to write to Claude in, which opens the chat with it.
class AskAssistant extends ConsumerStatefulWidget {
  const AskAssistant({super.key});

  @override
  ConsumerState<AskAssistant> createState() => _AskAssistantState();
}

class _AskAssistantState extends ConsumerState<AskAssistant> {
  final _draft = Draft();

  @override
  void dispose() {
    _draft.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) => ref.watch(claudeAvailableProvider)
      ? AssistantBox(
          draft: _draft,
          placeholder: context.t('assistant.home_placeholder'),
          onSend: (what) {
            // The keyboard would come back over the home screen after the chat.
            FocusManager.instance.primaryFocus?.unfocus();
            openAssistant(context, what);
          },
        )
      : const SizedBox.shrink();
}

/// The `month_insight` widget: what Claude finds worth saying about the month. It looks only when the member asks, as that
/// costs a message.
class MonthInsight extends ConsumerWidget {
  const MonthInsight({super.key});

  @override
  Widget build(BuildContext context, WidgetRef ref) => ref.watch(claudeAvailableProvider)
      ? _MonthInsight(key: ValueKey(ref.watch(assistantOwnerProvider)))
      : const SizedBox.shrink();
}

class _MonthInsight extends ConsumerStatefulWidget {
  const _MonthInsight({super.key});

  @override
  ConsumerState<_MonthInsight> createState() => _MonthInsightState();
}

class _MonthInsightState extends ConsumerState<_MonthInsight> with InFront {
  late final _waiting = Waiting(ask: _look, onLost: () => setState(() => _isLost = true));

  /// The question is on its way.
  bool _isAsking = false;

  /// Asked for, but not agreed yet.
  bool _isConsentShown = false;
  bool _isLost = false;
  ApiFailure? _failure;

  @override
  void initState() {
    super.initState();
    ref.listenManual(insightProvider, (_, now) {
      final isThinking = now.value?.status == InsightStatus.thinking;
      if (isThinking && !_waiting.isOn && !_isLost) _waiting.start();
      if (now.hasValue && !isThinking) {
        _waiting.stop();
        _isLost = false;
      }
    }, fireImmediately: true);
  }

  @override
  void dispose() {
    _waiting.stop();
    super.dispose();
  }

  @override
  void onInFront(bool isInFront) => _waiting.isWatched = isInFront;

  Future<bool> _look() async {
    final month = ref.read(insightProvider).value?.month;
    if (month == null) return true;
    await ref.read(insightLoaderProvider.notifier).look(month);
    return !mounted || ref.read(insightProvider).value?.status != InsightStatus.thinking;
  }

  Future<void> _ask(String month) async {
    if (_isAsking) return;
    if (!(ref.read(claudeProvider).value?.hasAgreed ?? false)) return setState(() => _isConsentShown = true);
    setState(() {
      _isAsking = true;
      _isConsentShown = false;
      _failure = null;
    });
    ApiFailure? problem;
    var needsConsent = false;
    try {
      await ref.read(insightLoaderProvider.notifier).ask(month);
    } on ForbiddenFailure catch (failure) {
      needsConsent = failure.code == 'ai_consent_required';
      if (!needsConsent) problem = failure;
    } on ApiFailure catch (failure) {
      problem = failure;
    }
    if (!mounted) return;
    if (needsConsent) ref.read(claudeLoaderProvider.notifier).forget();
    setState(() {
      _isAsking = false;
      _isConsentShown = needsConsent;
      _failure = problem;
    });
  }

  @override
  Widget build(BuildContext context) => AsyncBody(
    value: ref.watch(insightProvider),
    onRetry: () => ref.invalidate(insightLoaderProvider),
    loading: const SkeletonBlock(height: 140, radius: AppRadius.card),
    builder: (context, insight) {
      if (_isConsentShown) {
        return ClaudeConsentCard(
          agreeLabel: context.t('assistant.insight.agree'),
          refuseLabel: context.t('assistant.not_now'),
          onRefused: () => setState(() => _isConsentShown = false),
          onAgreed: () => _ask(insight.month),
        );
      }
      final month = context.t('date.month.${insight.monthNumber}');
      return AppCard(
        key: const Key('month-insight'),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.stretch,
          spacing: AppSpacing.md,
          children: [
            Semantics(
              header: true,
              child: Text(context.t('assistant.insight.title', {'month': month}), style: AppText.sectionTitle),
            ),
            ..._content(context, insight, month),
          ],
        ),
      );
    },
  );

  List<Widget> _content(BuildContext context, Insight insight, String month) {
    if (_isAsking) return [_thinking(context)];
    final failure = _failure;
    final ask = AppButton(
      key: const Key('insight-ask'),
      label: context.t(switch (insight.status) {
        InsightStatus.done => 'assistant.insight.again',
        InsightStatus.failed => 'common.try_again',
        _ => 'assistant.insight.ask',
      }),
      kind: insight.status == InsightStatus.none ? AppButtonKind.primary : AppButtonKind.secondary,
      onPressed: () => _ask(insight.month),
    );
    return [
      ...switch (insight.status) {
        InsightStatus.none => [
          _said(context.t('assistant.insight.offer', {'month': month})),
        ],
        InsightStatus.failed => [
          NoticeCard(
            key: const Key('insight-failed'),
            message: context.t(switch (insight.problem) {
              AnswerProblem.refused => 'assistant.insight.refused',
              AnswerProblem.paused => 'assistant.failed.paused',
              // It is no chat that could be shortened.
              _ => 'assistant.failed.unavailable',
            }),
          ),
        ],
        InsightStatus.thinking when _isLost => [
          NoticeCard(
            key: const Key('insight-lost'),
            message: context.t('assistant.failed.lost'),
            actionLabel: context.t('assistant.look_again'),
            onAction: () {
              setState(() => _isLost = false);
              _waiting.start();
            },
          ),
        ],
        InsightStatus.thinking => [_thinking(context)],
        InsightStatus.done => [
          if (insight.headline case final headline?)
            Text(headline, style: AppText.rowTitle, textDirection: writtenDirection(headline)),
          for (final point in insight.points) _Point(point),
          Text(
            [
              if (insight.writtenAt case final at?)
                context.t('assistant.insight.written', {'at': formatMoment(context.strings, at)}),
              context.t('assistant.insight.note'),
            ].join(' '),
            style: AppText.caption,
          ),
          ReportAnswer((messageId: null, month: insight.month), key: const Key('insight-report')),
        ],
      },
      if (failure is QuotaExceededFailure)
        NoticeCard(
          key: const Key('insight-used-up'),
          message: '${context.t('assistant.limit.title')}. ${limitText(context.strings, failure.resetsOn)}',
        )
      else if (failure != null)
        NoticeCard(
          key: const Key('insight-failure'),
          icon: LucideIcons.circleAlert,
          message: failure.code == 'insight_no_data'
              ? context.t('assistant.insight.no_data', {'month': month})
              : failureMessage(context.strings, failure),
        ),
      if (insight.status != InsightStatus.thinking && failure is! QuotaExceededFailure) ask,
    ];
  }

  static Widget _said(String text) => Text(text, style: AppText.body.copyWith(color: AppColors.muted));

  static Widget _thinking(BuildContext context) => ClaudeThinking(text: context.t('assistant.insight.thinking'));
}

class _Point extends StatelessWidget {
  const _Point(this.point);

  final ({InsightTone tone, String title, String text, Money? amount}) point;

  @override
  Widget build(BuildContext context) {
    final (icon, color) = switch (point.tone) {
      InsightTone.good => (LucideIcons.circleCheck, AppColors.positive),
      InsightTone.watch => (LucideIcons.circleAlert, AppColors.attention),
      InsightTone.plain => (LucideIcons.dot, AppColors.muted),
    };
    return Row(
      crossAxisAlignment: CrossAxisAlignment.start,
      spacing: AppSpacing.md,
      children: [
        Padding(
          padding: const EdgeInsetsDirectional.only(top: 2),
          child: Icon(
            icon,
            size: 20,
            color: color,
            semanticLabel: point.tone == InsightTone.plain ? null : context.t('assistant.insight.${point.tone.name}'),
          ),
        ),
        Expanded(
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.stretch,
            children: [
              Text(point.title, style: AppText.rowTitle, textDirection: writtenDirection(point.title)),
              if (point.amount case final amount?)
                Align(alignment: AlignmentDirectional.centerStart, child: MoneyText(amount)),
              Text(point.text, style: AppText.body, textDirection: writtenDirection(point.text)),
            ],
          ),
        ),
      ],
    );
  }
}
