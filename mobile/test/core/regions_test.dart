import 'package:flutter_test/flutter_test.dart';
import 'package:malyaty/app/app_strings.dart';
import 'package:malyaty/app/workspace/choice_screen.dart';
import 'package:malyaty/core/api/api_failure.dart';
import 'package:malyaty/core/reference/device_region.dart';
import 'package:malyaty/core/reference/regions.dart';
import 'package:flutter/widgets.dart';

import '../support/api_codes.dart';

void main() {
  Set<String> codes(String list) => list.split(RegExp(r'\s+')).where((code) => code.isNotEmpty).toSet();
  final timezones = codes(acceptedTimezones);

  test('every country, currency and timezone offered is one the API accepts', () {
    expect(regions.length, greaterThan(200));
    expect(regions.keys.toSet().difference(codes(acceptedCountries)), isEmpty);
    expect({for (final region in regions.values) region.currency}.difference(codes(acceptedCurrencies)), isEmpty);
    expect(knownTimezones.difference(timezones), isEmpty);
    expect(timezoneAliases.values.toSet().difference(timezones), isEmpty);
    expect(timezoneAliases.keys.toSet().intersection(timezones), isEmpty, reason: 'an accepted name is sent as it is');
    expect(regions.keys, containsAll(nearbyCountries));
  });

  test('the pickers offer nothing else, each thing once and by name', () {
    for (final language in ['ar', 'en']) {
      final strings = AppStrings(Locale(language));
      final countries = countryChoices(strings, 'EG');
      final currencies = currencyChoices(strings, 'EGP');
      final zones = timezoneChoices(strings, country: 'SA', current: 'Africa/Cairo');
      expect(countries.map((c) => c.value).toSet().difference(codes(acceptedCountries)), isEmpty);
      expect(currencies.map((c) => c.value).toSet().difference(codes(acceptedCurrencies)), isEmpty);
      expect(zones.map((c) => c.value).toSet().difference(timezones), isEmpty);
      for (final choices in [countries, currencies, zones]) {
        expect(choices.map((c) => c.value).toSet(), hasLength(choices.length));
      }
      expect(countries.first.value, 'EG');
      expect(currencies.first.value, 'EGP');
      expect(zones.first.value, 'Asia/Riyadh', reason: 'the timezone of the country comes first');
      expect(countries.where((c) => c.label == c.value), isEmpty, reason: 'every country has a name');
      expect(currencies.where((c) => c.label == c.value), isEmpty, reason: 'every currency has a name');
    }
    // What the workspace has now stays a choice, whatever it is.
    expect(countryChoices(const AppStrings(Locale('en')), 'QQ').map((c) => c.value), contains('QQ'));
  });

  test('searching in Arabic does not ask for the right alef', () {
    expect(searchable('الإمارات'), searchable('الامارات'));
    expect(searchable('سوريّة'), searchable('سوريه'));
  });

  group('where the phone is', () {
    test('comes from the timezone before the language settings', () {
      final region = DeviceRegion.of(timezoneName: 'Asia/Riyadh', localeCountry: 'US');
      expect((region.country, region.currency, region.timezone), ('SA', 'SAR', 'Asia/Riyadh'));
    });

    test('old names become the ones the API accepts', () {
      expect(apiTimezone('Asia/Calcutta'), 'Asia/Kolkata');
      expect(apiTimezone('Europe/Kiev'), 'Europe/Kyiv');
      expect(apiTimezone('Egypt'), 'Africa/Cairo');
      expect(DeviceRegion.of(timezoneName: 'Asia/Calcutta').currency, 'INR');
    });

    test('without a usable timezone the country of the language settings is taken', () {
      for (final name in [null, 'GMT+02:00', '']) {
        final region = DeviceRegion.of(timezoneName: name, localeCountry: 'MA');
        expect((region.country, region.currency, region.timezone), ('MA', 'MAD', 'Africa/Casablanca'), reason: name);
      }
      final nowhere = DeviceRegion.of(timezoneName: 'GMT+02:00');
      expect((nowhere.country, nowhere.currency, nowhere.timezone), (null, null, null));
    });
  });

  group('a timezone the API does not know', () {
    const refused = ValidationFailure(
      fields: {
        'timezone': ['Unknown.'],
      },
    );

    test('is left out once', () async {
      final sent = <String?>[];
      final answer = await withGuessedTimezone<String>('Mars/Base', (timezone) async {
        sent.add(timezone);
        return timezone == null ? 'done' : throw refused;
      });
      expect(answer, 'done');
      expect(sent, ['Mars/Base', null]);
    });

    test('and nothing else is tried again', () async {
      var calls = 0;
      Future<void> send(ApiFailure failure) => withGuessedTimezone<void>('Africa/Cairo', (_) async {
        calls++;
        throw failure;
      });
      await expectLater(send(const NetworkFailure()), throwsA(isA<NetworkFailure>()));
      await expectLater(send(refused), throwsA(isA<ValidationFailure>()));
      expect(calls, 3, reason: 'one for the lost connection, two for the refused name');
    });
  });
}
