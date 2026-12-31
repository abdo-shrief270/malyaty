import 'dart:convert';
import 'dart:typed_data';

import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:malyaty/core/api/api_client.dart';
import 'package:malyaty/core/api/api_failure.dart';
import 'package:malyaty/core/api/idempotency_key.dart';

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

  group('an idempotency key', () {
    String key(int index) => api.requests[index].headers['Idempotency-Key']!;

    test('is the same for every attempt at one thing, and new after it succeeded', () async {
      final once = IdempotencyKey();
      final body = {'amount': 1000, 'currency': 'EGP'};
      Future<Object?> save([Map<String, Object?>? other]) => client()
          .post('/transactions', body: {...body, ...?other}, idempotency: once)
          .then<Object?>((_) => null, onError: (Object e) => e);

      api.offline = true;
      expect(await save(), isA<NetworkFailure>(), reason: 'nobody knows whether it was recorded');
      api
        ..offline = false
        ..fails('POST /transactions', 409, 'idempotency_in_progress');
      expect(await save(), isA<ConflictFailure>());
      api.json('POST /transactions', {'data': <String, Object>{}}, status: 201);
      expect(await save(), isNull);
      expect(await save(), isNull);

      expect(key(0), matches(RegExp(r'^[0-9a-f]{32}$')));
      expect([key(1), key(2)], [key(0), key(0)]);
      expect(key(3), isNot(key(0)), reason: 'the same expense a second time on purpose');
    });

    test('is a new one for a corrected body or another route', () async {
      final once = IdempotencyKey();
      api
        ..fails('POST /transactions', 422, 'validation_failed')
        ..fails('POST /transfers', 422, 'validation_failed');
      for (final (path, amount) in [('/transactions', 1), ('/transactions', 2), ('/transfers', 2)]) {
        await expectLater(
          client().post(path, body: {'amount': amount}, idempotency: once),
          throwsA(isA<ValidationFailure>()),
        );
      }
      expect({key(0), key(1), key(2)}, hasLength(3));
    });

    test('is not sent when none is given', () async {
      api.json('POST /roles', {'data': <String, Object>{}});
      await client().post('/roles', body: {});
      expect(api.requests.single.headers, isNot(contains('Idempotency-Key')));
    });
  });

  group('uploading', () {
    final picture = UploadFile.bytes(Uint8List.fromList(utf8.encode('PICTURE')), name: 'receipt.jpg');

    test('sends the files and fields as a form, with the headers of any other call', () async {
      api.json('POST /attachments', {
        'data': {'id': '01ATT'},
      }, status: 201);
      final once = IdempotencyKey();
      final answer = await client().upload(
        '/attachments',
        files: [picture],
        fields: {'owner_type': 'transaction'},
        idempotency: once,
      );

      expect((answer['data'] as Map)['id'], '01ATT');
      final request = api.requests.single;
      expect(request.headers['content-type'], startsWith('multipart/form-data; boundary='));
      expect(request.headers['Authorization'], 'Bearer secret');
      expect(request.headers['X-Workspace-Id'], '01WS');
      expect(request.headers, contains('Idempotency-Key'));
      final body = utf8.decode(request.bodyBytes);
      expect(body, allOf(contains('name="file"; filename="receipt.jpg"'), contains('PICTURE')));
      expect(body, allOf(contains('name="owner_type"'), contains('transaction')));
    });

    test('can be tried again with the same file and key, and fails like any other call', () async {
      final once = IdempotencyKey();
      api.offline = true;
      Future<void> send() => client().upload('/attachments', files: [picture], idempotency: once);
      await expectLater(send(), throwsA(isA<NetworkFailure>()));
      api
        ..offline = false
        ..fails('POST /attachments', 429, 'quota_exceeded', details: {'metric': 'storage_bytes'});
      await expectLater(send(), throwsA(isA<QuotaExceededFailure>()));
      expect(api.requests[1].headers['Idempotency-Key'], api.requests[0].headers['Idempotency-Key']);
      expect(utf8.decode(api.requests[1].bodyBytes), contains('PICTURE'));
    });

    test('can take the place of a file that is there', () async {
      api.json('PUT /invoice-settings/logo', {'data': <String, dynamic>{}});
      await client().upload('/invoice-settings/logo', files: [picture], method: 'PUT');
      expect(api.requests.single.method, 'PUT');
      expect(utf8.decode(api.requests.single.bodyBytes), contains('PICTURE'));
    });

    test('a file that is gone is said so, before anything is sent', () async {
      const gone = UploadFile.path('/no/such/file.jpg', name: 'file.jpg');
      await expectLater(client().upload('/attachments', files: [gone]), throwsA(isA<FileFailure>()));
      await expectLater(gone.read(), throwsA(isA<FileFailure>()));
      expect(utf8.decode(await picture.read()), 'PICTURE');
      expect(api.requests, isEmpty);
    });
  });

  group('downloading', () {
    test('returns the bytes with their type and name', () async {
      final pdf = [0x25, 0x50, 0x44, 0x46, 0xFF, 0x00];
      api.on(
        'GET /invoices/1/pdf',
        (_) => http.Response.bytes(
          pdf,
          200,
          headers: {
            'content-type': 'application/pdf; charset=binary',
            'content-disposition':
                "attachment; filename=\"invoice.pdf\"; filename*=UTF-8''%D9%81%D8%A7%D8%AA%D9%88%D8%B1%D8%A9.pdf",
          },
        ),
      );
      final file = await client().download('/invoices/1/pdf', query: {'lang': 'ar'});
      expect(file.bytes, pdf);
      expect(file.contentType, 'application/pdf');
      expect(file.name, 'فاتورة.pdf');
      expect(api.requests.single.url.query, 'lang=ar');
      expect(api.requests.single.headers['X-Workspace-Id'], '01WS');
    });

    test('a name never leads out of its folder', () async {
      for (final (header, name) in [
        ('attachment; filename="../../etc/passwd"', 'passwd'),
        (r'attachment; filename="..\..\a.pdf"', 'a.pdf'),
        ("attachment; filename*=UTF-8''..%2F..%2Fb.pdf", 'b.pdf'),
        ("attachment; filename*=UTF-8''%zz; filename=c.pdf", 'c.pdf'),
        ('attachment; filename=".."', null),
        ('inline', null),
      ]) {
        api.on('GET /f', (_) => http.Response('x', 200, headers: {'content-disposition': header}));
        expect((await client().download('/f')).name, name, reason: header);
      }
    });

    test('fails like any other call, and does not take a sign-in page for a file', () async {
      api.fails('GET /f', 403, 'module_disabled');
      await expectLater(client().download('/f'), throwsA(isA<ForbiddenFailure>()));
      expect(moduleDisabled, 1);
      api.on('GET /f', (_) => http.Response('<html></html>', 200, headers: {'content-type': 'text/html'}));
      await expectLater(client().download('/f'), throwsA(isA<ServerFailure>()));
    });
  });
}
