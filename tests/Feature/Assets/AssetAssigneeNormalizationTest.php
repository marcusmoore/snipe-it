<?php

namespace Tests\Feature\Assets;

use App\Models\Asset;
use App\Models\User;

test('clearing assigned to also clears assigned type on save', function () {
    $user = User::factory()->create();
    $asset = Asset::factory()->assignedToUser($user)->create();

    expect($asset->assigned_to)->toBe($user->id);
    expect($asset->assigned_type)->toBe(User::class);

    $asset->assigned_to = null;
    $asset->save();

    $asset->refresh();
    expect($asset->assigned_to)->toBeNull();
    expect($asset->assigned_type)->toBeNull();
});

test('clearing assigned type also clears assigned to on save', function () {
    $user = User::factory()->create();
    $asset = Asset::factory()->assignedToUser($user)->create();

    $asset->assigned_type = null;
    $asset->save();

    $asset->refresh();
    expect($asset->assigned_to)->toBeNull();
    expect($asset->assigned_type)->toBeNull();
});

test('both populated stays populated', function () {
    $user = User::factory()->create();
    $asset = Asset::factory()->assignedToUser($user)->create();

    $asset->name = 'Touched';
    $asset->save();

    $asset->refresh();
    expect($asset->assigned_to)->toBe($user->id);
    expect($asset->assigned_type)->toBe(User::class);
});
