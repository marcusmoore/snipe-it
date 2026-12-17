<?php

namespace Tests\Feature\Account\Ui;

use App\Models\User;

test('manager view passes the selected user to the assets table', function () {
    $this->settings->set(['manager_view_enabled' => 1]);
    $manager = User::factory()->create();
    $subordinate = User::factory()->create(['manager_id' => $manager->id]);

    $this->actingAs($manager)
        ->get(route('view-assets', ['user_id' => $subordinate->id]))
        ->assertOk()
        ->assertSee('data-url="'.route('api.account.assets', ['user_id' => $subordinate->id]).'"', false);
});
