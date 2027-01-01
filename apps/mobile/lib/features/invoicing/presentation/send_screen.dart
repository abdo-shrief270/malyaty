import 'dart:async';

import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:lucide_icons_flutter/lucide_icons.dart';
import 'package:material_ui/material_ui.dart';

import '../../../app/app_strings.dart';
import '../../../core/api/api_failure.dart';
import '../../../core/api/json.dart';
import '../../../core/money/money_formatter.dart';
import '../../../core/session/session_providers.dart';
import '../../../core/widgets/widgets.dart';
import '../../projects/projects_feature.dart' show isolate, workOwnerProvider;
import '../../transactions/transactions_feature.dart'
    show EyeAction, LoadError, OnceKey, OwnerGuard, UnsureNotice, isLost, mayBeRecorded, partError, todayOnPhone;
import '../domain/invoice.dart';
import '../domain/sheet.dart';
import 'invoice_pdf.dart';
import 'invoice_sheet.dart';
import 'invoicing_providers.dart';
import 'parts.dart';
import 'settings_screen.dart';

/// How an invoice went out.
enum Sent {
  byEmail,

  /// It has its number, and somebody sends the PDF by hand.
  byHand,
}

/// The last look at the invoice [id] before it goes out, by email or by hand; or the way to send one again. Null when it
/// was left without.
Future<Sent?> sendInvoice(BuildContext context, String id) =>
    Navigator.of(context).push(MaterialPageRoute<Sent>(builder: (_) => OwnerGuard(child: _SendPage(id))));

class _SendPage extends ConsumerStatefulWidget {
  const _SendPage(this.id);

  final String id;

  @override
  ConsumerState<_SendPage> createState() => _SendPageState();
}

class _SendPageState extends ConsumerState<_SendPage> {
  final _to = TextEditingController();
  final _message = TextEditingController();
  bool _copy = true;

  /// What the fields were filled with. A field nobody typed in follows the invoice.
  ({String to, String message}) _filled = (to: '', message: '');
  final _sendOnce = OnceKey();
  final _issueOnce = OnceKey();
  ({ApiFailure failure, bool isStuck})? _unsure;
  Sent? _going;
  Object? _error;

  static final _email = RegExp(r'^[^\s@]+@[^\s@]+\.[^\s@]+$');

  @override
  void initState() {
    super.initState();
    final now = ref.read(invoiceProvider(widget.id)).value?.value;
    if (now != null) _fill(now);
  }

  @override
  void dispose() {
    _to.dispose();
    _message.dispose();
    super.dispose();
  }

  /// Said in the language of the invoice, about its first line.
  String _usualMessage(FullInvoice invoice) {
    final words = wordsOf(ref, invoice.language);
    final what = invoice.items.firstOrNull?.description.split('\n').first.trim() ?? '';
    final name = ref.read(currentUserProvider)?.firstName ?? '';
    return invoice.items.length == 1 && what.length <= 80
        ? words.t('invoices.send.text', {'what': what, 'name': name})
        : words.t('invoices.send.text_plain', {'name': name});
  }

  void _fill(FullInvoice invoice) {
    final next = (to: invoice.lastSentTo ?? invoice.to.email ?? '', message: _usualMessage(invoice));
    if (_to.text == _filled.to) _to.text = next.to;
    if (_message.text == _filled.message) _message.text = next.message;
    _filled = next;
  }

  void _show(Object error) {
    setState(() => _error = error);
    if (partError(error, 'to') != null || partError(error, 'message') != null) scrollToTop(context);
  }

  /// Runs [send] and says how it went. After a lost answer the invoice is asked for: it is out when [isDone] says so.
  Future<void> _go(
    Sent how,
    FullInvoice invoice, {
    required Future<FullInvoice> Function(InvoicesChanges changes) send,
    required bool Function(FullInvoice now) isDone,
    required OnceKey once,
    required String Function(AppStrings strings, FullInvoice now) said,
  }) async {
    if (_going != null) return;
    setState(() {
      _going = how;
      _error = null;
    });
    // The answer may come after the user left the page or the workspace.
    final messages = LateMessages(context);
    final container = ProviderScope.containerOf(context, listen: false);
    final owner = container.read(workOwnerProvider);
    bool isHere() => container.read(workOwnerProvider) == owner;
    final loader = ref.read(invoiceLoaderProvider(invoice.id).notifier);
    void done(FullInvoice now) {
      messages.say(said(messages.strings, now));
      if (mounted) closePage(context, how);
    }

    try {
      final now = await send(ref.read(invoicesChangesProvider.notifier));
      if (isHere()) done(now);
    } on ApiFailure catch (failure) {
      if (!mounted || !isPageOpen(context)) {
        if (isHere() && failure is! UnauthenticatedFailure) {
          messages.say(leftMessage(messages.strings, failure));
        }
        return;
      }
      FullInvoice? now;
      if (isLost(failure) || failure is ConflictFailure || failure is ForbiddenFailure) now = await loader.look();
      if (!mounted || !isPageOpen(context)) return;
      if (isLost(failure) && now != null && isDone(now)) return done(now);
      setState(() => _going = null);
      if (how == Sent.byEmail && mayBeRecorded(failure)) {
        final isStuck = once.isStuck(failure, ref.read(clockProvider)());
        setState(() => _unsure = (failure: failure, isStuck: isStuck));
        return scrollToTop(context);
      }
      // An invoice gets its number once, whatever happens: only the same failure again needs a new key.
      if (how == Sent.byHand) once.forgetIfStuck(failure, ref.read(clockProvider)());
      _show(failure);
    }
  }

  void _byEmail(FullInvoice invoice) {
    final to = _to.text.trim();
    if (!_email.hasMatch(to)) {
      return _show(
        localValidation({'to': context.t(to.isEmpty ? 'invoices.send.to_missing' : 'invoices.send.to_wrong')}),
      );
    }
    final message = _message.text.trim();
    final Json body = {'to': to, 'message': message.isEmpty ? null : message, 'copy_me': _copy};
    unawaited(
      _go(
        Sent.byEmail,
        invoice,
        send: (changes) => changes.send(invoice.id, body, once: _sendOnce),
        isDone: (now) => now.sentCount > invoice.sentCount && now.lastSentTo == to,
        once: _sendOnce,
        said: (strings, now) =>
            strings.t('invoices.send.sent', {'number': isolate(now.number ?? ''), 'to': isolate(to)}),
      ),
    );
  }

  void _byHand(FullInvoice invoice) => unawaited(
    _go(
      Sent.byHand,
      invoice,
      send: (changes) => changes.issue(invoice.id, once: _issueOnce),
      isDone: (now) => !now.isDraft,
      once: _issueOnce,
      said: (strings, now) => strings.t('invoices.send.ready', {'number': isolate(now.number ?? '')}),
    ),
  );

  void _again(FullInvoice invoice) {
    _sendOnce.forget();
    _byEmail(invoice);
  }

  String? _sentence(AppStrings strings, FullInvoice invoice) => switch (_error) {
    ForbiddenFailure(code: 'forbidden') when invoice.hasStage => strings.t('invoices.send.no_stage'),
    RateLimitedFailure() => strings.t('invoices.send.limit'),
    _ => null,
  };

  bool get _isTyped => _to.text != _filled.to || _message.text != _filled.message;

  @override
  Widget build(BuildContext context) {
    final loaded = ref.watch(invoiceProvider(widget.id));
    ref.listen(invoiceProvider(widget.id), (_, now) {
      if (now.value?.value case final invoice?) _fill(invoice);
    });
    final invoice = loaded.value?.value;
    final number = invoice?.number;
    final canSend = invoice != null && invoice.canSend && invoice.status != InvoiceStatus.cancelled;
    return LeaveGuard(
      unsaved: canSend && _isTyped,
      saving: _going != null,
      child: AppPage(
        title: invoice == null || invoice.isDraft || number == null
            ? context.t('invoices.send.title')
            : context.t('invoices.send.again_title', {'number': isolate(number)}),
        actions: const [EyeAction()],
        bottom: canSend ? _buttons(context, invoice) : null,
        children: [
          Column(
            crossAxisAlignment: CrossAxisAlignment.stretch,
            children: switch (loaded) {
              AsyncValue(value: (value: final invoice, stale: _)) when canSend => _content(context, invoice),
              AsyncValue(value: (value: final invoice, stale: _)) => [
                NoticeCard(
                  key: const Key('no-send'),
                  message: context.t(
                    invoice.status == InvoiceStatus.cancelled
                        ? 'invoices.send.is_void'
                        : invoice.isHeldByStage
                        ? 'invoices.send.no_stage'
                        : 'invoices.send.no_send',
                  ),
                ),
              ],
              AsyncValue(error: NotFoundFailure()) => [ErrorState(message: context.t('invoices.gone'))],
              AsyncValue(:final error?) => [
                LoadError(error, onRetry: () => ref.invalidate(invoiceLoaderProvider(widget.id))),
              ],
              _ => const [LoadingBlocks(rows: 3)],
            },
          ),
        ],
      ),
    );
  }

  Widget _buttons(BuildContext context, FullInvoice invoice) {
    final isZero = invoice.isDraft && invoice.total.amount == 0;
    final sentence = _sentence(context.strings, invoice);
    return Column(
      mainAxisSize: MainAxisSize.min,
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        if (!(_error is ApiFailure && (_error! as ApiFailure).code == 'email_not_verified'))
          InvoiceError(_error, fields: const ['to', 'message'], message: sentence),
        AppButton(
          key: const Key('send-email'),
          label: context.t('invoices.send.email'),
          icon: LucideIcons.send,
          loading: _going == Sent.byEmail,
          onPressed: isZero || _going == Sent.byHand ? null : () => _byEmail(invoice),
        ),
        const SizedBox(height: AppSpacing.sm),
        if (invoice.isDraft)
          AppButton(
            key: const Key('send-myself'),
            label: context.t('invoices.send.myself'),
            kind: AppButtonKind.secondary,
            icon: LucideIcons.download,
            loading: _going == Sent.byHand,
            onPressed: isZero || _going == Sent.byEmail ? null : () => _byHand(invoice),
          )
        else
          // It has its number already: the PDF is all they need.
          PdfButton(key: const Key('send-myself'), invoice: invoice, label: context.t('invoices.send.myself')),
      ],
    );
  }

  List<Widget> _content(BuildContext context, FullInvoice invoice) {
    final settings = ref.watch(invoiceSettingsProvider).value?.value;
    final user = ref.watch(currentUserProvider);
    final isZero = invoice.isDraft && invoice.total.amount == 0;
    final isUnverified =
        (user != null && !user.emailVerified) ||
        switch (_error) {
          ApiFailure(code: 'email_not_verified') => true,
          _ => false,
        };
    return [
      if (_unsure case (:final failure, :final isStuck)) ...[
        UnsureNotice(
          failure,
          isStuck: isStuck,
          message: context.t(unsureKey('invoices.unsure.send', failure, isStuck: isStuck)),
          lookLabel: context.t('invoices.unsure.send.look'),
          lookPermission: 'invoicing.view',
          onLook: () => Navigator.of(context).maybePop(),
          againLabel: context.t('invoices.unsure.send.again'),
          onAgain: _going == null ? () => _again(invoice) : null,
        ),
        const SectionGap(),
      ],
      // Before anything is pressed: it cannot be changed after.
      if (invoice.isDraft)
        Padding(
          padding: const EdgeInsetsDirectional.only(bottom: AppSpacing.lg),
          child: isZero
              ? NoticeCard(key: const Key('send-zero'), message: context.t('invoices.send.zero'))
              : NoticeCard(
                  key: const Key('send-what-happens'),
                  icon: LucideIcons.info,
                  message: context.t('invoices.send.what_happens', {
                    'amount': ref.watch(moneyFormatterProvider).format(invoice.total),
                    'name': isolate(invoice.contact.name),
                  }),
                ),
        ),
      if (isUnverified) ...[ConfirmNotice(email: user?.email ?? ''), const SizedBox(height: AppSpacing.lg)],
      // The details of now are printed when it goes out.
      if (invoice.isDraft && settings != null && settings.canUpdate && settings.paymentDetails == null) ...[
        NoticeCard(
          key: const Key('send-no-details'),
          message: context.t('invoices.send.no_details'),
          actionLabel: context.t('invoices.send.add_details'),
          onAction: () => openInvoiceDetails(context),
        ),
        const SizedBox(height: AppSpacing.lg),
      ],
      AppTextField(
        key: const Key('send-to'),
        controller: _to,
        label: context.t('invoices.send.to'),
        keyboardType: TextInputType.emailAddress,
        textInputAction: TextInputAction.next,
        leftToRight: true,
        maxLength: 254,
        error: partError(_error, 'to'),
        onChanged: (_) => setState(() => _error = partError(_error, 'to') == null ? _error : null),
      ),
      const SizedBox(height: AppSpacing.md),
      LongField(
        key: const Key('send-message'),
        controller: _message,
        label: context.t('invoices.send.message'),
        // It is written to the client, in the language of the invoice.
        direction: invoice.language == InvoiceLanguage.ar ? TextDirection.rtl : TextDirection.ltr,
        lines: 3,
        maxLength: 1000,
        error: partError(_error, 'message'),
        onChanged: (_) => setState(() {}),
      ),
      const SizedBox(height: AppSpacing.md),
      AppListCard(
        children: [
          AppSwitchRow(
            key: const Key('send-copy'),
            title: context.t('invoices.send.copy'),
            caption: user?.email,
            value: _copy,
            onChanged: _going == null ? (copy) => setState(() => _copy = copy) : null,
          ),
        ],
      ),
      const SectionGap(),
      // What it will be called, unless somebody else sends one first.
      InvoiceSheet(
        SheetData.of(
          invoice,
          today: todayOnPhone(ref),
          settings: settings,
          number: invoice.isDraft ? settings?.nextNumberText : null,
        ),
      ),
    ];
  }
}

/// The client answers to the address of the user, so it has to be confirmed before anything is emailed. It goes away when
/// somebody comes back to the app after they opened the link.
class ConfirmNotice extends ConsumerStatefulWidget {
  const ConfirmNotice({super.key, required this.email});

  final String email;

  @override
  ConsumerState<ConfirmNotice> createState() => _ConfirmNoticeState();
}

class _ConfirmNoticeState extends ConsumerState<ConfirmNotice> {
  late final _life = AppLifecycleListener(onResume: () => unawaited(_check()));
  bool _busy = false;
  bool _sent = false;
  Object? _error;

  @override
  void initState() {
    super.initState();
    _life;
  }

  @override
  void dispose() {
    _life.dispose();
    super.dispose();
  }

  Future<void> _check() async {
    try {
      await ref.read(sessionProvider.notifier).refreshUser();
    } on ApiFailure {
      // It is asked again the next time, and the API says so when something is sent.
    }
  }

  Future<void> _resend() async {
    setState(() {
      _busy = true;
      _error = null;
    });
    try {
      await ref.read(authApiProvider).resendVerification();
      if (mounted) setState(() => _sent = true);
    } on ApiFailure catch (failure) {
      if (mounted) setState(() => _error = failure);
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  @override
  Widget build(BuildContext context) => Container(
    key: const Key('confirm-email'),
    padding: const EdgeInsetsDirectional.all(AppSpacing.lg),
    decoration: BoxDecoration(color: AppColors.surface, borderRadius: BorderRadius.circular(AppRadius.tile)),
    child: Column(
      crossAxisAlignment: CrossAxisAlignment.start,
      children: [
        Text(context.t('invoices.send.verify.title'), style: AppText.rowTitle),
        const SizedBox(height: AppSpacing.xs),
        Text(context.t('invoices.send.verify.text', {'email': isolate(widget.email)}), style: AppText.body),
        const SizedBox(height: AppSpacing.md),
        FormError(_error),
        if (_sent)
          Semantics(
            liveRegion: true,
            child: Text(
              context.t('invoices.send.verify.resent'),
              key: const Key('confirm-sent'),
              style: AppText.body.copyWith(color: AppColors.positive),
            ),
          )
        else
          AppButton(
            key: const Key('confirm-resend'),
            label: context.t('invoices.send.verify.resend'),
            kind: AppButtonKind.secondary,
            loading: _busy,
            onPressed: _resend,
          ),
      ],
    ),
  );
}
