<?php

/**
 * Regression: a password-only session that lands on /two-factor (exempt from
 * CheckForTwoFactor) used to pick up the Passport `snipeit_passport_token`
 * cookie and then mint a persistent personal-access-token via the API
 * group, fully bypassing the second factor. ProfileController endpoints
 * now refuse when the session hasn't cleared 2FA, and the wrapper
 * IssueFreshApiTokenIfTwoFactorComplete refuses to issue the Passport
 * cookie in the same state.
 */

namespace Tests\Feature\Authentication;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Laravel\Passport\Passport;

function seedPassportPersonalAccessClient(): void
{
    // Passport's personal-access-token flow requires a personal access
    // client to exist. The migration that ships with this app doesn't
    // seed one for tests, so create + register it before each test that
    // calls Passport::createToken (the happy-path cases).
    $clientId = (string) \Illuminate\Support\Str::uuid();
    DB::table('oauth_clients')->insert([
        'id' => $clientId,
        'user_id' => null,
        'name' => 'Test Personal Client',
        'secret' => 'secret',
        'redirect' => 'http://localhost/callback',
        'personal_access_client' => 1,
        'password_client' => 0,
        'revoked' => 0,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    DB::table('oauth_personal_access_clients')->insert([
        'client_id' => $clientId,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
}

test('cannot create personal access token before completing two factor', function () {
    $this->settings->set(['two_factor_enabled' => '2']); // required for everyone
    $user = User::factory()->state(fn () => ['permissions' => json_encode(['self.api' => '1'])])->create([
        'two_factor_optin' => '1',
        'two_factor_enrolled' => '1',
        'two_factor_secret' => 'TESTSECRET',
    ]);

    // actingAs sets auth() but does NOT mark the session as 2FA-cleared.
    $this->actingAs($user, 'api')
        ->postJson(route('api.personal-access-token.create'), ['name' => 'poc'])
        ->assertForbidden();

    $this->assertDatabaseMissing('oauth_access_tokens', ['name' => 'poc']);
});

test('cannot list personal access tokens before completing two factor', function () {
    $this->settings->set(['two_factor_enabled' => '2']);
    $user = User::factory()->state(fn () => ['permissions' => json_encode(['self.api' => '1'])])->create([
        'two_factor_optin' => '1',
        'two_factor_enrolled' => '1',
        'two_factor_secret' => 'TESTSECRET',
    ]);

    $this->actingAs($user, 'api')
        ->getJson(route('api.personal-access-token.index'))
        ->assertForbidden();
});

test('can create personal access token after completing two factor', function () {
    seedPassportPersonalAccessClient();
    $this->settings->set(['two_factor_enabled' => '2']);
    $user = User::factory()->state(fn () => ['permissions' => json_encode(['self.api' => '1'])])->create([
        'two_factor_optin' => '1',
        'two_factor_enrolled' => '1',
        'two_factor_secret' => 'TESTSECRET',
    ]);

    $this->actingAs($user, 'api')
        // simulate the post-code state the TwoFactorAuthController sets
        ->withSession(['2fa_authed' => $user->id])
        ->postJson(route('api.personal-access-token.create'), ['name' => 'valid'])
        ->assertOk();
});

test('can create personal access token when two factor is disabled', function () {
    // Setting "two_factor_enabled" empty == disabled globally; the guard
    // returns true so existing installs without 2FA are unaffected.
    seedPassportPersonalAccessClient();
    $this->settings->set(['two_factor_enabled' => '']);
    $user = User::factory()->state(fn () => ['permissions' => json_encode(['self.api' => '1'])])->create();

    $this->actingAs($user, 'api')
        ->postJson(route('api.personal-access-token.create'), ['name' => 'no2fa'])
        ->assertOk();
});

test('optional two factor user not opted in can still create token', function () {
    // 2FA optional, user hasn't opted in — they shouldn't be blocked.
    seedPassportPersonalAccessClient();
    $this->settings->set(['two_factor_enabled' => '1']);
    $user = User::factory()->state(fn () => ['permissions' => json_encode(['self.api' => '1'])])->create(['two_factor_optin' => '0']);

    $this->actingAs($user, 'api')
        ->postJson(route('api.personal-access-token.create'), ['name' => 'optout'])
        ->assertOk();
});

test('bearer token can manage personal tokens when two factor is disabled', function () {
    $this->settings->set(['two_factor_enabled' => '']);
    seedPassportPersonalAccessClient();
    $user = User::factory()->selfApi()->create();
    $token = $user->createToken('existing');

    // Exercise the API without the test environment's automatic CSRF bypass.
    $this->app->instance('env', 'local');
    $this->withHeader('Authorization', 'Bearer '.$token->accessToken);

    $this->getJson(route('api.personal-access-token.index'))
        ->assertOk()
        ->assertJsonPath('payload.0.id', $token->token->id);
    $response = $this->postJson(route('api.personal-access-token.create'), ['name' => 'created'])
        ->assertOk();
    $createdTokenId = $response->json('payload.id');
    expect($createdTokenId)->not->toBeNull();
    $this->deleteJson(route('api.personal-access-token.delete', $createdTokenId))->assertNoContent();

    $this->assertDatabaseHas('oauth_access_tokens', ['id' => $createdTokenId, 'revoked' => true]);
    expect($token->token->fresh()->revoked)->toBeFalse();
    $this->getJson(route('api.users.me'))->assertOk();
});

test('api user without self api permission cannot manage personal tokens', function () {
    $this->settings->set(['two_factor_enabled' => '']);
    $this->actingAsForApi(User::factory()->create());

    $this->getJson(route('api.personal-access-token.index'))->assertForbidden();
    $this->postJson(route('api.personal-access-token.create'), ['name' => 'denied'])->assertForbidden();
    $this->deleteJson(route('api.personal-access-token.delete', 'any-token'))->assertForbidden();
});

test('cannot delete personal token before completing two factor', function () {
    $this->settings->set(['two_factor_enabled' => '2']);
    $user = User::factory()->selfApi()->create([
        'two_factor_optin' => '1',
        'two_factor_enrolled' => '1',
        'two_factor_secret' => 'TESTSECRET',
    ]);

    $this->actingAs($user, 'api')
        ->deleteJson(route('api.personal-access-token.delete', 'any-token'))
        ->assertForbidden();
});

test('can list and delete personal token after completing two factor', function () {
    $this->settings->set(['two_factor_enabled' => '2']);
    seedPassportPersonalAccessClient();
    $user = User::factory()->selfApi()->create([
        'two_factor_optin' => '1',
        'two_factor_enrolled' => '1',
        'two_factor_secret' => 'TESTSECRET',
    ]);
    $token = $user->createToken('existing')->token;

    $this->actingAs($user, 'api')->withSession(['2fa_authed' => $user->id]);

    $this->getJson(route('api.personal-access-token.index'))
        ->assertOk()
        ->assertJsonPath('payload.0.id', $token->id);
    $this->deleteJson(route('api.personal-access-token.delete', $token->id))->assertNoContent();
    expect($token->fresh()->revoked)->toBeTrue();
});

test('bearer token without completed two factor session cannot manage personal tokens', function () {
    $this->settings->set(['two_factor_enabled' => '2']);
    seedPassportPersonalAccessClient();
    $user = User::factory()->selfApi()->create([
        'two_factor_optin' => '1',
        'two_factor_enrolled' => '1',
        'two_factor_secret' => 'TESTSECRET',
    ]);
    $token = $user->createToken('existing');

    $this->withHeader('Authorization', 'Bearer '.$token->accessToken);

    $this->getJson(route('api.personal-access-token.index'))->assertForbidden();
    $this->postJson(route('api.personal-access-token.create'), ['name' => 'denied'])
        ->assertForbidden();
    $this->deleteJson(route('api.personal-access-token.delete', $token->token->id))->assertForbidden();

    $this->assertDatabaseMissing('oauth_access_tokens', ['name' => 'denied']);
    expect($token->token->fresh()->revoked)->toBeFalse();
});

test('browser login cookie authenticates ordinary api without a session', function () {
    // Disabled 2FA is stored as null; MySQL coerces an empty string to zero.
    $this->settings->set(['two_factor_enabled' => null]);
    $user = User::factory()->selfApi()->create();

    $this->post(route('login'), ['username' => $user->username, 'password' => 'password'])
        ->assertRedirect();
    $this->assertAuthenticatedAs($user);
    $response = $this->get(route('user.api'))->assertOk();
    $cookie = $response->getCookie(Passport::cookie(), false);
    expect($cookie)->not->toBeNull();
    $csrfToken = session()->token();

    $this->app['auth']->forgetGuards();

    $this->withCredentials()
        ->withUnencryptedCookie(Passport::cookie(), $cookie->getValue())
        ->withHeader('X-CSRF-TOKEN', $csrfToken)
        ->getJson(route('api.users.me'))
        ->assertOk()
        ->assertCookieMissing(config('session.cookie'));

    expect($this->app['request']->hasSession())->toBeFalse();
});

test('browser cookies preserve completed two factor for api token creation', function () {
    config(['session.driver' => 'cookie']);
    $this->app['session']->forgetDrivers();
    $this->app->forgetInstance('session.store');
    $this->app['auth']->forgetGuards();
    $this->settings->set(['two_factor_enabled' => '2']);
    seedPassportPersonalAccessClient();
    $user = User::factory()->selfApi()->create([
        'two_factor_optin' => '1',
        'two_factor_enrolled' => '1',
        'two_factor_secret' => 'TESTSECRET',
    ]);

    $this->app['session']->driver()->setRequestOnHandler($this->app['request']);
    $this->actingAs($user)->withSession(['2fa_authed' => $user->id]);
    $page = $this->get(route('user.api'))->assertOk();
    $sessionId = session()->getId();
    $csrfToken = session()->token();
    $cookies = [];
    foreach ($page->headers->getCookies() as $cookie) {
        $cookies[$cookie->getName()] = $cookie->getValue();
    }
    expect($cookies)->toHaveKey(Passport::cookie());
    expect($cookies)->toHaveKey($sessionId);

    // The next request must recover identity and 2FA solely from browser cookies.
    $this->app['auth']->forgetGuards();
    $this->app['session']->forgetDrivers();
    $this->app->forgetInstance('session.store');
    $this->app['cookie']->flushQueuedCookies();

    $response = $this->withCredentials()
        ->withUnencryptedCookies($cookies)
        ->withHeader('X-CSRF-TOKEN', $csrfToken)
        ->postJson(route('api.personal-access-token.create'), ['name' => 'browser-cookie-token'])
        ->assertOk();

    $this->assertDatabaseHas('oauth_access_tokens', [
        'name' => 'browser-cookie-token',
        'user_id' => $user->id,
    ]);
    expect($this->app['request']->session()->get('2fa_authed'))->toBe($user->id);
    $payloadCookie = $response->getCookie($sessionId);
    expect($payloadCookie)->not->toBeNull();
    expect($payloadCookie->getValue())->toContain('2fa_authed');
    $encryptedPayloadCookie = $response->getCookie($sessionId, false);
    expect($encryptedPayloadCookie)->not->toBeNull();
    expect($encryptedPayloadCookie->getValue())->not->toContain('2fa_authed');

    $this->app['auth']->forgetGuards();
    $this->withHeader('X-CSRF-TOKEN', 'invalid')
        ->getJson(route('api.personal-access-token.index'))
        ->assertUnauthorized();
});
