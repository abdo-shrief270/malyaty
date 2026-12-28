import 'dart:convert';
import 'dart:math';
import 'dart:typed_data';

import 'package:crypto/crypto.dart';

/// A PIN as it is stored: never the digits, only a salted, stretched hash.
class PinHash {
  const PinHash({required this.salt, required this.hash, required this.iterations});

  factory PinHash.fromJson(Map<String, dynamic> json) => PinHash(
    salt: json['salt'] is String ? json['salt'] as String : '',
    hash: json['hash'] is String ? json['hash'] as String : '',
    iterations: json['iterations'] is int ? json['iterations'] as int : 1,
  );

  /// Base64 of 16 random bytes, new for every PIN.
  final String salt;

  /// Base64 of PBKDF2-HMAC-SHA256(pin, salt, iterations), 32 bytes.
  final String hash;
  final int iterations;

  Map<String, dynamic> toJson() => {'salt': salt, 'hash': hash, 'iterations': iterations};
}

/// Hashes and checks the app-lock PIN with PBKDF2-HMAC-SHA256.
///
/// A four-digit PIN has ten thousand values, so no hash makes it hard to guess for someone who can read the stored
/// hash; what protects it is where it is kept (the platform's secure storage) and the limit on wrong attempts. The
/// salt and the stretching keep the digits themselves out of storage and make equal PINs look different.
class PinHasher {
  PinHasher({this.iterations = 20000, Random? random}) : _random = random ?? Random.secure();

  final int iterations;
  final Random _random;

  PinHash hash(String pin) {
    final salt = Uint8List.fromList(List<int>.generate(16, (_) => _random.nextInt(256)));
    return PinHash(
      salt: base64Encode(salt),
      hash: base64Encode(_derive(pin, salt, iterations)),
      iterations: iterations,
    );
  }

  bool verify(String pin, PinHash stored) {
    final List<int> expected;
    final List<int> salt;
    try {
      expected = base64Decode(stored.hash);
      salt = base64Decode(stored.salt);
    } on FormatException {
      return false;
    }
    final actual = _derive(pin, salt, stored.iterations);
    if (actual.length != expected.length) return false;
    // Compares every byte whatever the result, so the time taken says nothing about where the first difference is.
    var difference = 0;
    for (var i = 0; i < actual.length; i++) {
      difference |= actual[i] ^ expected[i];
    }
    return difference == 0;
  }

  /// PBKDF2 with one block: the derived key is as long as the hash (RFC 8018 §5.2).
  static List<int> _derive(String pin, List<int> salt, int iterations) {
    final hmac = Hmac(sha256, utf8.encode(pin));
    var block = hmac.convert([...salt, 0, 0, 0, 1]).bytes;
    final result = Uint8List.fromList(block);
    for (var i = 1; i < iterations; i++) {
      block = hmac.convert(block).bytes;
      for (var j = 0; j < result.length; j++) {
        result[j] ^= block[j];
      }
    }
    return result;
  }
}
