import '../app_strings.dart';

/// The name of a module for people. The API sends module keys only, so the words live in the app's strings
/// (`modules.<key>.name`). A key the app has no words for yet is shown as the key, tidied up: the module still
/// appears, because what exists is the API's decision, not the app's.
String moduleName(AppStrings strings, String key) => strings.maybe('modules.$key.name') ?? _tidy(key);

/// One sentence about the module, or null when the app has none for it.
String? moduleDescription(AppStrings strings, String key) => strings.maybe('modules.$key.description');

/// A permission's action as a word: "view", "create"...
String actionName(AppStrings strings, String action) => strings.maybe('permission.action.$action') ?? _tidy(action);

/// A permission key (`<module>.<action>`) as words: "Members and roles: manage".
String permissionName(AppStrings strings, String key) {
  final dot = key.lastIndexOf('.');
  if (dot <= 0) return key;
  return strings.t('permission.label', {
    'module': moduleName(strings, key.substring(0, dot)),
    'action': actionName(strings, key.substring(dot + 1)),
  });
}

/// What an entry of the activity log says was done (`member.invited`). An action the app has no words for yet is shown
/// as it is, tidied up.
String activityName(AppStrings strings, String action) =>
    strings.maybe('activity.action.$action') ?? _tidy(action.replaceAll('.', ' '));

String _tidy(String key) {
  final words = key.replaceAll('_', ' ').trim();
  return words.isEmpty ? key : '${words[0].toUpperCase()}${words.substring(1)}';
}
