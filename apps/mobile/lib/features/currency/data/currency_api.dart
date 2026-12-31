import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../core/api/api_client.dart';
import '../../../core/api/json.dart';
import '../../../core/session/session_providers.dart';
import '../domain/currency.dart';
import '../domain/rate.dart';

/// The routes of packages/contracts/openapi/currency.yaml.
class CurrencyApi {
  const CurrencyApi(this._api);

  final ApiClient _api;

  /// The same for everybody: no workspace is sent. As the API sent it, for the display cache.
  Future<Json> currenciesRaw() => _api.get('/currencies', workspace: false);

  static List<Currency> parseCurrencies(Json json) => asJsonList(json['data']).map(Currency.fromJson).toList();

  /// [on] is a day up to today, null for today in the workspace.
  Future<Json> ratesRaw(String? on) => _api.get('/exchange-rates', query: {'on': on});

  /// [rate] is a plain decimal string: this much [quote] for one [base]. One of the two is the base currency of the
  /// workspace.
  Future<CurrencyRate?> override({
    required String on,
    required String base,
    required String quote,
    required String rate,
  }) async => CurrencyRate.fromJson(
    asJson(
      (await _api.put(
        '/exchange-rates/override',
        body: {'on': on, 'base': base, 'quote': quote, 'rate': rate},
      ))['data'],
    ),
  );

  Future<void> removeOverride({required String on, required String base, required String quote}) {
    final query = Uri(queryParameters: {'on': on, 'base': base, 'quote': quote}).query;
    return _api.delete('/exchange-rates/override?$query');
  }
}

final currencyApiProvider = Provider<CurrencyApi>((ref) => CurrencyApi(ref.watch(apiClientProvider)));
