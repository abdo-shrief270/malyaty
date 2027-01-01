import 'package:flutter/services.dart' show LengthLimitingTextInputFormatter;
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:lucide_icons_flutter/lucide_icons.dart';
import 'package:material_ui/material_ui.dart';

import '../../../app/app_strings.dart';
import '../../../core/api/api_failure.dart';
import '../../../core/widgets/widgets.dart';
import '../../transactions/transactions_feature.dart' show FilterChoice, OwnerGuard;
import '../data/assistant_api.dart';
import '../domain/conversation.dart';
import 'assistant_providers.dart';

/// What was reported since the app was opened. An answer that is scrolled away forgets its own state.
final _reportedProvider = Provider<Set<Reported>>((ref) {
  ref.watch(assistantOwnerProvider);
  return {};
});

/// Under what Claude wrote: tell us that it is offensive or wrong, without leaving the app, which Google Play asks for.
class ReportAnswer extends ConsumerStatefulWidget {
  const ReportAnswer(this.about, {super.key});

  final Reported about;

  @override
  ConsumerState<ReportAnswer> createState() => _ReportAnswerState();
}

class _ReportAnswerState extends ConsumerState<ReportAnswer> {
  Future<void> _open() async {
    final isSent = await showAppSheet<bool>(
      context,
      title: context.t('assistant.report.title'),
      builder: (_) => OwnerGuard(isSheet: true, child: _ReportForm(widget.about)),
    );
    if (!mounted || isSent != true) return;
    setState(() => ref.read(_reportedProvider).add(widget.about));
  }

  @override
  Widget build(BuildContext context) => Align(
    alignment: AlignmentDirectional.centerStart,
    child: ref.watch(_reportedProvider).contains(widget.about)
        ? Semantics(
            liveRegion: true,
            child: Text(context.t('assistant.report.sent'), key: const Key('reported'), style: AppText.caption),
          )
        : TextButton.icon(
            key: const Key('report'),
            onPressed: _open,
            style: TextButton.styleFrom(
              foregroundColor: AppColors.muted,
              textStyle: AppText.caption,
              padding: const EdgeInsetsDirectional.only(end: AppSpacing.md),
            ),
            icon: const Icon(LucideIcons.flag, size: 14),
            label: Text(context.t('assistant.report.open')),
          ),
  );
}

/// Closes with true once it was sent. It says what goes along: nobody of us can read a chat otherwise.
class _ReportForm extends ConsumerStatefulWidget {
  const _ReportForm(this.about);

  final Reported about;

  @override
  ConsumerState<_ReportForm> createState() => _ReportFormState();
}

class _ReportFormState extends ConsumerState<_ReportForm> {
  final _note = TextEditingController();
  ReportReason _reason = ReportReason.offensive;
  bool _isSending = false;
  ApiFailure? _failure;

  @override
  void dispose() {
    _note.dispose();
    super.dispose();
  }

  Future<void> _send() async {
    setState(() {
      _isSending = true;
      _failure = null;
    });
    try {
      await ref.read(assistantApiProvider).report(widget.about, reason: _reason, note: _note.text.trim());
      // The sheet may be closed already, and what is under it stays.
      if (mounted && (ModalRoute.of(context)?.isCurrent ?? false)) Navigator.of(context).pop(true);
    } on ApiFailure catch (failure) {
      if (mounted) {
        setState(() {
          _isSending = false;
          _failure = failure;
        });
      }
    }
  }

  @override
  Widget build(BuildContext context) => Column(
    key: const Key('report-form'),
    crossAxisAlignment: CrossAxisAlignment.stretch,
    children: [
      Wrap(
        spacing: AppSpacing.sm,
        children: [
          for (final reason in ReportReason.values)
            FilterChoice(
              key: ValueKey('reason-${reason.name}'),
              label: context.t('assistant.report.${reason.name}'),
              selected: reason == _reason,
              onTap: () => setState(() => _reason = reason),
            ),
        ],
      ),
      const SizedBox(height: AppSpacing.md),
      // So that a screen reader says what the field is for.
      MergeSemantics(
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.stretch,
          children: [
            Padding(
              padding: const EdgeInsetsDirectional.only(start: AppSpacing.xs, bottom: 6),
              child: Text(
                context.t('assistant.report.note'),
                style: AppText.caption.copyWith(color: AppColors.ink, fontWeight: FontWeight.w600),
              ),
            ),
            TextField(
              key: const Key('report-note'),
              controller: _note,
              minLines: 2,
              maxLines: 5,
              keyboardType: TextInputType.multiline,
              inputFormatters: [LengthLimitingTextInputFormatter(500)],
              style: AppText.body,
            ),
          ],
        ),
      ),
      const SizedBox(height: AppSpacing.md),
      Text(context.t('assistant.report.along'), style: AppText.body.copyWith(color: AppColors.muted)),
      if (_failure case final failure?) ...[
        const SizedBox(height: AppSpacing.md),
        Semantics(
          liveRegion: true,
          child: NoticeCard(
            key: const Key('report-failure'),
            icon: LucideIcons.circleAlert,
            message: failure is RateLimitedFailure
                ? context.t('assistant.report.too_many')
                : failureMessage(context.strings, failure),
          ),
        ),
      ],
      const SizedBox(height: AppSpacing.lg),
      AppButton(
        key: const Key('report-send'),
        label: context.t('assistant.report.send'),
        loading: _isSending,
        onPressed: _send,
      ),
    ],
  );
}
