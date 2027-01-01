import '../../../core/api/json.dart';
import '../../../core/money/money.dart';

/// `attention`: something is late or could not be recorded. `positive`: money came.
enum NotificationTone { neutral, positive, attention }

/// What a notification opens.
class NotificationTarget {
  const NotificationTarget({required this.kind, required this.id});

  final String kind;
  final String id;
}

/// One notification, in the language it was asked for. The API writes its text for the member who reads it.
class AppNotification {
  const AppNotification({
    required this.id,
    required this.title,
    required this.createdAt,
    this.icon = '',
    this.tone = NotificationTone.neutral,
    this.body,
    this.amount,
    this.target,
    this.isAvailable = true,
    this.isRead = false,
  });

  factory AppNotification.fromJson(Json json) {
    final isAvailable = asBool(json['is_available'], true);
    final target = asJson(json['target']);
    final (kind, targetId) = (asString(target['kind']), asString(target['id']));
    final body = asString(json['body']);
    return AppNotification(
      id: asString(json['id']),
      icon: asString(json['icon']),
      tone: NotificationTone.values.asNameMap()[json['tone']] ?? NotificationTone.neutral,
      title: asString(json['title']),
      body: body.isEmpty ? null : body,
      // What the member may not see any more has neither, whatever an old answer says.
      amount: isAvailable && json['amount'] is Json ? Money.fromJson(asJson(json['amount'])) : null,
      target: isAvailable && kind.isNotEmpty && targetId.isNotEmpty
          ? NotificationTarget(kind: kind, id: targetId)
          : null,
      isAvailable: isAvailable,
      createdAt: asDateTime(json['created_at'])?.toUtc() ?? DateTime.utc(1970),
      isRead: json['read_at'] != null,
    );
  }

  final String id;

  /// A name of the icon set.
  final String icon;
  final NotificationTone tone;
  final String title;
  final String? body;
  final Money? amount;
  final NotificationTarget? target;

  /// False when the member may not see what it is about any more, or it is gone. The title says so.
  final bool isAvailable;
  final DateTime createdAt;
  final bool isRead;

  AppNotification asRead() => isRead
      ? this
      : AppNotification(
          id: id,
          icon: icon,
          tone: tone,
          title: title,
          body: body,
          amount: amount,
          target: target,
          isAvailable: isAvailable,
          createdAt: createdAt,
          isRead: true,
        );
}
