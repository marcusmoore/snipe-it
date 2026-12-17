<?php

/**
 * GET /api/v1/client bootstraps the shared Snipe-IT Mobile App OAuth
 * client on first call and returns its public client_id on every
 * subsequent call. Previously matched on a `redirect` column that
 * Passport 12+ removed in favor of `redirect_uris` (JSON), so fresh
 * Docker installs 500'd on the first mobile sign-in (issue #20278).
 */

namespace Tests\Feature\Api;

use App\Models\Setting;
use App\Models\User;
use Laravel\Passport\Client;

beforeEach(function () {
    // Pass CheckForSetup so the route reaches the handler.
    Setting::factory()->create();
    User::factory()->superuser()->create();
});

test('creates mobile client when none exists', function () {
    $this->assertDatabaseMissing('oauth_clients', ['name' => 'Snipe-IT Mobile App']);

    $response = $this->getJson('/api/v1/client')->assertOk();

    $clientId = $response->json('client_id');
    expect($clientId)->not->toBeEmpty();

    $client = Client::findOrFail($clientId);
    expect($client->name)->toBe('Snipe-IT Mobile App');
    expect($client->redirect_uris)->toBe(['com.grokability.snipeitmobile://home']);
    expect($client->secret)->toBeNull('Mobile is a PKCE/public client and must have a null secret.');
});

test('is idempotent on repeat calls', function () {
    $first = $this->getJson('/api/v1/client')->assertOk()->json('client_id');
    $second = $this->getJson('/api/v1/client')->assertOk()->json('client_id');

    expect($second)->toBe($first);
    expect(Client::where('name', 'Snipe-IT Mobile App')->count())->toBe(1);
});
