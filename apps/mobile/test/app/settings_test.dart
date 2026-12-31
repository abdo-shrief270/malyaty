import 'package:flutter_test/flutter_test.dart';
import 'package:malyaty/app/app.dart';
import 'package:malyaty/app/root_gate.dart';
import 'package:malyaty/app/settings/accept_invitation_screen.dart';
import 'package:material_ui/material_ui.dart';

import '../support/fakes.dart';
import '../support/fixtures.dart';
import '../support/harness.dart';

void main() {
  Future<Harness> open(
    WidgetTester tester,
    String row, {
    String language = 'ar',
    bool small = true,
    Map<String, dynamic>? user,
    void Function(FakeApi api)? prepare,
  }) async {
    final h = Harness(language: language, user: user);
    h.api
      ..json('GET /members', membersJson())
      ..json('GET /roles', rolesJson())
      ..json('GET /permissions', permissionsJson())
      ..json('GET /modules', modulesJson());
    prepare?.call(h.api);
    await h.pump(tester, small: small);
    await tester.tap(find.byKey(const ValueKey('nav-\u0000more')));
    await tester.pumpAndSettle();
    await tapVisible(tester, find.byKey(Key('more-$row')));
    return h;
  }

  void viewer(FakeApi api) => api.json('GET /me/capabilities', capabilitiesJson(permissions: memberPermissions));

  for (final language in ['ar', 'en']) {
    String t(String key, [Map<String, Object?> params = const {}]) => text(key, language: language, params: params);

    testWidgets('members: list, invite, and why a role cannot be given ($language)', (tester) async {
      final h = await open(tester, 'members', language: language);
      expect(find.text(t('members.you', {'name': 'Sara Adel'})), findsOneWidget);
      expect(
        find.text(
          t('members.status.invited_until', {
            'date': t('date.day', {'day': 29, 'month': t('date.month.12'), 'year': 2026}),
          }),
        ),
        findsOneWidget,
      );

      h.api.fails(
        'POST /members/invite',
        403,
        'cannot_grant_more',
        details: {
          'permissions': ['tenancy.manage'],
        },
      );
      await tapVisible(tester, find.byKey(const Key('members-invite')));
      expect(find.byKey(const ValueKey('invite-role-owner')), findsNothing);
      await type(tester, 'invite-email', 'omar@example.com');
      await tapVisible(tester, find.byKey(const ValueKey('invite-role-admin')));
      await tapVisible(tester, find.byKey(const Key('invite-submit')));
      expect(find.textContaining(t('permission.action.manage')), findsOneWidget, reason: 'named in words');

      h.api.json('POST /members/invite', {'data': memberJson(id: 'm9', name: 'Omar', status: 'invited')}, status: 201);
      await tapVisible(tester, find.byKey(const Key('invite-submit')));
      expect(h.api.lastBody('POST /members/invite'), {'email': 'omar@example.com', 'role_id': '01ROLEadmin'});
      expect(find.text(t('members.invited', {'email': 'omar@example.com'})), findsOneWidget);
    });

    testWidgets('roles: create one from the permission list ($language)', (tester) async {
      final h = await open(tester, 'roles', language: language);
      await tapVisible(tester, find.byKey(const Key('roles-new')));
      await type(tester, 'role-name', 'Bookkeeper');
      await tapVisible(tester, find.byKey(const ValueKey('permission-tenancy.view')));
      await scrollTo(tester, find.byKey(const ValueKey('permission-tenancy.delete')));
      await tester.tap(find.byKey(const ValueKey('permission-tenancy.delete')), warnIfMissed: false);
      h.api.json('POST /roles', {
        'data': roleJson('bookkeeper', 'Bookkeeper', const ['tenancy.view']),
      }, status: 201);
      await tapVisible(tester, find.byKey(const Key('role-save')));
      expect(h.api.lastBody('POST /roles'), {
        'name': 'Bookkeeper',
        'permissions': ['tenancy.view'],
      }, reason: 'an owner-only right cannot be picked');
      expect(find.text(t('roles.saved')), findsOneWidget);
    });

    testWidgets('features: switches, and why one cannot be turned off ($language)', (tester) async {
      final h = await open(tester, 'features', language: language);
      h.api
        ..fails(
          'PATCH /modules/scheduled',
          409,
          'module_required',
          details: {
            'dependants': ['forecast'],
          },
        )
        ..json('PATCH /modules/credit_cards', {
          ...modulesJson(),
          'meta': {
            'changed': ['scheduled', 'credit_cards'],
          },
        });
      await scrollTo(tester, find.byKey(const ValueKey('module-accounts')));
      expect(find.byKey(const ValueKey('module-switch-accounts')), findsNothing, reason: 'a core module');

      await tapVisible(tester, find.byKey(const ValueKey('module-switch-scheduled')));
      expect(
        find.text(
          t('features.error.required', {
            'module': t('modules.scheduled.name'),
            'dependants': t('modules.forecast.name'),
          }),
        ),
        findsOneWidget,
      );
      await tapVisible(tester, find.byKey(const ValueKey('module-switch-credit_cards')));
      expect(h.api.lastBody('PATCH /modules/credit_cards'), {'enabled': true});
      expect(
        find.text(
          t('features.turned_on_with', {
            'module': t('modules.credit_cards.name'),
            'others': t('modules.scheduled.name'),
          }),
        ),
        findsOneWidget,
      );
      expect(h.api.sent('GET /me/capabilities'), hasLength(2), reason: 'the navigation follows');
      await scrollTo(tester, find.byKey(const ValueKey('module-custody')));
      expect(find.text(t('features.unavailable.workspace_type')), findsOneWidget);
      await scrollTo(tester, find.text('Brand new module'));
    });

    testWidgets('usage, devices, profile and workspace settings fit ($language)', (tester) async {
      final h = await open(
        tester,
        'usage',
        language: language,
        prepare: (api) => api
          ..json('GET /usage', {
            'data': [
              {'metric': 'ai_credits', 'used': 100, 'limit': 100, 'period': '2026-12', 'resets_on': '2027-01-01'},
              {'metric': 'storage_bytes', 'used': 5242880, 'limit': 1073741824, 'period': null, 'resets_on': null},
              {'metric': 'members', 'used': 3, 'limit': null, 'period': null, 'resets_on': null},
            ],
            'meta': {
              'plan': {'key': 'free', 'name': 'Free'},
            },
          })
          ..json('GET /me/devices', {
            'data': [
              {
                'id': 'd1',
                'platform': 'android',
                'name': 'Samsung SM-A546E',
                'current': true,
                'last_seen_at': '2026-12-22T10:00:00Z',
                'created_at': '2026-12-01T10:00:00Z',
              },
              {
                'id': 'd2',
                'platform': 'web',
                'name': 'Chrome on Windows',
                'current': false,
                'last_seen_at': '2026-12-20T10:00:00Z',
                'created_at': '2026-12-01T10:00:00Z',
              },
            ],
          })
          ..noContent('DELETE /me/devices/d2'),
      );
      expect(find.text(t('usage.reached')), findsOneWidget);
      await goBack(tester);

      await tapVisible(tester, find.byKey(const Key('more-devices')));
      await tapVisible(tester, find.byKey(const ValueKey('device-revoke-d2')));
      await tester.tap(find.text(t('devices.revoke')).last);
      await tester.pumpAndSettle();
      expect(h.api.sent('DELETE /me/devices/d2'), hasLength(1));
      await goBack(tester);

      await tapVisible(tester, find.byKey(const Key('more-profile')));
      await scrollTo(tester, find.byKey(const Key('profile-save-password')));
      await goBack(tester);

      h.api.json('PATCH /workspaces/01WSHOME', {'data': workspaceJson(name: 'Family')});
      await tapVisible(tester, find.byKey(const Key('more-workspace')));
      await type(tester, 'workspace-name', 'Family');
      await tapVisible(tester, find.byKey(const Key('workspace-country')));
      await tapVisible(tester, find.byKey(const ValueKey('choice-SA')));
      await tapVisible(tester, find.byKey(const Key('workspace-save')));
      expect(h.api.lastBody('PATCH /workspaces/01WSHOME'), {
        'name': 'Family',
        'country': 'SA',
        'timezone': 'Africa/Cairo',
        'locale': 'ar',
      });

      // Who it is for is sent once it is another one, and the home page is asked for again.
      final asked = h.api.sent('GET /me/capabilities').length;
      h.api.json('PATCH /workspaces/01WSHOME', {'data': workspaceJson(name: 'Family', persona: 'freelancer')});
      await tapVisible(tester, find.byKey(const ValueKey('workspace-persona-freelancer')));
      expect(find.byKey(const ValueKey('workspace-persona-business')), findsNothing);
      await tapVisible(tester, find.byKey(const Key('workspace-save')));
      expect(h.api.lastBody('PATCH /workspaces/01WSHOME'), containsPair('persona', 'freelancer'));
      expect(h.api.sent('GET /me/capabilities').length, asked + 1);
      await tapVisible(tester, find.byKey(const Key('workspace-save')));
      expect(h.api.lastBody('PATCH /workspaces/01WSHOME'), isNot(contains('persona')));
    });

    testWidgets('two-step sign-in: the key, the first code, the recovery codes once ($language)', (tester) async {
      final h = await open(tester, 'two-factor', language: language);
      h.api
        ..json('POST /auth/2fa/enable', {
          'data': {'secret': 'JBSWY3DPEHPK3PXP', 'otpauth_url': 'otpauth://totp/x'},
        })
        ..json('POST /auth/2fa/confirm', {
          'data': {
            'recovery_codes': ['aaaa-bbbb', 'cccc-dddd'],
          },
        })
        ..noContent('POST /auth/2fa/disable');
      await tapVisible(tester, find.byKey(const Key('two-factor-start')));
      expect(find.text('JBSWY3DPEHPK3PXP'), findsOneWidget);
      await scrollTo(tester, find.byKey(const Key('two-factor-code')));
      await type(tester, 'two-factor-code', '123456');
      await tapVisible(tester, find.byKey(const Key('two-factor-confirm')));
      await scrollTo(tester, find.text('cccc-dddd'));
      expect(h.secure.values.values.join(), isNot(contains('aaaa-bbbb')));
      await tapVisible(tester, find.byKey(const Key('two-factor-done')));
      expect(find.text('aaaa-bbbb'), findsNothing);

      await scrollTo(tester, find.byKey(const Key('two-factor-code')));
      await type(tester, 'two-factor-code', '654321');
      await tapVisible(tester, find.byKey(const Key('two-factor-disable')));
      expect(h.api.lastBody('POST /auth/2fa/disable'), {'code': '654321'});
      await scrollTo(tester, find.byKey(const Key('two-factor-start')));
    });
  }

  testWidgets('a member without the right to manage sees no controls', (tester) async {
    await open(
      tester,
      'members',
      small: false,
      prepare: (api) {
        viewer(api);
        api.json('GET /members', {
          'data': [memberJson(id: 'm2', name: 'Kholoud'), memberJson(id: 'm1', name: 'Sara Adel', isMe: true)],
          'meta': {'next_cursor': null},
        });
      },
    );
    expect(find.byKey(const Key('members-invite')), findsNothing);
    await tester.tap(find.byKey(const ValueKey('member-m2')));
    await tester.pumpAndSettle();
    expect(find.byKey(const Key('member-remove')), findsNothing);
    await tester.tap(find.byKey(const ValueKey('member-m1')));
    await tester.pumpAndSettle();
    expect(find.byKey(const Key('member-leave')), findsOneWidget);
  });

  testWidgets('nothing is offered on the owner that the API always refuses', (tester) async {
    await open(
      tester,
      'members',
      small: false,
      prepare: (api) {
        // An admin: may manage members, but nobody changes the owner, and nobody changes themself.
        api
          ..json('GET /me/capabilities', capabilitiesJson(permissions: const ['tenancy.view', 'tenancy.manage']))
          ..json('GET /members', {
            'data': [
              memberJson(id: 'm1', name: 'Omar', role: 'owner', roleName: 'Owner'),
              memberJson(id: 'm2', name: 'Kholoud'),
              memberJson(id: 'm3', name: 'Sara Adel', role: 'admin', roleName: 'Admin', isMe: true),
            ],
            'meta': {'next_cursor': null},
          });
      },
    );
    await tester.tap(find.byKey(const ValueKey('member-m1')));
    await tester.pumpAndSettle();
    expect(find.byKey(const Key('member-remove')), findsNothing);

    await tester.tap(find.byKey(const ValueKey('member-m3')));
    await tester.pumpAndSettle();
    expect(find.byKey(const Key('member-leave')), findsOneWidget);
    expect(find.byKey(const Key('member-remove')), findsNothing);
    await tester.tapAt(const Offset(20, 60));
    await tester.pumpAndSettle();

    await tester.tap(find.byKey(const ValueKey('member-m2')));
    await tester.pumpAndSettle();
    expect(find.byKey(const Key('member-remove')), findsOneWidget);
    expect(find.byKey(const Key('member-hand-over')), findsNothing, reason: 'only the owner may');
  });

  for (final language in ['ar', 'en']) {
    String t(String key, [Map<String, Object?> params = const {}]) => text(key, language: language, params: params);

    testWidgets('the owner hands the workspace over, and can then leave ($language)', (tester) async {
      const name = 'Kholoud Abdelrahman Mostafa Elsayed';
      final h = await open(tester, 'members', language: language);
      await tapVisible(tester, find.byKey(const ValueKey('member-m1')));
      expect(find.byKey(const Key('member-owner-help')), findsOneWidget);
      expect(find.byKey(const Key('member-leave')), findsNothing, reason: 'the API refuses it');
      Navigator.of(tester.element(find.byKey(const Key('member-owner-help')))).pop();
      await tester.pumpAndSettle();

      // Not to somebody who has not joined yet.
      await tapVisible(tester, find.byKey(const ValueKey('member-m3')));
      expect(find.byKey(const Key('member-hand-over')), findsNothing);
      Navigator.of(tester.element(find.text(t('members.withdraw')))).pop();
      await tester.pumpAndSettle();

      await tapVisible(tester, find.byKey(const ValueKey('member-m2')));
      await tapVisible(tester, find.byKey(const Key('member-hand-over')));
      expect(find.text(t('members.hand_over_title', {'name': name})), findsOneWidget);
      expect(h.api.sent('PATCH /members/m2'), isEmpty);

      final adminRights = ownerPermissions.where((p) => p != 'tenancy.delete').toList();
      h.api
        ..json('PATCH /members/m2', {'data': memberJson(id: 'm2', name: name, role: 'owner', roleName: 'Owner')})
        ..json('GET /me/capabilities', capabilitiesJson(permissions: adminRights))
        ..json('GET /members', {
          'data': [
            memberJson(id: 'm2', name: name, role: 'owner', roleName: 'Owner'),
            memberJson(id: 'm1', name: 'Sara Adel', role: 'admin', roleName: 'Admin', isMe: true),
          ],
          'meta': {'next_cursor': null},
        });
      await tapVisible(tester, find.text(t('members.hand_over')).last);
      expect(h.api.lastBody('PATCH /members/m2'), {'role_id': '01ROLEowner'});
      expect(find.text(t('members.handed_over', {'name': name})), findsOneWidget);
      await tapVisible(tester, find.byKey(const ValueKey('member-m1')));
      expect(find.byKey(const Key('member-leave')), findsOneWidget);
    });

    testWidgets('the activity log: words, support, pages ($language)', (tester) async {
      Map<String, Object?> entry(int id, String action, {String? user = 'Omar', bool? support}) => {
        'id': 'a$id',
        'user': user == null ? null : {'id': 'u1', 'name': user},
        'action': action,
        'subject_type': 'member',
        'subject_id': 'm2',
        'changes': null,
        'created_at': '2026-12-20T10:00:00Z',
        'via_support': ?support,
      };
      var broken = true;
      final h = await open(
        tester,
        'activity',
        language: language,
        prepare: (api) => api.on('GET /activity', (request) {
          if (request.url.queryParameters['cursor'] == null) {
            return FakeApi.jsonResponse({
              'data': [
                entry(1, 'member.invited', support: true),
                entry(2, 'role.created', support: false),
                entry(3, 'subscription.started', user: null),
                entry(5, 'due.payment_added', user: null),
              ],
              'meta': {'next_cursor': 'next'},
            });
          }
          if (broken) return FakeApi.error(500, 'server_error', 'Down.');
          return FakeApi.jsonResponse({
            'data': [entry(4, 'spaceship.launched')],
            'meta': {'next_cursor': null},
          });
        }),
      );
      await scrollTo(tester, find.byKey(const ValueKey('activity-a1')));
      expect(find.text(t('activity.action.member.invited')), findsOneWidget);
      expect(
        find.text(t('activity.via_support', {'app': t('app.name')})),
        findsOneWidget,
        reason: 'one entry of three',
      );
      await scrollTo(tester, find.byKey(const ValueKey('activity-a3')));
      expect(find.textContaining(t('activity.system')), findsOneWidget);
      await scrollTo(tester, find.byKey(const ValueKey('activity-a5')));
      expect(find.textContaining(t('activity.unnamed')), findsOneWidget);

      await tapVisible(tester, find.byKey(const Key('activity-more')));
      await scrollTo(tester, find.text('Down.'));
      expect(find.byKey(const ValueKey('activity-a2')), findsOneWidget, reason: 'what was loaded stays');
      broken = false;
      await tapVisible(tester, find.byKey(const Key('activity-more')));
      expect(h.api.sent('GET /activity').last.url.queryParameters, {'limit': '25', 'cursor': 'next'});
      await scrollTo(tester, find.byKey(const ValueKey('activity-a4')));
      expect(find.text('Spaceship launched'), findsOneWidget, reason: 'an action without words yet');
      expect(find.byKey(const Key('activity-more')), findsNothing);
    });
  }

  testWidgets('the activity log is only for who manages the workspace', (tester) async {
    await open(tester, 'members', small: false, prepare: viewer);
    await goBack(tester);
    expect(find.byKey(const Key('more-activity')), findsNothing);
  });

  testWidgets('an empty activity log says so', (tester) async {
    await open(
      tester,
      'activity',
      small: false,
      prepare: (api) => api.json('GET /activity', {
        'data': <Object>[],
        'meta': {'next_cursor': null},
      }),
    );
    expect(find.text(text('activity.empty')), findsOneWidget);
  });

  testWidgets('a member can hide a module for themself and nothing else', (tester) async {
    final h = await open(tester, 'features', small: false, prepare: viewer);
    expect(find.byKey(const ValueKey('module-switch-goals')), findsNothing);
    final prefs = {
      'hidden_modules': <String>[],
      'dashboard_layout': {
        'order': ['a'],
        'hidden': <String>[],
      },
      'nav_order': ['b'],
      'quick_actions': <String>[],
    };
    h.api
      ..json('GET /me/ui-prefs', {'data': prefs})
      ..json('PUT /me/ui-prefs', {'data': prefs});
    await tapVisible(tester, find.byKey(const ValueKey('module-show-forecast')));
    expect(h.api.lastBody('PUT /me/ui-prefs'), {
      ...prefs,
      'hidden_modules': ['forecast'],
    });
  });

  testWidgets('a system role is read-only, a role in use is not deleted', (tester) async {
    final h = await open(tester, 'roles', small: false);
    await tapVisible(tester, find.byKey(const ValueKey('role-admin')));
    expect(find.text(text('roles.system_fixed')), findsOneWidget);
    expect(find.byKey(const Key('role-save')), findsNothing);
    await goBack(tester);

    h.api.fails('DELETE /roles/01ROLEaccountant', 409, 'role_in_use');
    await tapVisible(tester, find.byKey(const ValueKey('role-accountant')));
    await tapVisible(tester, find.byKey(const Key('role-delete')));
    await tester.tap(find.text(text('roles.delete')).last);
    await tester.pumpAndSettle();
    expect(find.text(text('roles.in_use')), findsOneWidget);
  });

  testWidgets('a list that fails can be tried again, an empty one says so', (tester) async {
    final h = await open(
      tester,
      'members',
      small: false,
      prepare: (api) => api.fails('GET /members', 500, 'server_error', message: 'Down.'),
    );
    expect(find.text('Down.'), findsOneWidget);
    h.api.json('GET /members', {
      'data': <Object>[],
      'meta': {'next_cursor': null},
    });
    await tester.tap(find.text(text('common.try_again')));
    await tester.pumpAndSettle();
    expect(find.text(text('members.empty')), findsOneWidget);
  });

  testWidgets('closing a workspace asks for its name and a fresh second factor', (tester) async {
    final h = await open(tester, 'workspace', small: false);
    var proved = false;
    h.api
      ..on('POST /auth/2fa/challenge', (_) {
        proved = true;
        return FakeApi.jsonResponse(authResultJson());
      })
      ..on(
        'DELETE /workspaces/01WSHOME',
        (_) => proved ? FakeApi.jsonResponse(null, 204) : FakeApi.error(403, 'two_factor_required', ''),
      );
    await tapVisible(tester, find.byKey(const Key('workspace-delete')));
    await type(tester, 'workspace-delete-name', 'Something else');
    await tapVisible(tester, find.byKey(const Key('workspace-delete-confirm')));
    expect(find.text(text('workspace.delete_name_wrong')), findsOneWidget);
    await type(tester, 'workspace-delete-name', 'My account');
    await tapVisible(tester, find.byKey(const Key('workspace-delete-confirm')));
    await type(tester, 'workspace-delete-code', '123456');
    h.api.json('GET /me/workspaces', {'data': <Object>[]});
    await tapVisible(tester, find.byKey(const Key('workspace-delete-confirm')));
    expect(h.api.lastBody('POST /auth/2fa/challenge'), {'code': '123456'});
    expect(find.byKey(const Key('workspace-create')), findsOneWidget, reason: 'no workspace is left');
  });

  group('invitations', () {
    final invitation = {
      'data': {
        'workspace': {'name': 'Al Nour Store', 'type': 'business'},
        'invited_email': 'sara@example.com',
        'invited_by': 'Omar',
        'role': {'key': 'member', 'name': 'Member'},
        'expires_at': '2026-12-29T10:00:00Z',
      },
    };

    for (final language in ['ar', 'en']) {
      testWidgets('a pasted link: both refusals are explained, then it joins ($language)', (tester) async {
        final h = await open(tester, 'invitation', language: language);
        h.api
          ..json('GET /invites/tok-1', invitation)
          ..fails('POST /invites/tok-1/accept', 403, 'email_not_verified');
        await type(tester, 'invite-token', 'https://app.example.com/invites/tok-1');
        await tapVisible(tester, find.byKey(const Key('invite-look-up')));
        await tapVisible(tester, find.byKey(const Key('invite-accept')));
        await scrollTo(tester, find.byKey(const Key('invite-not-verified')));

        h.api.fails('POST /invites/tok-1/accept', 403, 'invite_email_mismatch');
        await tapVisible(tester, find.byKey(const Key('invite-accept')));
        await scrollTo(tester, find.byKey(const Key('invite-mismatch')));

        final joined = workspaceJson(id: '01WSSHOP', type: 'business', name: 'Al Nour Store');
        h.api
          ..json('POST /invites/tok-1/accept', {'data': joined})
          ..json('GET /me/workspaces', {
            'data': [workspaceJson(), joined],
          })
          ..json('GET /me/capabilities', capabilitiesJson(workspaceId: '01WSSHOP'));
        await tapVisible(tester, find.byKey(const Key('invite-accept')));
        expect(h.api.sent('POST /invites/tok-1/accept').last.headers, isNot(contains('X-Workspace-Id')));
        await tester.tap(find.byKey(const ValueKey('nav-home')));
        await tester.pumpAndSettle();
        expect(find.text('Al Nour Store'), findsOneWidget);
      });
    }

    Future<void> opened(WidgetTester tester, String address) async {
      await tester.binding.handlePushRoute(address);
      await tester.pumpAndSettle();
    }

    testWidgets('a link that reaches the running app opens on top of it', (tester) async {
      final h = Harness()..api.json('GET /invites/tok-1', invitation);
      await h.pump(tester);
      await opened(tester, 'https://app.example.com/invites/tok-1');
      expect(find.byKey(const Key('invite-accept')), findsOneWidget);
      await goBack(tester);
      expect(find.byKey(const Key('workspace-switcher')), findsOneWidget);
    });

    testWidgets('another address, or a damaged link, only brings the app to the front', (tester) async {
      final h = Harness();
      await h.pump(tester);
      for (final address in ['/no/such/screen', 'https://app.example.com/app/goals', '/invites/%zz']) {
        await opened(tester, address);
        expect(tester.takeException(), isNull, reason: address);
        expect(find.byType(RootGate, skipOffstage: false), findsOneWidget, reason: '$address: no second app on top');
        expect(tester.state<NavigatorState>(find.byType(Navigator).first).canPop(), isFalse, reason: address);
      }
    });

    testWidgets('a damaged link that starts the app opens the app', (tester) async {
      tester.platformDispatcher.defaultRouteNameTestValue = '/invites/%zz';
      addTearDown(tester.platformDispatcher.clearDefaultRouteNameTestValue);
      await Harness().pump(tester);
      expect(tester.takeException(), isNull);
      expect(find.byKey(const Key('workspace-switcher')), findsOneWidget);
    });

    test('the token of a link, a path or alone; nothing of a damaged link', () {
      for (final whole in ['https://app.example.com/invites/tok-1', '/invites/tok-1?utm=x#top', ' tok-1 ']) {
        expect(invitationTokenFrom(whole), 'tok-1', reason: whole);
      }
      for (final damaged in [
        '/invites/%zz',
        '/invites/%25zz',
        '/invites/%FF',
        '/invites/..%2Fme',
        '/invites/',
        '',
        null,
      ]) {
        expect(invitationTokenFrom(damaged), isNull, reason: damaged);
      }
    });

    testWidgets('a damaged link that is pasted is explained', (tester) async {
      await open(tester, 'invitation');
      await type(tester, 'invite-token', 'https://app.example.com/invites/%zz');
      await tapVisible(tester, find.byKey(const Key('invite-look-up')));
      expect(find.text(text('invite.token_invalid')), findsOneWidget);
    });

    testWidgets('a link that opens the app while signed out comes back after signing in', (tester) async {
      tester.platformDispatcher.defaultRouteNameTestValue = '/invites/tok-1';
      addTearDown(tester.platformDispatcher.clearDefaultRouteNameTestValue);
      final h = Harness(signedIn: false)
        ..api.json('GET /invites/tok-1', invitation)
        ..api.json('POST /auth/token', authResultJson());
      await h.pump(tester);
      expect(find.byKey(const Key('invite-summary')), findsOneWidget);
      await tapVisible(tester, find.byKey(const Key('invite-sign-in')));
      await type(tester, 'sign-in-email', 'sara@example.com');
      await type(tester, 'sign-in-password', 'pass-word');
      await tapVisible(tester, find.byKey(const Key('sign-in-submit')));
      expect(find.byKey(const Key('invite-accept')), findsOneWidget);
    });
  });

  testWidgets('the app starts as an App widget', (tester) async {
    await Harness().pump(tester);
    expect(find.byType(App), findsOneWidget);
    expect(find.byType(MaterialApp), findsOneWidget);
  });
}
