import 'dart:async';

import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:lucide_icons_flutter/lucide_icons.dart';
import 'package:material_ui/material_ui.dart';

import '../../../app/app_strings.dart';
import '../../../core/api/api_failure.dart';
import '../../../core/session/session_providers.dart';
import '../../../core/widgets/widgets.dart';
import '../../projects/projects_feature.dart' show WorkError, WorkTried, leftWorkMessage, workOwnerProvider;
import '../../transactions/transactions_feature.dart' show OnceKey, OwnerGuard, UnsureNotice, mayBeRecorded;

// How a form or a page writes: one thing at a time, with what became of it said where the person is by then. What is owned,
// zakat and running costs share it. It knows nothing of one kind of record.

mixin WritingState<W extends ConsumerStatefulWidget> on ConsumerState<W> {
  /// The key for something new, the same for the same content until it is known to be recorded.
  final once = OnceKey();

  /// Which button is working.
  String? busy;

  /// Why the last write was refused, and the button that tried it.
  Object? error;
  String? failedAt;

  /// Nobody knows what became of a write. Said until it is known: whatever becomes of a later try, the earlier one may have
  /// been done.
  ({ApiFailure failure, bool isStuck})? unsure;

  /// The refusals of the API in words of the app: a code, and the key of its sentence.
  Map<String, String> get codes;

  /// Something of [fields] is changed: what was wrong there is said no more.
  void change(Set<String> fields, void Function() change) => setState(() {
    change();
    error = withoutFields(error, fields);
  });

  /// Says what is wrong. What is wrong in a field may be out of sight.
  void refuse(Object why, {String at = 'save'}) {
    setState(() {
      error = why;
      failedAt = at;
    });
    if (why is ValidationFailure) toTheTop();
  }

  void toTheTop() {
    final scroll = PrimaryScrollController.maybeOf(context);
    if (scroll?.hasClients ?? false) {
      unawaited(scroll!.animateTo(0, duration: const Duration(milliseconds: 200), curve: Curves.easeOut));
    }
  }

  /// Sends one write at a time for the button [at]. [done] says what it did, or nothing with null, and [then] is called with
  /// the answer while this page is still there. A form is told with [isForm]: where nobody knows the end of it, [unsure] says
  /// so. [lost] is the key of what to say then when the form was left, for something new.
  Future<void> send<R>(
    Future<R> Function() write, {
    String at = 'save',
    String? Function(AppStrings strings, R answer)? done,
    void Function(R answer)? then,
    bool isForm = true,
    String? lost,
    void Function(ApiFailure failure)? refused,
  }) async {
    if (busy != null) return;
    setState(() {
      busy = at;
      error = null;
      failedAt = null;
    });
    // The answer may come after the person left the page or the workspace.
    final messages = LateMessages(context);
    final container = ProviderScope.containerOf(context, listen: false);
    final owner = container.read(workOwnerProvider);
    bool isHere() => container.read(workOwnerProvider) == owner;
    try {
      final answer = await write();
      if (!isHere()) return;
      if (done?.call(messages.strings, answer) case final words?) messages.say(words);
      if (!mounted) return;
      setState(() {
        busy = null;
        unsure = null;
      });
      then?.call(answer);
    } on ApiFailure catch (failure) {
      if (!mounted || !isPageOpen(context)) {
        if (!isHere() || failure is UnauthenticatedFailure) return;
        return messages.say(
          lost != null && mayBeRecorded(failure)
              ? messages.strings.t(lost)
              : leftWorkMessage(
                  messages.strings,
                  failure,
                  tried: isForm ? WorkTried.save : WorkTried.act,
                  codes: codes,
                ),
        );
      }
      final isUnsure = isForm && mayBeRecorded(failure);
      setState(() {
        busy = null;
        if (isUnsure) {
          unsure = (failure: failure, isStuck: lost != null && once.isStuck(failure, ref.read(clockProvider)()));
        }
      });
      if (isUnsure) return toTheTop();
      refuse(failure, at: at);
      refused?.call(failure);
    }
  }

  /// Why the button [at] was refused, under it.
  Widget problemAt(String at, {List<String> fields = const []}) => failedAt != at
      ? const SizedBox.shrink()
      : Padding(
          padding: const EdgeInsetsDirectional.only(top: AppSpacing.sm),
          child: WorkError(error, fields: fields, codes: codes),
        );

  /// The button of a form, with what was refused above it.
  Widget saveButton({
    required String label,
    required VoidCallback onPressed,
    required List<String> fields,
    Key key = const Key('form-save'),
  }) => Column(
    mainAxisSize: MainAxisSize.min,
    crossAxisAlignment: CrossAxisAlignment.stretch,
    children: [
      WorkError(failedAt == 'save' ? error : null, fields: fields, tried: WorkTried.save, codes: codes),
      AppButton(key: key, label: label, loading: busy == 'save', onPressed: busy == null ? onPressed : null),
    ],
  );

  /// What to say at the top of a form while nobody knows whether something new is there. [words] is where its sentences
  /// start: `lost`, `running`, `stuck`, `look` and `again`. [onAgain] sends it as something new.
  Widget unsureNew(
    String words, {
    required String lookPermission,
    required VoidCallback onLook,
    required VoidCallback onAgain,
  }) {
    final now = unsure;
    if (now == null) return const SizedBox.shrink();
    final state = now.isStuck
        ? 'stuck'
        : now.failure.code == 'idempotency_in_progress'
        ? 'running'
        : 'lost';
    return Padding(
      padding: const EdgeInsetsDirectional.only(bottom: AppSpacing.section),
      child: UnsureNotice(
        now.failure,
        isStuck: now.isStuck,
        message: context.t('$words.$state'),
        lookLabel: context.t('$words.look'),
        lookPermission: lookPermission,
        onLook: onLook,
        againLabel: context.t('$words.again'),
        onAgain: busy != null
            ? null
            : () {
                once.forget();
                onAgain();
              },
      ),
    );
  }

  /// The same for a change: to send it again does no harm.
  Widget unsureChange(String key) => unsure == null
      ? const SizedBox.shrink()
      : Padding(
          padding: const EdgeInsetsDirectional.only(bottom: AppSpacing.section),
          child: Semantics(
            liveRegion: true,
            child: NoticeCard(key: const Key('form-unsure'), icon: LucideIcons.info, message: context.t(key)),
          ),
        );
}

/// Opens [screen] as a page of this workspace: it closes when somebody goes to another one.
Future<T?> openOwned<T>(BuildContext context, Widget screen) =>
    Navigator.of(context).push(MaterialPageRoute<T>(builder: (_) => OwnerGuard(child: screen)));
