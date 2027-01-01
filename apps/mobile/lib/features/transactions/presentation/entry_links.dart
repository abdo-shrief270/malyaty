import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:lucide_icons_flutter/lucide_icons.dart';
import 'package:material_ui/material_ui.dart';

import '../../../app/app_strings.dart';
import '../../../app/settings/module_names.dart';
import '../../../core/api/api_failure.dart';
import '../../../core/session/session_providers.dart';
import '../../../core/widgets/widgets.dart';
import '../domain/transaction.dart';
import 'parts.dart';

/// What of a transaction another record can need as it is.
enum EntryPart { type, account, amount, day, contact, categories }

/// The way from a transaction to the record that needs it as it is, such as a loan. The feature of that record hands it
/// in under the key of its module: it knows this one, so this one does not import it.
abstract interface class EntryHolder {
  /// "Open the loan".
  String get labelKey;

  /// The key of what it says over the amount, such as "You lent", or null for the word of the type.
  String? headingOf(Transaction entry);

  /// What the record needs as it is: the API refuses a change of it (`409 transaction_in_use`).
  Set<EntryPart> get keeps;

  /// Whether the user may go there.
  bool isSeen(WidgetRef ref, Transaction entry);

  /// The id of the record, or null when there is none any more. It stops asking when [goOn] says no.
  Future<String?> find(WidgetRef ref, Transaction entry, {required bool Function() goOn});
  void open(BuildContext context, String id);
}

class EntryHolders extends Notifier<Map<String, EntryHolder>> {
  @override
  Map<String, EntryHolder> build() => const {};

  void add(String module, EntryHolder holder) => state = {...state, module: holder};
}

final entryHoldersProvider = NotifierProvider<EntryHolders, Map<String, EntryHolder>>(EntryHolders.new);

/// What a payment of something owed, and the adjustment of a balance, need. This feature knows both modules.
const _keptByOthers = <String, Set<EntryPart>>{
  'contacts': {EntryPart.type, EntryPart.account, EntryPart.amount, EntryPart.contact},
  'accounts': {EntryPart.type, EntryPart.account, EntryPart.amount, EntryPart.day},
};

/// What of [entry] has to stay. For a record nobody here knows it is not known, and the API says it.
Set<EntryPart> keptOf(WidgetRef ref, Transaction entry) => entry.heldBy == null || entry.isCancelled
    ? const {}
    : ref.watch(entryHoldersProvider)[entry.holder]?.keeps ?? _keptByOthers[entry.holder] ?? const {};

/// Splits an expense with others. The feature that does it hands it in, like [EntryHolder].
abstract interface class EntrySplitter {
  /// Whether the user may.
  bool isOffered(WidgetRef ref);
  void split(BuildContext context, Transaction entry);
}

class EntrySplitterDoor extends Notifier<EntrySplitter?> {
  @override
  EntrySplitter? build() => null;

  void use(EntrySplitter splitter) => state = splitter;
}

final entrySplitterProvider = NotifierProvider<EntrySplitterDoor, EntrySplitter?>(EntrySplitterDoor.new);

/// What keeps [entry] as it is, in the words of the API, and the way there. Which record it is is asked when somebody
/// wants to go.
class HeldNotice extends ConsumerStatefulWidget {
  const HeldNotice(this.entry, {super.key});

  final Transaction entry;

  @override
  ConsumerState<HeldNotice> createState() => _HeldNoticeState();
}

class _HeldNoticeState extends ConsumerState<HeldNotice> {
  bool _busy = false;
  String? _problem;

  Future<void> _open(EntryHolder holder) async {
    setState(() {
      _busy = true;
      _problem = null;
    });
    String? id;
    String? problem;
    try {
      id = await holder.find(ref, widget.entry, goOn: () => mounted);
      if (id == null && mounted) problem = context.t('transactions.holder.missing');
    } on ApiFailure catch (failure) {
      if (mounted) problem = transactionsFailureMessage(context.strings, failure);
    }
    if (!mounted) return;
    setState(() {
      _busy = false;
      _problem = problem;
    });
    // Not over what the person opened meanwhile.
    if (id != null && isPageOpen(context)) holder.open(context, id);
  }

  @override
  Widget build(BuildContext context) {
    final entry = widget.entry;
    final holder = ref.watch(entryHoldersProvider)[entry.holder];
    // The API says what to do about it, which is for whoever may.
    final mayChange = ref.watch(canProvider('transactions.update'));
    final module = entry.holder;
    final isOff = module != null && (ref.watch(capabilitiesProvider).value?.isOff(module) ?? false);
    return Column(
      crossAxisAlignment: CrossAxisAlignment.start,
      children: [
        NoticeCard(
          key: const Key('entry-held'),
          icon: LucideIcons.link,
          message: [
            mayChange ? entry.heldBy! : context.t('transactions.holder.of_other'),
            if (mayChange && isOff)
              context.t('features.switch_on_first', {'module': moduleName(context.strings, module)}),
          ].join(' '),
        ),
        if (holder != null && holder.isSeen(ref, entry))
          AppButton(
            key: const Key('entry-holder'),
            label: context.t(holder.labelKey),
            kind: AppButtonKind.text,
            expand: false,
            loading: _busy,
            onPressed: () => _open(holder),
          ),
        if (_problem case final problem?)
          Semantics(
            liveRegion: true,
            child: Text(
              problem,
              key: const Key('holder-error'),
              style: AppText.body.copyWith(color: AppColors.danger),
            ),
          ),
      ],
    );
  }
}
