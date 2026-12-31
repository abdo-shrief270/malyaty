import '../api/api_client.dart';
import '../api/json.dart';
import '../text/digits.dart';
import 'user.dart';

/// The auth routes of packages/contracts/openapi/auth.yaml that a mobile app uses. None of them takes a workspace header.
class AuthApi {
  const AuthApi(this._api);

  final ApiClient _api;

  /// `POST /auth/token`: signs in on this device. With two-factor authentication on, the answer holds a challenge
  /// instead of a token.
  Future<AuthResult> issueToken({
    required String email,
    required String password,
    required String deviceName,
    required String platform,
  }) async {
    final json = await _api.post(
      '/auth/token',
      body: {'email': email, 'password': password, 'device_name': deviceName, 'platform': platform},
      workspace: false,
      authenticated: false,
    );
    return AuthResult.fromJson(asJson(json['data']));
  }

  /// `POST /auth/register` with `device_name` and `platform`, so the answer holds the device token.
  Future<AuthResult> register({
    required String name,
    required String email,
    required String password,
    required String locale,
    String? timezone,
    String? displayCurrency,
    required String deviceName,
    required String platform,
  }) async {
    final json = await _api.post(
      '/auth/register',
      body: {
        'name': name,
        'email': email,
        'password': password,
        'locale': locale,
        'timezone': ?timezone,
        'display_currency': ?displayCurrency,
        'device_name': deviceName,
        'platform': platform,
      },
      workspace: false,
      authenticated: false,
    );
    return AuthResult.fromJson(asJson(json['data']));
  }

  /// `POST /auth/2fa/challenge`. With [challenge]: finishes a sign-in. Without it, signed in: proves the second
  /// factor again, which opens sensitive actions for 15 minutes.
  Future<AuthResult> answerChallenge({String? challenge, String? code, String? recoveryCode}) async {
    final json = await _api.post(
      '/auth/2fa/challenge',
      body: {'challenge': ?challenge, ..._secondFactor(code, recoveryCode)},
      workspace: false,
      authenticated: challenge == null,
    );
    return AuthResult.fromJson(asJson(json['data']));
  }

  /// Revokes [token]. It is passed in because the phone has already forgotten it by the time this is sent.
  Future<void> logout(String token) => _api.post('/auth/logout', workspace: false, token: token);

  /// Answers the same whether or not the address has an account. The reset itself happens on the web link.
  Future<void> forgotPassword(String email) =>
      _api.post('/auth/password/forgot', body: {'email': email}, workspace: false, authenticated: false);

  Future<void> resendVerification() => _api.post('/auth/email/resend', workspace: false);

  Future<User> me() async => User.fromJson(asJson((await _api.get('/me', workspace: false))['data']));

  /// `PATCH /me`. A new [password] needs [currentPassword] and signs every other session and device out.
  Future<User> updateMe({String? name, String? locale, String? password, String? currentPassword}) async {
    final json = await _api.patch(
      '/me',
      body: {'name': ?name, 'locale': ?locale, 'password': ?password, 'current_password': ?currentPassword},
      workspace: false,
    );
    return User.fromJson(asJson(json['data']));
  }

  Future<TwoFactorSetup> enableTwoFactor() async =>
      TwoFactorSetup.fromJson(asJson((await _api.post('/auth/2fa/enable', workspace: false))['data']));

  /// Two-factor authentication is on from here. The recovery codes are shown once.
  Future<List<String>> confirmTwoFactor(String code) async {
    final json = await _api.post('/auth/2fa/confirm', body: _secondFactor(code, null), workspace: false);
    return asStringList(asJson(json['data'])['recovery_codes']);
  }

  Future<void> disableTwoFactor({String? code, String? recoveryCode}) =>
      _api.post('/auth/2fa/disable', body: _secondFactor(code, recoveryCode), workspace: false);

  /// The codes with Western digits and without spaces, however they were typed or pasted.
  static Json _secondFactor(String? code, String? recoveryCode) => {
    if (code != null) 'code': normaliseCode(code),
    if (recoveryCode != null) 'recovery_code': normaliseCode(recoveryCode),
  };

  Future<List<Device>> devices() async =>
      asJsonList((await _api.get('/me/devices', workspace: false))['data']).map(Device.fromJson).toList();

  Future<void> revokeDevice(String id) => _api.delete('/me/devices/$id', workspace: false);
}
