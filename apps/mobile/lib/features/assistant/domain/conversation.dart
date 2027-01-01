import '../../../core/api/json.dart';
import '../../../core/money/money.dart';

// The shapes of packages/contracts/openapi/assistant.yaml.

Money? _money(Object? json) => json is Map<String, dynamic> ? Money.fromJson(json) : null;

/// One chat with Claude. In a list of chats [messages] is empty.
class Conversation {
  const Conversation({required this.id, required this.title, required this.lastMessageAt, this.messages = const []});

  factory Conversation.fromJson(Json json) => Conversation(
    id: asString(json['id']),
    title: asString(json['title']),
    lastMessageAt: asDateTime(json['last_message_at']),
    messages: asJsonList(json['messages']).map(ChatMessage.fromJson).toList(),
  );

  final String id;
  final String title;
  final DateTime? lastMessageAt;

  /// The oldest first.
  final List<ChatMessage> messages;

  ChatMessage? get last => messages.lastOrNull;

  /// The answer is on its way.
  bool get isThinking => last?.status == MessageStatus.thinking;

  /// A card waits for the member.
  bool get hasOpenCard => messages.any((message) => message.actions.any((action) => action.isOpen));

  /// This chat with [changed] in the place of the card of the same id.
  Conversation withAction(AssistantAction changed) => Conversation(
    id: id,
    title: title,
    lastMessageAt: lastMessageAt,
    messages: [
      for (final message in messages)
        message.actions.any((action) => action.id == changed.id) ? message.withAction(changed) : message,
    ],
  );
}

enum MessageStatus { thinking, done, failed }

/// Why no answer came.
enum AnswerProblem {
  unavailable('unavailable'),

  /// Claude was stopped for everybody before it could answer.
  paused('paused'),
  refused('refused'),
  tooLong('too_long');

  const AnswerProblem(this.api);

  final String api;

  /// Null without a failure. One this app does not know yet counts as [unavailable].
  static AnswerProblem? parse(Object? value) =>
      value == null ? null : values.where((each) => each.api == value).firstOrNull ?? unavailable;
}

class ChatMessage {
  const ChatMessage({
    required this.id,
    required this.isMine,
    this.content = '',
    this.hasPhoto = false,
    this.figure,
    this.suggestions = const [],
    this.status = MessageStatus.done,
    this.problem,
    this.actions = const [],
  });

  factory ChatMessage.fromJson(Json json) => ChatMessage(
    id: asString(json['id']),
    isMine: json['role'] == 'user',
    content: asString(json['content']),
    hasPhoto: asBool(json['has_photo']),
    figure: json['figure'] == null ? null : ChatFigure.fromJson(asJson(json['figure'])),
    suggestions: asStringList(json['suggestions']),
    status: MessageStatus.values.asNameMap()[json['status']] ?? MessageStatus.done,
    problem: AnswerProblem.parse(json['error']),
    actions: asJsonList(json['actions']).map(AssistantAction.fromJson).toList(),
  );

  final String id;

  /// Written by the member. Else by Claude.
  final bool isMine;

  /// Plain text, never markup. Empty while Claude is thinking, when it failed, and for a photo without words.
  final String content;
  final bool hasPhoto;
  final ChatFigure? figure;

  /// What the member may want to say next.
  final List<String> suggestions;
  final MessageStatus status;
  final AnswerProblem? problem;
  final List<AssistantAction> actions;

  ChatMessage withAction(AssistantAction changed) => ChatMessage(
    id: id,
    isMine: isMine,
    content: content,
    hasPhoto: hasPhoto,
    figure: figure,
    suggestions: suggestions,
    status: status,
    problem: problem,
    actions: [for (final action in actions) action.id == changed.id ? changed : action],
  );
}

/// The number that answers a question, with what it is made of.
class ChatFigure {
  const ChatFigure({required this.title, this.amount, this.rows = const []});

  factory ChatFigure.fromJson(Json json) => ChatFigure(
    title: asString(json['title']),
    amount: _money(json['amount']),
    rows: [
      for (final row in asJsonList(json['rows']))
        (
          label: asString(row['label']),
          detail: asStringOrNull(row['detail']),
          amount: Money.fromJson(asJson(row['amount'])),
        ),
    ],
  );

  final String title;
  final Money? amount;
  final List<({String label, String? detail, Money amount})> rows;
}

enum ActionStatus { proposed, done, dismissed, failed }

/// Something Claude prepared. Nothing of it happens before the member approves its card.
class AssistantAction {
  const AssistantAction({
    required this.id,
    required this.status,
    required this.revision,
    this.error,
    required this.card,
  });

  factory AssistantAction.fromJson(Json json) => AssistantAction(
    id: asString(json['id']),
    // One this app does not know is over: only what is surely proposed gets a button.
    status: ActionStatus.values.asNameMap()[json['status']] ?? ActionStatus.failed,
    revision: asInt(json['revision']),
    error: asStringOrNull(json['error']),
    card: ActionCard.fromJson(asJson(json['card'])),
  );

  final String id;
  final ActionStatus status;

  /// Which card this is: it goes up when the card says something else, and goes back with the approval.
  final int revision;

  /// Why it could not be done.
  final String? error;
  final ActionCard card;

  bool get isOpen => status == ActionStatus.proposed;
}

/// What a card says: the words and amounts of our API when the change was tried, not of Claude.
class ActionCard {
  const ActionCard({
    required this.title,
    this.icon = '',
    this.summary,
    this.amount,
    this.isIncoming = false,
    this.isDanger = false,
    required this.button,
    required this.done,
    this.note,
    this.rows = const [],
    this.link,
  });

  factory ActionCard.fromJson(Json json) => ActionCard(
    title: asString(json['title']),
    icon: asString(json['icon']),
    summary: asStringOrNull(json['summary']),
    amount: _money(json['amount']),
    isIncoming: json['sign'] == 1,
    isDanger: asBool(json['is_danger']),
    button: asString(json['button']),
    done: asString(json['done']),
    note: asStringOrNull(json['note']),
    rows: asJsonList(json['rows']).map(CardRow.fromJson).toList(),
    link: json['link'] == null
        ? null
        : (type: asString(asJson(json['link'])['type']), id: asString(asJson(json['link'])['id'])),
  );

  final String title;

  /// A Lucide name.
  final String icon;

  /// What it is about, for the one line that stays when it is over.
  final String? summary;
  final Money? amount;
  final bool isIncoming;

  /// It takes something away.
  final bool isDanger;

  /// On the button that approves it, such as "Save" or "Send".
  final String button;

  /// Of the one line that stays, such as "Saved" or "Sent".
  final String done;
  final String? note;
  final List<CardRow> rows;

  /// What was made or changed.
  final RecordLink? link;

  String get name => summary ?? title;

  /// Keys of the features it switches on or off. Such a card has no summary: only the app knows what they are called.
  List<String> get featureKeys => [
    for (final row in rows)
      if (row.type == 'feature' && row.value != null) '${row.value}',
  ];

  bool get hasMoney => amount != null || rows.any((row) => row.type == 'money');
}

/// A record in another feature: its [type] is `transaction`, `account` and so on.
typedef RecordLink = ({String type, String id});

class CardRow {
  const CardRow({required this.label, required this.type, this.value, this.was});

  factory CardRow.fromJson(Json json) =>
      CardRow(label: asString(json['label']), type: asString(json['type']), value: json['value'], was: json['was']);

  final String label;

  /// How to show [value] and [was]: `text`, `money`, `date` or `feature`.
  final String type;

  /// Null when something is emptied.
  final Object? value;

  /// What it is until then. Null when there is nothing to compare.
  final Object? was;
}

/// Something Claude wrote: an answer in a chat, or about a month ("2026-12").
typedef Reported = ({String? messageId, String? month});

/// Why somebody reports it. The names are those of the contract.
enum ReportReason { offensive, wrong, other }
