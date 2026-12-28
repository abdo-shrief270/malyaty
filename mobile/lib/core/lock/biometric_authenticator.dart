import 'package:local_auth/local_auth.dart';
import 'package:local_auth_android/local_auth_android.dart';
import 'package:local_auth_darwin/local_auth_darwin.dart';

/// The texts of the system's biometric dialog, in the app's language.
class BiometricPrompt {
  const BiometricPrompt({required this.reason, required this.title, required this.cancel});

  final String reason;
  final String title;

  /// The button that leaves the dialog to enter the PIN instead.
  final String cancel;
}

/// Fingerprint or face recognition, behind an interface so the lock is testable without a device.
abstract interface class BiometricAuthenticator {
  /// True when the phone has biometric hardware and at least one fingerprint or face is enrolled.
  Future<bool> isAvailable();

  /// Shows the system dialog. True only when the person was recognised; false when they cancelled, failed, or the
  /// system refused. It never throws.
  Future<bool> authenticate(BiometricPrompt prompt);
}

/// `local_auth`: the fingerprint or face dialog of Android and Touch ID / Face ID on iOS.
class PlatformBiometricAuthenticator implements BiometricAuthenticator {
  PlatformBiometricAuthenticator([LocalAuthentication? auth]) : _auth = auth ?? LocalAuthentication();

  final LocalAuthentication _auth;

  @override
  Future<bool> isAvailable() async {
    try {
      if (!await _auth.canCheckBiometrics) return false;
      return (await _auth.getAvailableBiometrics()).isNotEmpty;
    } on Exception {
      return false;
    }
  }

  @override
  Future<bool> authenticate(BiometricPrompt prompt) async {
    try {
      return await _auth.authenticate(
        localizedReason: prompt.reason,
        // Biometrics only: the fallback is the app's own PIN, not the phone's passcode.
        biometricOnly: true,
        authMessages: [
          AndroidAuthMessages(signInTitle: prompt.title, cancelButton: prompt.cancel),
          IOSAuthMessages(localizedFallbackTitle: prompt.cancel),
        ],
      );
    } on Exception {
      // Cancelled, locked out, no hardware, nothing enrolled: in every case the PIN is the way in.
      return false;
    }
  }
}

/// A phone, or a test, without biometrics.
class NoBiometricAuthenticator implements BiometricAuthenticator {
  const NoBiometricAuthenticator();

  @override
  Future<bool> isAvailable() async => false;

  @override
  Future<bool> authenticate(BiometricPrompt prompt) async => false;
}
