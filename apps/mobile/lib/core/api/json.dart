/// Small helpers for reading decoded JSON by hand (no code generation in this project). They never throw on a
/// missing or wrongly typed value: the API may add fields, and a client must not crash on what it does not know.
library;

typedef Json = Map<String, dynamic>;

Json asJson(Object? value) => value is Map<String, dynamic> ? value : const <String, dynamic>{};

List<Json> asJsonList(Object? value) => value is List ? value.whereType<Map<String, dynamic>>().toList() : const [];

List<String> asStringList(Object? value) => value is List ? value.whereType<String>().toList() : const [];

String asString(Object? value, [String fallback = '']) => value is String ? value : fallback;

String? asStringOrNull(Object? value) => value is String ? value : null;

bool asBool(Object? value, [bool fallback = false]) => value is bool ? value : fallback;

int asInt(Object? value, [int fallback = 0]) => value is int ? value : fallback;

int? asIntOrNull(Object? value) => value is int ? value : null;

DateTime? asDateTime(Object? value) => value is String ? DateTime.tryParse(value) : null;
