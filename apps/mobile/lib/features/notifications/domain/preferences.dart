import '../../../core/api/json.dart';

/// What the member can be told about, with where: on a device, by email. In the app there is always everything.
class NotificationGroup {
  const NotificationGroup({
    required this.key,
    required this.name,
    required this.description,
    required this.push,
    required this.email,
  });

  factory NotificationGroup.fromJson(Json json) => NotificationGroup(
    key: asString(json['key']),
    name: asString(json['name']),
    description: asString(json['description']),
    push: asBool(json['push']),
    email: asBool(json['email']),
  );

  final String key;
  final String name;
  final String description;
  final bool push;
  final bool email;
}

/// One thing the member can change in [NotificationPreferences].
sealed class PreferenceKey {
  const PreferenceKey();
}

class GroupPush extends PreferenceKey {
  const GroupPush(this.group);

  final String group;

  @override
  bool operator ==(Object other) => other is GroupPush && other.group == group;

  @override
  int get hashCode => Object.hash('push', group);
}

class GroupEmail extends PreferenceKey {
  const GroupEmail(this.group);

  final String group;

  @override
  bool operator ==(Object other) => other is GroupEmail && other.group == group;

  @override
  int get hashCode => Object.hash('email', group);
}

class DaysBefore extends PreferenceKey {
  const DaysBefore();
}

/// [name] is `weekly` or `monthly`.
class Digest extends PreferenceKey {
  const Digest(this.name);

  final String name;

  @override
  bool operator ==(Object other) => other is Digest && other.name == name;

  @override
  int get hashCode => Object.hash('digest', name);
}

/// What was changed: a bool, or an int for [DaysBefore].
typedef PreferenceEdits = Map<PreferenceKey, Object>;

class NotificationPreferences {
  const NotificationPreferences({
    required this.groups,
    required this.daysBefore,
    required this.from,
    required this.to,
    required this.weekly,
    required this.monthly,
    required this.isEmailVerified,
  });

  factory NotificationPreferences.fromJson(Json json) {
    final (hours, digests) = (asJson(json['hours']), asJson(json['digests']));
    return NotificationPreferences(
      groups: asJsonList(json['groups']).map(NotificationGroup.fromJson).toList(),
      daysBefore: asInt(json['days_before'], 1),
      from: asString(hours['from']),
      to: asString(hours['to']),
      weekly: asBool(digests['weekly']),
      monthly: asBool(digests['monthly']),
      isEmailVerified: asBool(asJson(json['email'])['is_verified']),
    );
  }

  /// How long before a day a reminder can come.
  static const daysToChoose = [1, 2, 3, 7];

  final List<NotificationGroup> groups;
  final int daysBefore;

  /// `09:00`: device and email are used between these hours of the workspace.
  final String from;
  final String to;
  final bool weekly;
  final bool monthly;

  /// Without it no email is sent.
  final bool isEmailVerified;

  /// With [edits] on top.
  NotificationPreferences withEdits(PreferenceEdits edits) => edits.isEmpty
      ? this
      : NotificationPreferences(
          groups: [
            for (final group in groups)
              NotificationGroup(
                key: group.key,
                name: group.name,
                description: group.description,
                push: edits[GroupPush(group.key)] as bool? ?? group.push,
                email: edits[GroupEmail(group.key)] as bool? ?? group.email,
              ),
          ],
          daysBefore: edits[const DaysBefore()] as int? ?? daysBefore,
          from: from,
          to: to,
          weekly: edits[const Digest('weekly')] as bool? ?? weekly,
          monthly: edits[const Digest('monthly')] as bool? ?? monthly,
          isEmailVerified: isEmailVerified,
        );
}

/// The body of `PUT /notification-preferences`: only what changes.
Json editsToJson(PreferenceEdits edits) {
  final groups = <String, Json>{};
  final digests = <String, Object>{};
  Json group(String key) => groups.putIfAbsent(key, () => {'key': key});
  int? days;
  edits.forEach((key, value) {
    switch (key) {
      case GroupPush(group: final name):
        group(name)['push'] = value;
      case GroupEmail(group: final name):
        group(name)['email'] = value;
      case Digest(:final name):
        digests[name] = value;
      case DaysBefore():
        days = value as int;
    }
  });
  return {
    if (groups.isNotEmpty) 'groups': [...groups.values],
    'days_before': ?days,
    if (digests.isNotEmpty) 'digests': digests,
  };
}
