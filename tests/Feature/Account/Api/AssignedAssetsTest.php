<?php

namespace Tests\Feature\Account\Api;

use App\Models\Asset;
use App\Models\User;

test('lists own assets without a selected user', function () {
    $user = User::factory()->create();
    $asset = Asset::factory()->assignedToUser($user)->create();
    Asset::factory()->assignedToUser()->create();

    $this->actingAsForApi($user)
        ->getJson(route('api.account.assets'))
        ->assertOk()
        ->assertJsonPath('total', 1)
        ->assertJsonPath('rows.0.id', $asset->id);
});

test('manager can list assets of a selected subordinate', function () {
    // Regression coverage for GH #20159: since v8.8.1 the Manager View
    // Assets table listed the signed-in user's assets instead of the
    // assets of the user picked in "View Items Assigned to User".
    $this->settings->set(['manager_view_enabled' => 1]);
    $manager = User::factory()->create();
    $subordinate = User::factory()->create(['manager_id' => $manager->id]);
    Asset::factory()->assignedToUser($manager)->create();
    $asset = Asset::factory()->assignedToUser($subordinate)->create();

    $this->actingAsForApi($manager)
        ->getJson(route('api.account.assets', ['user_id' => $subordinate->id]))
        ->assertOk()
        ->assertJsonPath('total', 1)
        ->assertJsonPath('rows.0.id', $asset->id);
});

test('manager cannot list assets of an unrelated user', function () {
    $this->settings->set(['manager_view_enabled' => 1]);
    $manager = User::factory()->create();
    User::factory()->create(['manager_id' => $manager->id]);
    $otherUser = User::factory()->create();

    $this->actingAsForApi($manager)
        ->getJson(route('api.account.assets', ['user_id' => $otherUser->id]))
        ->assertOk()
        ->assertStatusMessageIs('error');
});

test('manager cannot list a subordinates assets when manager view is disabled', function () {
    $this->settings->set(['manager_view_enabled' => 0]);
    $manager = User::factory()->create();
    $subordinate = User::factory()->create(['manager_id' => $manager->id]);

    $this->actingAsForApi($manager)
        ->getJson(route('api.account.assets', ['user_id' => $subordinate->id]))
        ->assertOk()
        ->assertStatusMessageIs('error');
});

test('superuser can list assets of a selected active user', function () {
    $this->settings->set(['manager_view_enabled' => 1]);
    $superuser = User::factory()->superuser()->create();
    $user = User::factory()->create();
    $asset = Asset::factory()->assignedToUser($user)->create();

    $this->actingAsForApi($superuser)
        ->getJson(route('api.account.assets', ['user_id' => $user->id]))
        ->assertOk()
        ->assertJsonPath('total', 1)
        ->assertJsonPath('rows.0.id', $asset->id);
});
