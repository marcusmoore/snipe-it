<?php

/**
 * Credential-shape matrix for /api/v1 access.
 *
 * Every legitimate way a client can authenticate against Snipe-IT's
 * REST API has one row here, and every row asserts the exact status
 * that credential shape is expected to receive against a minimal
 * authenticated endpoint. Any middleware change that breaks a legitimate
 * shape - or opens one we deliberately refuse - fails this test loudly
 * before it merges.
 *
 * Adding a new credential shape: add one row to credentialMatrix() and
 * one private setup method. The setup methods are intentionally small
 * so the reviewable diff when a gate changes is a one-line status flip
 * next to the shape that broke, not a buried assertion in a sprawling
 * test.
 *
 * /api/v1/users/me is the probe endpoint because it needs no model
 * setup, is authenticated-only, and a 200 proves the credential made
 * it past every gate.
 */

namespace Tests\Feature\Auth;

use App\Enums\McpScope;
use App\Models\User;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Passport\Client;
use Laravel\Passport\Passport;
use Laravel\Passport\TransientToken;

function setupWebSessionSuperuser(): void
{
    test()->actingAsForApi(User::factory()->superuser()->create());
}

function setupPatEmptyScopes(): void
{
    $user = User::factory()->superuser()->create();
    Passport::actingAs($user, [], 'api', seedClient(personalAccess: true));
}

function setupSessionBoundTransientToken(): void
{
    $user = User::factory()->superuser()->create();
    test()->actingAs($user, 'api');
    auth('api')->user()->withAccessToken(new TransientToken);
}

function setupOauthMcpOnlyScopes(): void
{
    $user = User::factory()->superuser()->create();
    Passport::actingAs($user, [McpScope::Session->value, McpScope::Read->value]);
}

function setupOauthHybridScopes(): void
{
    $user = User::factory()->superuser()->create();
    Passport::actingAs($user, [McpScope::Session->value, 'users.view']);
}

function setupOauthNonMcpScope(): void
{
    $user = User::factory()->superuser()->create();
    Passport::actingAs($user, ['users.view']);
}

function setupOauthEmptyScopesFirstParty(): void
{
    $user = User::factory()->superuser()->create();
    $client = seedClient(
        personalAccess: false,
        redirect: 'com.grokability.snipeitmobile://oauth/callback',
    );
    Passport::actingAs($user, [], 'api', $client);
}

function setupOauthEmptyScopesLoopback(): void
{
    $user = User::factory()->superuser()->create();
    $client = seedClient(personalAccess: false, redirect: 'http://localhost/callback');
    Passport::actingAs($user, [], 'api', $client);
}

function seedClient(bool $personalAccess, string $redirect = 'http://localhost/callback'): Client
{
    $id = (string) Str::uuid();

    DB::table('oauth_clients')->insert([
        'id' => $id,
        'user_id' => null,
        'name' => $personalAccess ? 'Matrix PAT Client' : 'Matrix OAuth Client',
        'secret' => 'secret',
        'redirect' => $redirect,
        'personal_access_client' => $personalAccess,
        'password_client' => false,
        'revoked' => false,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    return Passport::client()->newQuery()->findOrFail($id);
}

test('credential shape reaches rest api as expected', function (Closure $setup, int $expectedStatus) {
    $setup();

    $this->getJson(route('api.users.me'))->assertStatus($expectedStatus);
})->with([
    'web session via api guard, superuser' => [setupWebSessionSuperuser(...), 200],
    'personal access token, empty scopes' => [setupPatEmptyScopes(...), 200],
    'session-bound transient token' => [setupSessionBoundTransientToken(...), 200],
    'oauth token, mcp:* scopes only' => [setupOauthMcpOnlyScopes(...), 403],
    'oauth token, hybrid mcp + non-mcp scopes' => [setupOauthHybridScopes(...), 200],
    'oauth token, non-mcp scope only' => [setupOauthNonMcpScope(...), 200],
    'oauth token, empty scopes from first-party client' => [setupOauthEmptyScopesFirstParty(...), 200],
    'oauth token, empty scopes from loopback client' => [setupOauthEmptyScopesLoopback(...), 403],
]);
