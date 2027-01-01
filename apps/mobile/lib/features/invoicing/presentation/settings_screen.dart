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
import '../../attachments/attachments_feature.dart' show AttachmentSourceFailure, FileOrigin, attachmentSourceProvider;
import '../../projects/projects_feature.dart' show workOwnerProvider;
import '../../transactions/transactions_feature.dart'
    show Loading, OfflineNotice, OwnerGuard, baseCurrencyProvider, isLost, partError, todayOnPhone;
import '../data/logo_picture.dart';
import '../domain/invoice.dart';
import '../domain/settings.dart';
import '../domain/sheet.dart';
import 'invoice_form_screen.dart' show LanguageChoice;
import 'invoice_sheet.dart';
import 'invoicing_providers.dart';
import 'parts.dart';

/// Opens what is on every invoice. It needs `invoicing.view`.
Future<void> openInvoiceDetails(BuildContext context) =>
    Navigator.of(context).push(MaterialPageRoute<void>(builder: (_) => const InvoiceDetailsScreen()));

/// The settings row "Invoice details": who invoices are from, how clients pay, and what a new one starts with. The logo
/// is saved at once, everything else with the button.
class InvoiceDetailsScreen extends ConsumerWidget {
  const InvoiceDetailsScreen({super.key});

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final loaded = ref.watch(invoiceSettingsProvider);
    return OwnerGuard(
      child: switch (loaded) {
        AsyncValue(value: (:final value, :final stale)) => _Details(value, stale: stale),
        _ => AppPage(
          title: context.t('invoices.details.title'),
          children: [
            Loading<Object>(
              value: loaded,
              onRetry: () => ref.invalidate(settingsLoaderProvider),
              builder: (_, _) => const SizedBox.shrink(),
            ),
          ],
        ),
      },
    );
  }
}

class _Details extends ConsumerStatefulWidget {
  const _Details(this.settings, {required this.stale});

  final InvoiceSettings settings;
  final bool stale;

  @override
  ConsumerState<_Details> createState() => _DetailsState();
}

/// The fields that are typed, by the name the API gives them. The next number stands for three.
const _texts = [
  'business_name', 'tagline', 'address', 'payment_details', 'next_number', 'due_days', 'default_notes', //
];

String _textOf(InvoiceSettings settings, String field) =>
    switch (field) {
      'business_name' => settings.businessName,
      'tagline' => settings.tagline,
      'address' => settings.address,
      'payment_details' => settings.paymentDetails,
      'next_number' => settings.nextNumberText,
      'due_days' => '${settings.dueDays}',
      _ => settings.defaultNotes,
    } ??
    '';

class _DetailsState extends ConsumerState<_Details> {
  late InvoiceSettings _saved = widget.settings;
  late final _fields = {for (final field in _texts) field: TextEditingController(text: _textOf(_saved, field))};
  late InvoiceLanguage _language = _saved.defaultLanguage;
  bool _busy = false;
  Object? _error;

  @override
  void didUpdateWidget(_Details old) {
    super.didUpdateWidget(old);
    if (!identical(old.settings, widget.settings)) _follow(widget.settings);
  }

  @override
  void dispose() {
    for (final field in _fields.values) {
      field.dispose();
    }
    super.dispose();
  }

  /// What nobody typed in follows what is saved.
  void _follow(InvoiceSettings now) {
    for (final MapEntry(key: name, value: field) in _fields.entries) {
      if (field.text == _textOf(_saved, name)) field.text = _textOf(now, name);
    }
    if (_language == _saved.defaultLanguage) _language = now.defaultLanguage;
    _saved = now;
  }

  String _typed(String field) => _fields[field]!.text.trim();

  /// Only what is different from [saved]; the number goes in its three parts together.
  Json _changes(InvoiceSettings saved) => {
    for (final field in _texts)
      if (_typed(field) != _textOf(saved, field))
        ...switch (field) {
          'next_number' => switch (readNextNumber(_typed(field))) {
            (:final prefix, :final number, :final digits) => {
              'prefix': prefix,
              'next_number': number,
              'digits': digits,
            },
            null => const <String, Object?>{},
          },
          'due_days' => {field: readDays(_typed(field))},
          _ => {field: _typed(field).isEmpty ? null : _typed(field)},
        },
    if (_language != saved.defaultLanguage) 'default_language': _language.name,
  };

  bool get _isTyped =>
      _language != _saved.defaultLanguage || _texts.any((field) => _fields[field]!.text != _textOf(_saved, field));

  Future<void> _save() async {
    if (_busy) return;
    final problems = {
      if (readNextNumber(_typed('next_number')) == null) 'next_number': context.t('invoices.details.next_wrong'),
      if (readDays(_typed('due_days')) == null) 'due_days': context.t('invoices.details.days_wrong'),
    };
    if (problems.isNotEmpty) return setState(() => _error = localValidation(problems));
    final changes = _changes(_saved);
    final sent = {for (final MapEntry(key: name, value: field) in _fields.entries) name: field.text};
    final language = _language;
    setState(() {
      _busy = changes.isNotEmpty;
      _error = null;
    });
    // The answer may come after the user left the page or the workspace.
    final messages = LateMessages(context);
    final container = ProviderScope.containerOf(context, listen: false);
    final owner = container.read(workOwnerProvider);
    bool isHere() => container.read(workOwnerProvider) == owner;
    void done(InvoiceSettings now) {
      messages.say(messages.strings.t('common.saved'));
      if (!mounted) return;
      setState(() {
        _busy = false;
        // What was sent is what is saved, however it was written. What was typed since is still to be saved.
        for (final MapEntry(key: name, value: field) in _fields.entries) {
          if (field.text == sent[name]) field.text = _textOf(now, name);
        }
        if (_language == language) _language = now.defaultLanguage;
        _saved = now;
      });
    }

    if (changes.isEmpty) return done(_saved);
    try {
      final now = await ref.read(settingsChangesProvider.notifier).save(changes);
      if (isHere()) done(now);
    } on ApiFailure catch (failure) {
      if (!mounted || !isPageOpen(context)) {
        if (isHere() && failure is! UnauthenticatedFailure) messages.say(leftMessage(messages.strings, failure));
        return;
      }
      if (isLost(failure)) {
        final now = await ref.read(settingsLoaderProvider.notifier).look();
        if (!mounted || !isPageOpen(context)) return;
        // It was saved after all.
        if (now != null && _changes(now).isEmpty) return done(now);
      }
      setState(() {
        _busy = false;
        _error = failure;
      });
    }
  }

  void _look() {
    final strings = wordsOf(ref, _language);
    final currency = ref.read(baseCurrencyProvider);
    var unit = 1000;
    for (var i = 0; i < ref.read(moneyFormatterProvider).exponentOf(currency); i++) {
      unit *= 10;
    }
    final today = todayOnPhone(ref);
    String? text(String field) => _typed(field).isEmpty ? null : _typed(field);
    unawaited(
      showInvoiceSheet(
        context,
        SheetData.example(
          language: _language,
          currency: currency,
          number: _typed('next_number'),
          today: today,
          dueDays: readDays(_typed('due_days')) ?? _saved.dueDays,
          from: InvoiceSender(
            name: text('business_name') ?? _workspaceName,
            tagline: text('tagline'),
            address: text('address'),
            paymentDetails: text('payment_details'),
          ),
          client: strings.t('invoices.details.example.client'),
          description: strings.t('invoices.details.example.line'),
          amount: unit,
          notes: text('default_notes'),
        ),
      ),
    );
  }

  String get _workspaceName => ref.read(currentWorkspaceProvider)?.name ?? '';

  @override
  Widget build(BuildContext context) {
    ref.watch(currentWorkspaceProvider);
    final canUpdate = _saved.canUpdate;
    return LeaveGuard(
      unsaved: canUpdate && _isTyped,
      saving: _busy,
      child: AppPage(
        title: context.t('invoices.details.title'),
        bottom: canUpdate
            ? Column(
                mainAxisSize: MainAxisSize.min,
                crossAxisAlignment: CrossAxisAlignment.stretch,
                children: [
                  InvoiceError(_error, fields: const [..._texts, 'prefix', 'digits', 'default_language']),
                  AppButton(
                    key: const Key('details-save'),
                    label: context.t('common.save'),
                    loading: _busy,
                    onPressed: _save,
                  ),
                ],
              )
            : null,
        // In one piece: a list would forget what is typed in a field that is scrolled away.
        children: [
          Column(
            crossAxisAlignment: CrossAxisAlignment.stretch,
            children: _content(context, canUpdate: canUpdate),
          ),
        ],
      ),
    );
  }

  Widget _text(
    String field,
    String label, {
    required bool canUpdate,
    required int maxLength,
    int lines = 1,
    String? hint,
    bool leftToRight = false,
    TextInputType? keyboardType,
  }) {
    final error = switch (field) {
      'next_number' => partError(_error, field) ?? partError(_error, 'prefix') ?? partError(_error, 'digits'),
      _ => partError(_error, field),
    };
    void changed(String _) => setState(() => _error = error == null ? _error : null);
    return Padding(
      padding: const EdgeInsetsDirectional.only(bottom: AppSpacing.md),
      child: lines == 1
          ? AppTextField(
              key: Key('details-$field'),
              controller: _fields[field],
              label: context.t(label),
              hint: hint,
              error: error,
              enabled: canUpdate,
              maxLength: maxLength,
              leftToRight: leftToRight,
              keyboardType: keyboardType,
              textInputAction: TextInputAction.next,
              onChanged: changed,
            )
          : LongField(
              key: Key('details-$field'),
              controller: _fields[field]!,
              label: context.t(label),
              error: error,
              enabled: canUpdate,
              maxLength: maxLength,
              lines: lines,
              onChanged: changed,
            ),
    );
  }

  List<Widget> _content(BuildContext context, {required bool canUpdate}) => [
    if (widget.stale) OfflineNotice(onRetry: () => ref.invalidate(settingsLoaderProvider)),
    if (!canUpdate) ...[
      NoticeCard(
        key: const Key('details-read-only'),
        icon: LucideIcons.lock,
        message: context.t('invoices.details.read_only'),
      ),
      const SectionGap(),
    ],
    SectionTitle(title: context.t('invoices.details.from')),
    const SizedBox(height: AppSpacing.sm),
    _Logo(settings: _saved, name: _typed('business_name').isEmpty ? _workspaceName : _typed('business_name')),
    const SizedBox(height: AppSpacing.lg),
    _text(
      'business_name',
      'invoices.details.name',
      canUpdate: canUpdate,
      maxLength: 100,
      // What stands there while nothing is typed.
      hint: _workspaceName,
    ),
    _text('tagline', 'invoices.details.tagline', canUpdate: canUpdate, maxLength: 150),
    _text('address', 'invoices.details.address', canUpdate: canUpdate, maxLength: 500, lines: 2),
    _text('payment_details', 'invoices.details.pay', canUpdate: canUpdate, maxLength: 1000, lines: 3),
    const SectionGap(factor: 0.5),
    SectionTitle(title: context.t('invoices.details.starts')),
    const SizedBox(height: AppSpacing.sm),
    _text('next_number', 'invoices.details.next', canUpdate: canUpdate, maxLength: 29, leftToRight: true),
    _text(
      'due_days',
      'invoices.details.days',
      canUpdate: canUpdate,
      maxLength: 3,
      leftToRight: true,
      keyboardType: TextInputType.number,
    ),
    if (canUpdate)
      LanguageChoice(
        label: context.t('invoices.details.language'),
        value: _language,
        onChanged: (language) => setState(() => _language = language),
      )
    else
      AppListCard(
        children: [
          AppListRow(
            title: context.t('invoices.details.language'),
            caption: context.t('invoices.languages.${_saved.defaultLanguage.name}'),
          ),
        ],
      ),
    const SizedBox(height: AppSpacing.md),
    _text('default_notes', 'invoices.details.note', canUpdate: canUpdate, maxLength: 1000, lines: 2),
    AppButton(
      key: const Key('details-look'),
      label: context.t('invoices.see'),
      kind: AppButtonKind.secondary,
      icon: LucideIcons.eye,
      onPressed: _look,
    ),
  ];
}

/// The logo, and the ways to change it that the phone and the workspace offer.
class _Logo extends ConsumerStatefulWidget {
  const _Logo({required this.settings, required this.name});

  final InvoiceSettings settings;
  final String name;

  @override
  ConsumerState<_Logo> createState() => _LogoState();
}

class _LogoState extends ConsumerState<_Logo> {
  bool _busy = false;
  String? _error;

  Future<void> _change(Future<void> Function(SettingsChanges changes) write, String done) async {
    setState(() {
      _busy = true;
      _error = null;
    });
    final before = widget.settings.logo?.id;
    String? problem;
    try {
      await write(ref.read(settingsChangesProvider.notifier));
    } on UnusableLogo {
      if (mounted) problem = context.t('invoices.details.logo_wrong');
    } on ApiFailure catch (failure) {
      if (!mounted) return;
      problem = invoiceFailureMessage(context.strings, failure);
      // Nobody knows which logo is there now.
      if (isLost(failure)) {
        final now = await ref.read(settingsLoaderProvider.notifier).look();
        if (now != null && now.logo?.id != before) problem = null;
      }
    }
    if (!mounted) return;
    setState(() {
      _busy = false;
      _error = problem;
    });
    if (problem == null && isPageOpen(context)) showAppMessage(context, context.t(done));
  }

  Future<void> _pick(FileOrigin origin) async {
    final source = ref.read(attachmentSourceProvider);
    if (source == null || _busy) return;
    setState(() {
      _busy = true;
      _error = null;
    });
    try {
      final files = await source.pick(origin);
      final file = files.firstOrNull;
      for (final other in files.skip(1)) {
        other.discard();
      }
      if (file == null) return;
      if (!mounted) return file.discard();
      try {
        await _change((changes) async {
          final logo = await ref.read(logoMakerProvider)(file);
          // Another workspace in the meantime: it is not the logo of that one.
          if (!mounted) return;
          await file.use(() => changes.putLogo(logo));
        }, 'invoices.details.logo_saved');
      } finally {
        file.discard();
      }
    } on AttachmentSourceFailure catch (failure) {
      if (!mounted) return;
      setState(
        () => _error = context.t(failure.denied ? 'attachments.error.not_allowed' : 'attachments.error.no_pick'),
      );
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  Future<void> _choose(Set<FileOrigin> origins) async {
    final origin = await showAppSheet<FileOrigin>(
      context,
      title: context.t('invoices.details.logo_pick'),
      builder: (context) => AppListCard(
        children: [
          for (final origin in FileOrigin.values.where(origins.contains))
            AppListRow(
              key: ValueKey('logo-from-${origin.name}'),
              leading: RoundMark(switch (origin) {
                FileOrigin.camera => LucideIcons.camera,
                FileOrigin.gallery => LucideIcons.image,
                FileOrigin.files => LucideIcons.folderOpen,
              }),
              title: context.t(switch (origin) {
                FileOrigin.camera => 'invoices.details.camera',
                FileOrigin.gallery => 'invoices.details.photos',
                FileOrigin.files => 'invoices.details.files',
              }),
              onTap: () => Navigator.of(context).pop(origin),
            ),
        ],
      ),
    );
    if (origin != null && mounted) await _pick(origin);
  }

  Future<void> _remove() => _change((changes) => changes.removeLogo(), 'invoices.details.logo_removed');

  @override
  Widget build(BuildContext context) {
    final canUpdate = widget.settings.canUpdate;
    final origins = ref.watch(attachmentSourceProvider)?.origins ?? const <FileOrigin>{};
    return AppCard(
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Row(
            children: [
              InvoiceLogo(name: widget.name, size: 64),
              const SizedBox(width: AppSpacing.lg),
              Expanded(child: Text(context.t('invoices.details.logo'), style: AppText.rowTitle)),
            ],
          ),
          if (canUpdate) ...[
            const SizedBox(height: AppSpacing.md),
            Wrap(
              spacing: AppSpacing.sm,
              children: [
                if (origins.isNotEmpty)
                  AppButton(
                    key: const Key('logo-change'),
                    label: context.t('invoices.details.change_logo'),
                    kind: AppButtonKind.secondary,
                    icon: LucideIcons.image,
                    loading: _busy,
                    expand: false,
                    onPressed: () => _choose(origins),
                  ),
                if (widget.settings.logo != null)
                  AppButton(
                    key: const Key('logo-remove'),
                    label: context.t('invoices.details.remove_logo'),
                    kind: AppButtonKind.text,
                    expand: false,
                    onPressed: _busy ? null : _remove,
                  ),
              ],
            ),
          ],
          if (_error case final error?)
            Padding(
              padding: const EdgeInsetsDirectional.only(top: AppSpacing.md),
              child: Semantics(
                liveRegion: true,
                child: Text(
                  error,
                  key: const Key('logo-error'),
                  style: AppText.body.copyWith(color: AppColors.danger),
                ),
              ),
            ),
        ],
      ),
    );
  }
}
