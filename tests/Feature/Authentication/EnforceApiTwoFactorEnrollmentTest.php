<?php

/**
 * Confirms that Personal Access Tokens (or any Passport-authenticated API
 * request) can't be used to call the API when the token's owner hasn't
 * satisfied the org's 2FA policy. Complements
 * PersonalAccessTokenTwoFactorGuardTest, which covers the acquisition step
 * (can't mint a PAT without clearing 2FA in-session); this file covers the
 * usage step (can't use a PAT when the owner isn't 2FA-enrolled and the org
 * setting requires enrollment).
 */

namespace Tests\Feature\Authentication;

use App\Models\User;

test('disabled two factor lets any pat through', function () {
    // '' == disabled globally. Even an unenrolled superuser's PAT works,
    // matching the behavior of installs that haven't turned 2FA on.
    $this->settings->set(['two_factor_enabled' => '']);
    $user = User::factory()->superuser()->create([
        'two_factor_enrolled' => '0',
        'two_factor_optin' => '0',
    ]);

    $this->actingAsForApi($user);

    $this->getJson(route('api.users.me'))->assertOk();
});

test('optional two factor lets non optin users through', function () {
    // Mode 1: 2FA optional. A user who hasn't opted in must not be forced
    // into 403 territory by this middleware — that would break every
    // legacy PAT the moment an admin flips optional 2FA on.
    $this->settings->set(['two_factor_enabled' => '1']);
    $user = User::factory()->superuser()->create([
        'two_factor_enrolled' => '0',
        'two_factor_optin' => '0',
    ]);

    $this->actingAsForApi($user);

    $this->getJson(route('api.users.me'))->assertOk();
});

test('optional two factor blocks optin users who are not enrolled', function () {
    // Mode 1 + opted in but never finished enrollment = same policy state
    // as required mode: token owner has committed to 2FA but the second
    // factor isn't actually usable yet.
    $this->settings->set(['two_factor_enabled' => '1']);
    $user = User::factory()->superuser()->create([
        'two_factor_enrolled' => '0',
        'two_factor_optin' => '1',
    ]);

    $this->actingAsForApi($user);

    $this->getJson(route('api.users.me'))
        ->assertForbidden()
        ->assertJson(['status' => 'error']);
});

test('optional two factor lets optin enrolled users through', function () {
    $this->settings->set(['two_factor_enabled' => '1']);
    $user = User::factory()->superuser()->create([
        'two_factor_enrolled' => '1',
        'two_factor_optin' => '1',
        'two_factor_secret' => 'TESTSECRET',
    ]);

    $this->actingAsForApi($user);

    $this->getJson(route('api.users.me'))->assertOk();
});

/**
 * The core regression pin: an unenrolled user's PAT is blocked when the
 * install is set to require 2FA for everyone. This closes the reported
 * vulnerability where two_factor_enabled=2 only affected the web group
 * and left already-issued PATs fully usable.
 */
test('required two factor blocks unenrolled pat', function () {
    $this->settings->set(['two_factor_enabled' => '2']);
    $user = User::factory()->superuser()->create([
        'two_factor_enrolled' => '0',
        'two_factor_optin' => '0',
    ]);

    $this->actingAsForApi($user);

    $this->getJson(route('api.users.me'))
        ->assertForbidden()
        ->assertJson(['status' => 'error']);
});

test('required two factor lets enrolled pat through', function () {
    $this->settings->set(['two_factor_enabled' => '2']);
    $user = User::factory()->superuser()->create([
        'two_factor_enrolled' => '1',
        'two_factor_optin' => '1',
        'two_factor_secret' => 'TESTSECRET',
    ]);

    $this->actingAsForApi($user);

    $this->getJson(route('api.users.me'))->assertOk();
});

/**
 * Required mode blocks even opted-in-but-unenrolled users, since "opted
 * in" alone doesn't mean the account can accept a code. Mirrors the
 * required-mode branch that ignores the optin flag entirely.
 */
test('required two factor blocks optin but unenrolled pat', function () {
    $this->settings->set(['two_factor_enabled' => '2']);
    $user = User::factory()->superuser()->create([
        'two_factor_enrolled' => '0',
        'two_factor_optin' => '1',
    ]);

    $this->actingAsForApi($user);

    $this->getJson(route('api.users.me'))->assertForbidden();
});

/**
 * The middleware must not emit its 2FA-enrollment 403 in place of whatever
 * auth:api does for a missing/bad token; otherwise clients can't tell
 * "unauthenticated" from "authenticated but blocked by policy." We don't
 * pin the exact unauthenticated status code (Laravel's fallback may vary
 * by config), only that our middleware didn't override it.
 */
test('no token response is not our 403', function () {
    $this->settings->set(['two_factor_enabled' => '2']);

    $response = $this->getJson(route('api.users.me'));

    expect($response->getStatusCode())->not->toEqual(403);
});
