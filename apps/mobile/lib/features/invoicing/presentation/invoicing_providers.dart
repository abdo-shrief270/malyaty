import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../core/api/api_client.dart' show UploadFile;
import '../../../core/api/idempotency_key.dart';
import '../../../core/api/json.dart';
import '../../../core/session/session_providers.dart';
import '../../accounts/accounts_feature.dart' show accountsLoaderProvider;
import '../../contacts/contacts_feature.dart' show contactsChangesProvider;
import '../../projects/projects_feature.dart'
    show
        HomeWidgetLoader,
        Loaded,
        Milestone,
        MilestoneStatus,
        Project,
        WorkChange,
        WorkChanges,
        WorkFeed,
        WorkFeedLoader,
        WorkRecordLoader,
        onlyOf,
        projectChangesProvider,
        projectsApiProvider,
        workOwnerProvider;
import '../../time_tracking/time_tracking_feature.dart' show TimeEntry, timeApiProvider, timeChangesProvider;
import '../../transactions/transactions_feature.dart' show transactionChangesProvider;
import '../data/invoicing_api.dart';
import '../domain/draft.dart';
import '../domain/invoice.dart';
import '../domain/settings.dart';

// ---------------------------------------------------------------------------------------------------------------
// Writes

/// The writes on invoices. The state is the last one. Whatever shows an invoice listens to it to load again.
class InvoicesChanges extends WorkChanges<FullInvoice> {
  InvoicingApi get _api => ref.read(invoicingApiProvider);

  /// The stages and the hours of its project are on an invoice now, or not any more.
  void _work() {
    ref.read(projectChangesProvider.notifier).reload();
    ref.read(timeChangesProvider.notifier).reload();
  }

  /// Also what the client owes is another amount.
  void _dues() {
    _work();
    ref.read(contactsChangesProvider.notifier).reload();
  }

  /// Also there is a transaction, and its account has another balance.
  void _money() {
    _dues();
    ref.read(transactionChangesProvider.notifier).reload();
    ref.read(accountsLoaderProvider.notifier).balancesChanged();
  }

  static FullInvoice _same(FullInvoice invoice) => invoice;

  Future<FullInvoice> create(Json body, {required IdempotencyKey once}) => write(
    () => _api.create(body, once: once),
    saved: _same,
    also: _work,
  );

  Future<FullInvoice> save(String id, Json changes) => write(() => _api.update(id, changes), saved: _same, also: _work);

  Future<void> delete(String id) => remove(id, () => _api.delete(id), also: _work);

  Future<FullInvoice> issue(String id, {required IdempotencyKey once}) => write(
    () => _api.issue(id, once: once),
    saved: _same,
    also: _dues,
  );

  Future<FullInvoice> send(String id, Json body, {required IdempotencyKey once}) => write(
    () => _api.send(id, body, once: once),
    saved: _same,
    also: _dues,
  );

  Future<({FullInvoice invoice, InvoicePayment? payment})> pay(String id, Json body, {required IdempotencyKey once}) =>
      write(
        () => _api.pay(id, body, once: once),
        saved: (answer) => answer.invoice,
        also: _money,
      );

  Future<FullInvoice> cancel(String id) => write(() => _api.cancel(id), saved: _same, also: _dues);
}

final invoicesChangesProvider = NotifierProvider<InvoicesChanges, WorkChange<FullInvoice>?>(InvoicesChanges.new);

/// The writes on what is on every invoice.
class SettingsChanges extends WorkChanges<InvoiceSettings> {
  InvoicingApi get _api => ref.read(invoicingApiProvider);

  static InvoiceSettings _same(InvoiceSettings settings) => settings;

  Future<InvoiceSettings> save(Json changes) => write(() => _api.saveSettings(changes), saved: _same);

  Future<InvoiceSettings> putLogo(UploadFile file) => write(() => _api.putLogo(file), saved: _same);

  Future<void> removeLogo() => remove(null, _api.removeLogo);
}

final settingsChangesProvider = NotifierProvider<SettingsChanges, WorkChange<InvoiceSettings>?>(SettingsChanges.new);

/// Loads again after a write on what an invoice stands on: a payment was taken off or cancelled, a client or a project
/// has another name.
void _followOthers(Ref ref, void Function() reload) {
  ref
    ..listen(contactsChangesProvider, (_, _) => reload())
    ..listen(transactionChangesProvider, (_, _) => reload())
    ..listen(projectChangesProvider, (_, _) => reload());
}

// ---------------------------------------------------------------------------------------------------------------
// The list

typedef InvoiceFeed = WorkFeed<Invoice>;

extension InvoiceFeedTotals on InvoiceFeed {
  /// Over every page. Null while nobody knows them.
  InvoiceTotals? get totals => meta['totals'] is Json ? InvoiceTotals.fromJson(asJson(meta['totals'])) : null;
}

/// The invoices a query asks for. The first page of [allInvoices] is kept on the phone for display.
class InvoiceFeedLoader extends WorkFeedLoader<Invoice> {
  InvoiceFeedLoader(this.query);

  final InvoiceQuery query;

  @override
  void listen() {
    ref.listen(invoicesChangesProvider, (_, change) => follow(change));
    _followOthers(ref, ref.invalidateSelf);
  }

  @override
  Future<Json> page(String? cursor) => ref.read(invoicingApiProvider).invoicesRaw(query, cursor: cursor);

  @override
  Invoice parse(Json json) => Invoice.fromJson(json);

  @override
  Json forPhone(Json json) => Invoice.forPhone(json);

  @override
  String? get cacheName => query == allInvoices ? 'invoices' : null;

  @override
  bool get isOfOneWorkspace => query.search.isNotEmpty || query.projectId != null;

  @override
  String idOf(Invoice item) => item.id;

  @override
  bool matches(Invoice item) => query.matches(item);
}

final invoiceFeedLoaderProvider = AsyncNotifierProvider.autoDispose
    .family<InvoiceFeedLoader, Owned<InvoiceFeed>, InvoiceQuery>(InvoiceFeedLoader.new);

/// The invoices of the current workspace that a query asks for. [invoiceFeedLoaderProvider] loads the next page.
final invoiceFeedProvider = Provider.autoDispose.family<AsyncValue<InvoiceFeed>, InvoiceQuery>(
  (ref, query) => onlyOf(ref.watch(invoiceFeedLoaderProvider(query)), ref.watch(workOwnerProvider)),
);

// ---------------------------------------------------------------------------------------------------------------
// One invoice, and the settings

extension Look<T> on WorkRecordLoader<T> {
  /// Asks again and gives the new answer, or null when the API gave none.
  Future<T?> look() async => await refresh() ? shown?.value.value : null;
}

/// One invoice by its id. It stays in memory only: what a list leaves out (an email address, how to pay) is never kept.
class InvoiceLoader extends WorkRecordLoader<FullInvoice> {
  InvoiceLoader(this.id);

  final String id;

  /// Deleted: there is nothing left to ask for, and its screen closes by itself.
  bool _isGone = false;

  @override
  bool get isOfOneWorkspace => true;

  void _reload() {
    if (!_isGone) ref.invalidateSelf();
  }

  @override
  void listen() {
    ref.listen(invoicesChangesProvider, (_, change) {
      if (change?.goneId == id) _isGone = true;
      if (change?.saved case final saved? when saved.id == id) put(change!.owner, saved);
      _reload();
    });
    // A draft is printed with the details of now.
    ref.listen(settingsChangesProvider, (_, _) => _reload());
    _followOthers(ref, _reload);
  }

  @override
  Future<FullInvoice> fetch(bool Function() goOn) => ref.read(invoicingApiProvider).invoice(id);
}

final invoiceLoaderProvider = AsyncNotifierProvider.autoDispose
    .family<InvoiceLoader, Owned<Loaded<FullInvoice>>, String>(InvoiceLoader.new);

final invoiceProvider = Provider.autoDispose.family<AsyncValue<Loaded<FullInvoice>>, String>(
  (ref, id) => onlyOf(ref.watch(invoiceLoaderProvider(id)), ref.watch(workOwnerProvider)),
);

/// It loads again after a write on an invoice too: the next number is another one then.
class SettingsLoader extends WorkRecordLoader<InvoiceSettings> {
  @override
  bool get isOfOneWorkspace => false;

  @override
  void listen() {
    ref
      ..listen(settingsChangesProvider, (_, change) {
        if (change?.saved case final saved?) put(change!.owner, saved);
        ref.invalidateSelf();
      })
      ..listen(invoicesChangesProvider, (_, _) => ref.invalidateSelf());
  }

  @override
  Future<InvoiceSettings> fetch(bool Function() goOn) => ref.read(invoicingApiProvider).settings();
}

final settingsLoaderProvider = AsyncNotifierProvider.autoDispose<SettingsLoader, Owned<Loaded<InvoiceSettings>>>(
  SettingsLoader.new,
);

/// What is on every invoice of the current workspace. Everybody with `invoicing.view` sees it.
final invoiceSettingsProvider = Provider.autoDispose<AsyncValue<Loaded<InvoiceSettings>>>(
  (ref) => onlyOf(ref.watch(settingsLoaderProvider), ref.watch(workOwnerProvider)),
);

// ---------------------------------------------------------------------------------------------------------------
// The work of a project

/// Which work can go on an invoice: of the project [projectId], for the draft [invoiceId] or for a new one.
typedef WorkQuery = ({String projectId, String? invoiceId});

/// The stages nobody was asked to pay by another invoice, and the hours the client pays for, the oldest first. What the
/// saved draft has already counts too, so that a line can be taken off and put back before it is saved.
class WorkToBill {
  const WorkToBill({required this.project, required this.stages, required this.hours});

  /// Null for whoever may not see projects.
  final Project? project;
  final List<Milestone> stages;
  final List<TimeEntry> hours;

  /// Only who may change the project may ask the client for a stage of it.
  bool get mayAddStage => project?.canUpdate ?? false;

  /// What [line] is about went on another invoice meanwhile.
  bool isTaken(DraftLine line) {
    if (line.milestoneId case final id?) return project != null && !stages.any((stage) => stage.id == id);
    if (!line.isTime) return false;
    final free = {for (final entry in hours) entry.id};
    return !line.timeEntryIds.every(free.contains);
  }
}

class WorkToBillLoader extends WorkRecordLoader<WorkToBill> {
  WorkToBillLoader(this.query);

  final WorkQuery query;

  @override
  bool get isOfOneWorkspace => true;

  /// Its own writes come this way too.
  @override
  void listen() {
    ref
      ..listen(projectChangesProvider, (_, _) => ref.invalidateSelf())
      ..listen(timeChangesProvider, (_, _) => ref.invalidateSelf());
  }

  static bool _isFree(Milestone stage, String? invoiceId) => stage.invoice == null
      ? (stage.status == MilestoneStatus.planned || stage.status == MilestoneStatus.due) && stage.paid.amount == 0
      : stage.invoice!.id == invoiceId;

  @override
  Future<WorkToBill> fetch(bool Function() goOn) async {
    final (:projectId, :invoiceId) = query;
    final seesTime = ref.read(canProvider('time_tracking.view'));
    final draft = invoiceId == null ? null : ref.read(invoiceProvider(invoiceId)).value?.value;
    final onDraft = {
      if (draft?.project?.id == projectId)
        for (final item in draft!.items) ...item.timeEntryIds,
    };
    final projectNow = ref.read(canProvider('projects.view'))
        ? ref.read(projectsApiProvider).project(projectId)
        : Future<Project?>.value();
    final open = seesTime
        ? ref.read(timeApiProvider).toInvoice(projectId: projectId)
        : Future.value(const <TimeEntry>[]);
    final own = seesTime && onDraft.isNotEmpty
        ? ref.read(invoicingApiProvider).timeOnDraft(projectId, onDraft)
        : Future.value(const <TimeEntry>[]);
    // All at once, and the first failure is the one that counts.
    await Future.wait([projectNow, open, own]);
    final project = await projectNow;
    return WorkToBill(
      project: project,
      stages: [
        for (final stage in project?.milestones ?? const <Milestone>[])
          if (_isFree(stage, invoiceId)) stage,
      ],
      hours: {
        for (final entry in [...await open, ...await own]) entry.id: entry,
      }.values.toList()..sort((a, b) => a.workedOn.compareTo(b.workedOn)),
    );
  }
}

final workToBillLoaderProvider = AsyncNotifierProvider.autoDispose
    .family<WorkToBillLoader, Owned<Loaded<WorkToBill>>, WorkQuery>(WorkToBillLoader.new);

final workToBillProvider = Provider.autoDispose.family<AsyncValue<Loaded<WorkToBill>>, WorkQuery>(
  (ref, query) => onlyOf(ref.watch(workToBillLoaderProvider(query)), ref.watch(workOwnerProvider)),
);

// ---------------------------------------------------------------------------------------------------------------
// The home page

/// The widget `invoices_unpaid`: what clients owe, and the invoices whose day comes first.
class UnpaidLoader extends HomeWidgetLoader {
  @override
  String get cacheName => 'invoices.home';

  @override
  void listen() {
    super.listen();
    ref.listen(invoicesChangesProvider, (_, _) => ref.invalidateSelf());
    _followOthers(ref, ref.invalidateSelf);
  }

  @override
  Future<Json?> fetch() => ref.read(invoicingApiProvider).unpaidRaw();

  @override
  Json forPhone(Json json) => {
    'data': asJsonList(json['data']).map(Invoice.forPhone).toList(),
    'meta': {'totals': asJson(json['meta'])['totals']},
  };
}

final unpaidLoaderProvider = AsyncNotifierProvider.autoDispose<UnpaidLoader, Owned<Json?>>(UnpaidLoader.new);

/// What clients owe: loading, failed, null when the API has no data for it, or the figures.
final unpaidInvoicesProvider = Provider.autoDispose<AsyncValue<InvoiceFeed?>>(
  (ref) => onlyOf(ref.watch(unpaidLoaderProvider), ref.watch(workOwnerProvider)).whenData(
    (json) => json == null
        ? null
        : WorkFeed(items: asJsonList(json['data']).map(Invoice.fromJson).toList(), meta: asJson(json['meta'])),
  ),
);
