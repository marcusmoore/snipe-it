<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Support\Facades\Route;
use Laravel\Passport\Bridge\Client as BridgeClient;
use Laravel\Passport\Bridge\User as BridgeUser;
use TypeError;

function legacySessionPayload(BridgeUser|BridgeClient $entity): string
{
    return str_replace('s:3:"123";', 'i:123;', serialize(['authRequest' => $entity]));
}

test('legacy passport session is replaced without reporting an error', function () {
    User::factory()->create();
    $session = app('session')->driver();
    $oldId = $session->getId();
    $session->getHandler()->write($oldId, legacySessionPayload(new BridgeUser('123')));

    $this->withCookie($session->getName(), $oldId)
        ->get(route('home'))
        ->assertRedirect(route('login'));

    expect($session->getId())->not->toBe($oldId);
    expect($session->getHandler()->read($oldId))->toBe('');
    expect($session->has('authRequest'))->toBeFalse();
    expect($session->token())->not->toBeEmpty();

    $this->withCookie($session->getName(), $session->getId())
        ->get(route('login'))
        ->assertOk();
});

test('current passport session is preserved', function () {
    User::factory()->create();
    $session = app('session')->driver();
    $oldId = $session->getId();
    $session->getHandler()->write($oldId, serialize(['authRequest' => new BridgeUser('123')]));

    $this->withCookie($session->getName(), $oldId)
        ->get(route('login'))
        ->assertOk();

    expect($session->getId())->toBe($oldId);
    expect($session->get('authRequest')->getIdentifier())->toBe('123');
});

test('other session type errors are not suppressed', function () {
    User::factory()->create();
    $session = app('session')->driver();
    $session->getHandler()->write($session->getId(), legacySessionPayload(new BridgeClient('123')));

    $this->withoutExceptionHandling();
    test()->expectException(TypeError::class);
    test()->expectExceptionMessage('Cannot assign int to property Laravel\\Passport\\Bridge\\Client::$identifier of type string');

    $this->withCookie($session->getName(), $session->getId())->get(route('login'));
});

test('legacy passport session is replaced on token management routes', function () {
    $this->settings->set(['two_factor_enabled' => null]);
    $this->actingAsForApi(User::factory()->selfApi()->create());
    $session = app('session')->driver();
    $oldId = $session->getId();
    $session->getHandler()->write($oldId, legacySessionPayload(new BridgeUser('123')));

    $this->withCredentials()
        ->withCookie($session->getName(), $oldId)
        ->getJson(route('api.personal-access-token.index'))
        ->assertOk();

    expect($session->getId())->not->toBe($oldId);
    expect($session->getHandler()->read($oldId))->toBe('');
    expect($session->has('authRequest'))->toBeFalse();
    expect($session->token())->not->toBeEmpty();
});

test('matching error from application code is not suppressed', function () {
    User::factory()->create();
    Route::get('/test-application-type-error', function (): void {
        throw new TypeError('Cannot assign int to property Laravel\\Passport\\Bridge\\User::$identifier of type string');
    });

    $this->withoutExceptionHandling();
    test()->expectException(TypeError::class);

    $this->get('/test-application-type-error');
});
