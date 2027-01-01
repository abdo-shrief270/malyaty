<?php

// The message of each error code this module answers with.
return [
    'admin_forbidden' => 'This is for super-admins, signed in through the web app.',
    'admin_two_factor_setup_required' => 'Switch on two-factor authentication to use the admin panel.',
    'cannot_suspend_super_admin' => 'A super-admin cannot be suspended. Revoke the super-admin first, from the console.',
    'user_already_suspended' => 'This user is suspended already.',
    'user_not_suspended' => 'This user is not suspended.',
    'workspace_already_closed' => 'This workspace is closed already.',
    'workspace_not_closed' => 'This workspace is not closed.',
    'plan_is_default' => 'The default plan cannot be deleted. Make another plan the default first.',
    'metric_not_limited' => 'Nothing limits this for the workspace, so there is nothing to add to.',
    'module_cannot_pause' => 'The app does not work without this feature, so it cannot be paused.',
    'plan_in_use' => 'A workspace is or was on this plan, so it cannot be deleted.',
    'cannot_impersonate_super_admin' => 'You cannot act as a super-admin.',
    'cannot_impersonate_suspended' => 'You cannot act as a suspended user.',
    'not_impersonating' => 'This session is not acting as anybody.',
    'impersonation_expired' => 'The support session has ended. Sign in again.',
    'impersonation_forbidden' => 'This cannot be done while a support agent is signed in as the user.',
];
