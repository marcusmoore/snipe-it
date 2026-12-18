<?php

/**
 * Pins that soft-deleting a user cuts off their existing Passport tokens
 * at the auth:api layer.
 *
 * Why this works end-to-end without issuing a signed JWT:
 *
 * Passport v13's TokenGuard verifies the signed bearer, extracts a user
 * id from the token claims, then calls:
 *
 *     $this->provider->retrieveById($userId)
 *
 * The provider is the standard Laravel EloquentUserProvider (we register
 * no custom provider), which runs:
 *
 *     $this->createModel()->newQuery()->find($id)
 *
 * newQuery() applies registered global scopes, and the User model
 * `use SoftDeletes`, which registers SoftDeletingScope. That scope adds
 * `whereNull('deleted_at')` to every default query. If retrieveById
 * returns null, TokenGuard treats the request as unauthenticated and
 * auth:api responds 401.
 *
 * So the two assertions below ARE the proof: trashed users do not
 * resolve through the auth provider path, which means no signed token
 * can authenticate past auth:api, which means no REST or MCP request
 * from that user can succeed.
 */

namespace Tests\Feature\Authentication;

use App\Models\User;
use Illuminate\Support\Facades\Auth;

test('trashed user is hidden from default eloquent query', function () {
    $user = User::factory()->create();
    $user->delete();

    expect(User::find($user->id))->toBeNull();
    expect(User::withTrashed()->find($user->id))->not->toBeNull();
});

test('eloquent user provider cannot retrieve trashed user', function () {
    $user = User::factory()->create();
    $id = $user->id;

    $provider = Auth::createUserProvider('users');
    expect($provider->retrieveById($id))->not->toBeNull();

    $user->delete();

    expect($provider->retrieveById($id))->toBeNull(
        'EloquentUserProvider::retrieveById must return null for a soft-deleted user. '.
        'This is the invariant Passport TokenGuard relies on to refuse tokens for deleted accounts.'
    );
});
