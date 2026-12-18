<?php

/**
 * GHSA-rhwq-w7gg-rwr6 / GHSA-3prj-5x7r-hx5r. The Asset bulk-edit path
 * uses the sentinel value company_id=clear (rather than the
 * null_company_id checkbox the Accessory / Component / Consumable
 * bulk-edit paths use). Without a superuser gate, a companied non-
 * superuser with assets.edit could POST company_id=clear to strip
 * tenant scoping from the selected rows.
 */

namespace Tests\Feature\Assets\Ui;

use App\Models\Asset;
use App\Models\Company;
use App\Models\User;

test('non superuser cannot clear company id via ui bulk edit under fmcs', function () {
    $this->settings->enableMultipleFullCompanySupport();

    $company = Company::factory()->create();
    $actor = $company->users()->save(
        User::factory()->editAssets()->viewAssets()->make()
    );
    $asset = Asset::factory()->for($company, 'company')->create();

    $this->actingAs($actor)
        ->post(route('hardware/bulksave'), [
            'ids' => [$asset->id],
            'company_id' => 'clear',
        ])
        ->assertStatus(302);

    expect($asset->fresh()->company_id)->toEqual($company->id);
});

test('non superuser cannot clear company id via ui bulk edit in floater mode', function () {
    $this->settings->enableFloaterMode();

    $company = Company::factory()->create();
    $actor = $company->users()->save(
        User::factory()->editAssets()->viewAssets()->make()
    );
    $asset = Asset::factory()->for($company, 'company')->create();

    $this->actingAs($actor)
        ->post(route('hardware/bulksave'), [
            'ids' => [$asset->id],
            'company_id' => 'clear',
        ])
        ->assertStatus(302);

    expect($asset->fresh()->company_id)->toEqual($company->id);
});

test('superuser can still clear company id via ui bulk edit', function () {
    $this->settings->enableMultipleFullCompanySupport();

    $company = Company::factory()->create();
    $asset = Asset::factory()->for($company, 'company')->create();

    $this->actingAs(User::factory()->superuser()->create())
        ->post(route('hardware/bulksave'), [
            'ids' => [$asset->id],
            'company_id' => 'clear',
        ])
        ->assertStatus(302);

    expect($asset->fresh()->company_id)->toBeNull();
});
