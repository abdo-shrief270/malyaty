import '../api/api_failure.dart';
import 'regions.dart';

/// Where the phone is, as far as it says: what the forms start with and what registering sends. Null where the phone
/// does not say.
class DeviceRegion {
  const DeviceRegion({this.country, this.currency, this.timezone});

  /// The country comes from the timezone first: many phones in the region are set to "English (United States)", while
  /// their timezone is right. [localeCountry] is asked only when the timezone belongs to no country.
  factory DeviceRegion.of({String? timezoneName, String? localeCountry}) {
    final timezone = apiTimezone(timezoneName);
    final country = countryOfTimezone(timezone) ?? (regions.containsKey(localeCountry) ? localeCountry : null);
    return DeviceRegion(
      country: country,
      currency: regions[country]?.currency,
      timezone: timezone ?? regions[country]?.timezones.first,
    );
  }

  final String? country;
  final String? currency;
  final String? timezone;
}

/// Every timezone the app offers.
final Set<String> knownTimezones = {for (final region in regions.values) ...region.timezones, 'UTC'};

/// The name to send for a timezone as a phone writes it, or null when it is not a name at all (`GMT+02:00`). Old names
/// become the ones the API accepts. A name the app does not know yet is sent as it is: the API has the last word.
String? apiTimezone(String? name) {
  if (name == null) return null;
  final current = timezoneAliases[name] ?? name;
  if (knownTimezones.contains(current)) return current;
  return RegExp(r'^(?!Etc/)[A-Z][A-Za-z_-]*(/[A-Z][A-Za-z_-]*)+$').hasMatch(current) ? current : null;
}

String? countryOfTimezone(String? timezone) {
  if (timezone == null) return null;
  for (final entry in regions.entries) {
    if (entry.value.timezones.contains(timezone)) return entry.key;
  }
  return null;
}

/// Sends a request that carries a timezone the user did not choose. When the API does not know the name
/// (`fields.timezone`), the request is sent once more without it: nobody should be stopped by a name their phone made
/// up. Nothing was created by the first one.
Future<T> withGuessedTimezone<T>(String? timezone, Future<T> Function(String? timezone) send) async {
  try {
    return await send(timezone);
  } on ValidationFailure catch (failure) {
    if (timezone == null || failure.first('timezone') == null) rethrow;
    return send(null);
  }
}
