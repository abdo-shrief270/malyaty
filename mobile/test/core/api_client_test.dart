import 'dart:convert';

import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:malyaty/core/api/api_client.dart';
import 'package:malyaty/core/api/api_failure.dart';

import '../support/fakes.dart';

void main() {
  late FakeApi api;
  late String? token;
  late String? workspaceId;
  late List<String> expired;
  late int moduleDisabled;

  ApiClient client({Duration timeout = const Duration(seconds: 20)}) => ApiClient(
    httpClient: api.client,
    baseUrl: 'https://api.example.com/',
    readToken: () => token,
    readLanguage: () => 'en',
    readWorkspaceId: () => workspaceId,
    onUnauthenticated: expired.add,
    onModuleDisabled: () => moduleDisabled++,
    appVersion: '1.0.0 (1)',
    timeout: timeout,
  );

  setUp(() {
    api = FakeApi();
    token = 'secret';
    workspaceId = '01WS';
    expired = [];
    moduleDisabled = 0;
  });

  test('a tenant call carries the token, the workspace and the language', () async {
    api.json('GET /accounts', {'data': <Object>[]});

    await client().get('/accounts', query: {'limit': '100', 'cursor': null});

    final request = api.requests.single;
    expect(request.url.toString(), 'https://api.example.com/api/v1/accounts?limit=100');
    expect(request.headers['Authorization'], 'Bearer secret');
    expect(request.headers['X-Workspace-Id'], '01WS');
    expect(request.headers['Accept-Language'], 'en');
    expect(request.headers['X-App-Version'], '1.0.0 (1)');
  });

  test('a user-level call has no workspace header, a guest call no token', () async {
    api
      ..json('GET /me', {'data': <String, Object>{}})
      ..json('POST /auth/token', {'data': <String, Object>{}});

    await client().get('/me', workspace: false);
    await client().post('/auth/token', body: {'email': 'a@b.c'}, workspace: false, authenticated: false);

    expect(api.requests[0].headers, isNot(contains('X-Workspace-Id')));
    expect(api.requests[0].headers, contains('Authorization'));
    expect(api.requests[1].headers, isNot(contains('Authorization')));
    expect(jsonDecode(api.requests[1].body), {'email': 'a@b.c'});
  });

  test('without a workspace a tenant call is refused before it is sent', () async {
    workspaceId = null;

    await expectLater(
      client().get('/accounts'),
      throwsA(isA<ForbiddenFailure>().having((f) => f.code, 'code', 'workspace_forbidden')),
    );
    expect(api.requests, isEmpty);
  });

  test('204 is an empty answer', () async {
    api.noContent('DELETE /members/1');
    expect(await client().delete('/members/1'), isEmpty);
  });

  test('a 200 that is not JSON is a failure, not an empty success', () async {
    api.on('GET /me', (_) => http.Response('<html>Sign in to the hotel Wi-Fi</html>', 200));
    await expectLater(client().get('/me', workspace: false), throwsA(isA<ServerFailure>()));
  });

  test('422 validation_failed gives the messages by field', () async {
    api.fails(
      'POST /roles',
      422,
      'validation_failed',
      details: {
        'fields': {
          'name': ['Too long.', 'Another.'],
        },
      },
    );

    final failure = await client().post('/roles', body: {}).then<Object>((_) => 'ok', onError: (Object e) => e);

    expect(failure, isA<ValidationFailure>());
    expect((failure as ValidationFailure).first('name'), 'Too long.');
    expect(failure.first('email'), isNull);
    expect(failure.message, 'A message.');
  });

  test('401 reports the token that stopped working', () async {
    api.fails('GET /me', 401, 'unauthenticated');
    await expectLater(client().get('/me', workspace: false), throwsA(isA<UnauthenticatedFailure>()));
    expect(expired, ['secret']);
  });

  test('401 to a guest call ends no session', () async {
    api.fails('POST /auth/token', 401, 'unauthenticated');
    await expectLater(
      client().post('/auth/token', workspace: false, authenticated: false),
      throwsA(isA<UnauthenticatedFailure>()),
    );
    expect(expired, isEmpty);
  });

  test('403 module_disabled is reported, another 403 is not', () async {
    api
      ..fails('GET /goals', 403, 'module_disabled')
      ..fails(
        'POST /roles',
        403,
        'cannot_grant_more',
        details: {
          'permissions': ['tenancy.delete'],
        },
      );

    await expectLater(client().get('/goals'), throwsA(isA<ForbiddenFailure>()));
    expect(moduleDisabled, 1);
    await expectLater(
      client().post('/roles'),
      throwsA(isA<ForbiddenFailure>().having((f) => f.missingPermissions, 'permissions', ['tenancy.delete'])),
    );
    expect(moduleDisabled, 1);
  });

  test('404, 409 and 422 with a code keep their code', () async {
    api
      ..fails('GET /invites/x', 404, 'not_found')
      ..fails(
        'PATCH /modules/scheduled',
        409,
        'module_required',
        details: {
          'dependants': ['forecast'],
        },
      )
      ..fails('POST /auth/token', 422, 'invalid_credentials');

    await expectLater(client().get('/invites/x', workspace: false), throwsA(isA<NotFoundFailure>()));
    await expectLater(
      client().patch('/modules/scheduled'),
      throwsA(isA<ConflictFailure>().having((f) => f.dependants, 'dependants', ['forecast'])),
    );
    await expectLater(
      client().post('/auth/token', workspace: false),
      throwsA(isA<UnprocessableFailure>().having((f) => f.code, 'code', 'invalid_credentials')),
    );
  });

  test('429 tells a rate limit from a used-up quota', () async {
    api
      ..fails('POST /a', 429, 'rate_limited', details: {'retry_after': 40})
      ..fails('POST /b', 429, 'quota_exceeded', details: {'metric': 'members', 'resets_on': '2027-01-01'});

    await expectLater(
      client().post('/a'),
      throwsA(isA<RateLimitedFailure>().having((f) => f.retryAfterSeconds, 'seconds', 40)),
    );
    await expectLater(
      client().post('/b'),
      throwsA(
        isA<QuotaExceededFailure>()
            .having((f) => f.metric, 'metric', 'members')
            .having((f) => f.resetsOn, 'resetsOn', '2027-01-01'),
      ),
    );
  });

  test('a 5xx with an HTML page is still a typed failure', () async {
    api.on('GET /accounts', (_) => http.Response('<h1>502</h1>', 502));
    await expectLater(client().get('/accounts'), throwsA(isA<ServerFailure>().having((f) => f.status, 'status', 502)));
  });

  test('no connection and no answer in time are a network failure, and nothing is sent twice', () async {
    api.offline = true;
    await expectLater(client().post('/accounts'), throwsA(isA<NetworkFailure>()));
    expect(api.requests, hasLength(1));

    api
      ..offline = false
      ..on('GET /slow', (_) => Future.delayed(const Duration(seconds: 1), () => http.Response('', 204)));
    await expectLater(client(timeout: const Duration(milliseconds: 10)).get('/slow'), throwsA(isA<NetworkFailure>()));
  });
}
