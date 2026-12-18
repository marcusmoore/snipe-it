<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Laravel\Passport\ClientRepository;
use Laravel\Passport\Token;

test('password grant issues tokens for an integer user id', function () {
    $user = User::factory()->create();
    $client = app(ClientRepository::class)->createPasswordGrantClient('Password grant test');

    expect($user->getAuthIdentifier())->toBeInt();

    $this->post('/oauth/token', [
        'grant_type' => 'password',
        'client_id' => $client->id,
        'username' => $user->email,
        'password' => 'password',
    ])->assertOk()->assertJsonStructure(['access_token', 'refresh_token', 'token_type', 'expires_in']);

    $this->assertDatabaseHas('oauth_access_tokens', [
        'user_id' => $user->id,
        'client_id' => $client->id,
        'revoked' => false,
    ]);
});

test('password grant rejects an incorrect password', function () {
    $user = User::factory()->create();
    $client = app(ClientRepository::class)->createPasswordGrantClient('Password grant test');

    $this->post('/oauth/token', [
        'grant_type' => 'password',
        'client_id' => $client->id,
        'username' => $user->email,
        'password' => 'incorrect-password',
    ])->assertBadRequest()->assertJsonPath('error', 'invalid_grant');

    $this->assertDatabaseMissing('oauth_access_tokens', ['client_id' => $client->id]);
});

test('authorization code grant completes for an integer user id', function (string $scope, string $view) {
    $user = User::factory()->create();
    $client = app(ClientRepository::class)->createAuthorizationCodeGrantClient(
        'Authorization grant test',
        ['https://client.example/callback'],
    );

    expect($user->getAuthIdentifier())->toBeInt();

    $this->actingAs($user)->get('/oauth/authorize?'.http_build_query([
        'client_id' => $client->id,
        'redirect_uri' => 'https://client.example/callback',
        'response_type' => 'code',
        'state' => 'test-state',
        'scope' => $scope,
    ]))->assertOk()->assertViewIs($view);

    $approval = $this->post('/oauth/authorize', [
        'client_id' => $client->id,
        'auth_token' => session('authToken'),
        'state' => 'test-state',
    ])->assertRedirect();

    $location = $approval->headers->get('Location');
    expect($location)->toStartWith('https://client.example/callback?');
    parse_str(parse_url($location, PHP_URL_QUERY), $query);
    expect($query['state'])->toBe('test-state');
    expect($query['code'])->not->toBeEmpty();

    $this->post('/oauth/token', [
        'grant_type' => 'authorization_code',
        'client_id' => $client->id,
        'client_secret' => $client->plainSecret,
        'redirect_uri' => 'https://client.example/callback',
        'code' => $query['code'],
    ])->assertOk()->assertJsonStructure(['access_token', 'refresh_token']);

    $token = Token::where('client_id', $client->id)->sole();
    expect($token->user_id)->toEqual($user->id);
    expect($token->revoked)->toBeFalse();
    expect($token->scopes)->toBe($scope === '' ? [] : [$scope]);
    $this->assertDatabaseHas('oauth_refresh_tokens', [
        'access_token_id' => $token->id,
        'revoked' => false,
    ]);
})->with([
    'REST consent' => ['', 'passport.authorize'],
    'MCP consent' => ['mcp:use', 'mcp.authorize'],
]);

test('denied authorization does not issue tokens', function () {
    $user = User::factory()->create();
    $client = app(ClientRepository::class)->createAuthorizationCodeGrantClient(
        'Denied authorization test',
        ['https://client.example/callback'],
    );

    $this->actingAs($user)->get('/oauth/authorize?'.http_build_query([
        'client_id' => $client->id,
        'redirect_uri' => 'https://client.example/callback',
        'response_type' => 'code',
        'state' => 'denied-state',
    ]))->assertOk();

    $denial = $this->delete('/oauth/authorize', [
        'client_id' => $client->id,
        'auth_token' => session('authToken'),
        'state' => 'denied-state',
    ])->assertRedirect();

    parse_str(parse_url($denial->headers->get('Location'), PHP_URL_QUERY), $query);
    expect($query['error'])->toBe('access_denied');
    expect($query['state'])->toBe('denied-state');
    expect($query)->not->toHaveKey('code');
    $this->assertDatabaseMissing('oauth_access_tokens', ['client_id' => $client->id]);
});
