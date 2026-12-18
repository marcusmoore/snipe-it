<?php

/**
 * Confirms that Personal Access Tokens (or any Passport-authenticated API
 * request) can't be used to call the API when the token's owner has been
 * deactivated. The web session path has always been protected by
 * CheckUserIsActivated in the `web` middleware group; the `api` group
 * was missing it, so a deactivated user's already-issued token kept
 * full permission-level access to the API - defeating "Activated" as an
 * offboarding control. A deactivated account with users.edit could
 * additionally re-activate itself via PATCH /api/v1/users/{own_id}.
 * This file pins the fix (CheckUserIsActivated added to the api group).
 */

namespace Tests\Feature\Authentication;

use App\Models\User;

test('activated user can use api', function () {
    $this->actingAsForApi(User::factory()->create(['activated' => 1]));

    $this->getJson(route('api.users.me'))->assertOk();
});

test('deactivated user api token is refused', function () {
    $this->actingAsForApi(User::factory()->create(['activated' => 0]));

    $this->getJson(route('api.users.me'))->assertUnauthorized();
});

test('deactivated user cannot write via api', function () {
    $this->actingAsForApi(User::factory()->superuser()->create(['activated' => 0]));

    $this->postJson(route('api.users.store'), [
        'first_name' => 'Should',
        'last_name' => 'Not Persist',
        'username' => 'shouldnotpersist',
        'password' => 'This-Is-A-Long-Password-123!',
        'password_confirmation' => 'This-Is-A-Long-Password-123!',
    ])->assertUnauthorized();

    $this->assertDatabaseMissing('users', ['username' => 'shouldnotpersist']);
});

/**
 * Escalation regression pin from the researcher's report: a
 * deactivated account with users.edit used to be able to
 * PATCH /api/v1/users/{own_id} {"activated": 1} and re-enable
 * itself, permanently defeating the deactivation. The middleware
 * now refuses the request before it reaches the controller.
 */
test('deactivated admin cannot self reactivate via api', function () {
    $user = User::factory()->admin()->create(['activated' => 0]);

    $this->actingAsForApi($user);

    $this->patchJson(route('api.users.update', $user), [
        'activated' => 1,
    ])->assertUnauthorized();

    expect((int) $user->fresh()->activated)->toBe(0, 'Account must remain deactivated');
});

/**
 * Response body deliberately does NOT distinguish "known token,
 * deactivated account" from a generic 401. Locks in the generic
 * message so a later change doesn't leak the specific reason (which
 * would help an attacker validate that a token they hold is
 * otherwise correct and just points at a disabled account).
 */
test('deactivated response is generic unauthorized', function () {
    $this->actingAsForApi(User::factory()->create(['activated' => 0]));

    $response = $this->getJson(route('api.users.me'))->assertUnauthorized();

    $body = $response->json();
    expect($body['status'] ?? null)->toBe('error');
    // The generic 'general.unauthorized' translation; must NOT
    // mention "activated" / "disabled" / "inactive".
    $this->assertStringNotContainsStringIgnoringCase('activat', (string) ($body['messages'] ?? ''));
    $this->assertStringNotContainsStringIgnoringCase('disabled', (string) ($body['messages'] ?? ''));
});

/**
 * Rollbar regression pin: a Python client hitting /api/v1/hardware
 * with a bearer token but without an Accept: application/json
 * header used to fatal with BadMethodCallException. The middleware
 * fell past its expectsJson() check (Python's requests library
 * doesn't set Accept by default) and called Auth::logout() on
 * Passport's TokenGuard, which doesn't define that method.
 *
 * A bearer token is now a sufficient signal that the caller is on
 * the API surface, so the middleware returns a JSON 401 instead
 * of trying to terminate a session that doesn't exist.
 */
test('bearer authenticated request without accept header returns json not 500', function () {
    $this->actingAsForApi(User::factory()->create(['activated' => 0]));

    $response = $this
        ->withHeader('Authorization', 'Bearer fake-token-value')
        ->get(route('api.assets.index'));

    $response->assertUnauthorized();
    expect($response->json('status'))->toBe('error');
});
