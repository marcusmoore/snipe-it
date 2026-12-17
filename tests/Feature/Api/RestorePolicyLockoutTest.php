<?php

namespace Tests\Feature\Api;

use App\Models\Accessory;
use App\Models\Asset;
use App\Models\Company;
use App\Models\Component;
use App\Models\Consumable;
use App\Models\User;

test('non admin with delete assets permission can restore deleted asset', function () {
    $asset = Asset::factory()->create();
    $asset->delete();

    $actor = User::factory()->deleteAssets()->create();

    $this->actingAsForApi($actor)
        ->postJson(route('api.assets.restore', ['asset_id' => $asset->id]))
        ->assertOk()
        ->assertStatusMessageIs('success');

    $this->assertNotSoftDeleted($asset);
});

test('non admin with delete assets permission cannot restore other company asset under fmcs', function () {
    $this->settings->enableMultipleFullCompanySupport();

    [$companyA, $companyB] = Company::factory()->count(2)->create();
    $assetInB = Asset::factory()->for($companyB)->create();
    $assetInB->delete();

    $actorInA = User::factory()->forCompany($companyA)->deleteAssets()->create();

    $this->actingAsForApi($actorInA)
        ->postJson(route('api.assets.restore', ['asset_id' => $assetInB->id]))
        ->assertOk()
        ->assertStatusMessageIs('error');

    $this->assertSoftDeleted($assetInB);
});

test('non admin with delete accessories permission can restore and bulk restore', function () {
    $single = Accessory::factory()->create();
    $single->delete();

    $bulk = Accessory::factory()->create();
    $bulk->delete();

    $actor = User::factory()->deleteAccessories()->create();

    $this->actingAsForApi($actor)
        ->postJson(route('api.accessories.restore', ['id' => $single->id]))
        ->assertOk()
        ->assertStatusMessageIs('success');

    $this->assertNotSoftDeleted($single);

    $this->actingAsForApi($actor)
        ->postJson(route('api.accessories.bulkrestore'), ['ids' => [$bulk->id]])
        ->assertOk()
        ->assertStatusMessageIs('success')
        ->assertJsonPath('payload.restored', 1);

    $this->assertNotSoftDeleted($bulk);
});

test('user without delete accessories permission cannot restore deleted accessory', function () {
    $accessory = Accessory::factory()->create();
    $accessory->delete();

    $this->actingAsForApi(User::factory()->create())
        ->postJson(route('api.accessories.restore', ['id' => $accessory->id]))
        ->assertForbidden();

    $this->assertSoftDeleted($accessory);
});

test('non admin with delete components permission can restore and bulk restore', function () {
    $single = Component::factory()->create();
    $single->delete();

    $bulk = Component::factory()->create();
    $bulk->delete();

    $actor = User::factory()->deleteComponents()->create();

    $this->actingAsForApi($actor)
        ->postJson(route('api.components.restore', ['id' => $single->id]))
        ->assertOk()
        ->assertStatusMessageIs('success');

    $this->assertNotSoftDeleted($single);

    $this->actingAsForApi($actor)
        ->postJson(route('api.components.bulkrestore'), ['ids' => [$bulk->id]])
        ->assertOk()
        ->assertStatusMessageIs('success')
        ->assertJsonPath('payload.restored', 1);

    $this->assertNotSoftDeleted($bulk);
});

test('non admin with delete consumables permission can restore and bulk restore', function () {
    $single = Consumable::factory()->create();
    $single->delete();

    $bulk = Consumable::factory()->create();
    $bulk->delete();

    $actor = User::factory()->deleteConsumables()->create();

    $this->actingAsForApi($actor)
        ->postJson(route('api.consumables.restore', ['id' => $single->id]))
        ->assertOk()
        ->assertStatusMessageIs('success');

    $this->assertNotSoftDeleted($single);

    $this->actingAsForApi($actor)
        ->postJson(route('api.consumables.bulkrestore'), ['ids' => [$bulk->id]])
        ->assertOk()
        ->assertStatusMessageIs('success')
        ->assertJsonPath('payload.restored', 1);

    $this->assertNotSoftDeleted($bulk);
});
