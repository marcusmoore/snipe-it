<?php

namespace Tests\Feature\Api\UnacceptedAcceptances;

use App\Models\Accessory;
use App\Models\Asset;
use App\Models\AssetModel;
use App\Models\Category;
use App\Models\CheckoutAcceptance;
use App\Models\Company;
use App\Models\License;
use App\Models\LicenseSeat;
use App\Models\User;
use Tests\TestCase;

function act(): TestCase
{
    return test()->actingAsForApi(User::factory()->superuser()->create());
}

function itemIdsFromResponse(array $json): array
{
    return array_map(fn (array $row) => (int) $row['id'], $json['rows']);
}

test('search matches an asset name substring', function () {
    $alphaAsset = Asset::factory()->create(['name' => 'Alpha Workstation', 'asset_tag' => 'ALPHA-01']);
    $betaAsset = Asset::factory()->create(['name' => 'Beta Server', 'asset_tag' => 'BETA-01']);

    $alpha = CheckoutAcceptance::factory()->withoutActionLog()->pending()
        ->for($alphaAsset, 'checkoutable')->create();
    CheckoutAcceptance::factory()->withoutActionLog()->pending()
        ->for($betaAsset, 'checkoutable')->create();

    $json = act()
        ->getJson(route('api.unaccepted-acceptances.index', ['search' => 'Alpha']))
        ->assertOk()
        ->json();

    expect($json['total'])->toBe(1);
    expect(itemIdsFromResponse($json))->toBe([$alpha->id]);
});

test('search matches an asset tag', function () {
    $asset = Asset::factory()->create(['name' => 'Gamma Laptop', 'asset_tag' => 'GAMMA-TAG-42']);
    CheckoutAcceptance::factory()->withoutActionLog()->pending()
        ->for(Asset::factory()->create(['name' => 'Delta', 'asset_tag' => 'DELTA-99']), 'checkoutable')
        ->create();

    $matching = CheckoutAcceptance::factory()->withoutActionLog()->pending()
        ->for($asset, 'checkoutable')->create();

    $json = act()
        ->getJson(route('api.unaccepted-acceptances.index', ['search' => 'GAMMA-TAG']))
        ->assertOk()
        ->json();

    expect($json['total'])->toBe(1);
    expect(itemIdsFromResponse($json))->toBe([$matching->id]);
});

test('search matches an accessory name', function () {
    $accessory = Accessory::factory()->create(['name' => 'Ergonomic Keyboard']);
    $otherAccessory = Accessory::factory()->create(['name' => 'Wireless Mouse']);

    $matching = CheckoutAcceptance::factory()->withoutActionLog()->pending()->create([
        'checkoutable_type' => Accessory::class,
        'checkoutable_id' => $accessory->id,
    ]);
    CheckoutAcceptance::factory()->withoutActionLog()->pending()->create([
        'checkoutable_type' => Accessory::class,
        'checkoutable_id' => $otherAccessory->id,
    ]);

    $json = act()
        ->getJson(route('api.unaccepted-acceptances.index', ['search' => 'Ergonomic']))
        ->assertOk()
        ->json();

    expect($json['total'])->toBe(1);
    expect(itemIdsFromResponse($json))->toBe([$matching->id]);
});

test('search matches a parent license name for license seats', function () {
    $license = License::factory()->create(['name' => 'Snipe Reporter Pro']);
    $seat = LicenseSeat::factory()->for($license)->create();

    $otherLicense = License::factory()->create(['name' => 'Something Unrelated']);
    $otherSeat = LicenseSeat::factory()->for($otherLicense)->create();

    $matching = CheckoutAcceptance::factory()->withoutActionLog()->pending()->create([
        'checkoutable_type' => LicenseSeat::class,
        'checkoutable_id' => $seat->id,
    ]);
    CheckoutAcceptance::factory()->withoutActionLog()->pending()->create([
        'checkoutable_type' => LicenseSeat::class,
        'checkoutable_id' => $otherSeat->id,
    ]);

    $json = act()
        ->getJson(route('api.unaccepted-acceptances.index', ['search' => 'Snipe Reporter']))
        ->assertOk()
        ->json();

    expect($json['total'])->toBe(1);
    expect(itemIdsFromResponse($json))->toBe([$matching->id]);
});

test('search matches the assignee user name', function () {
    $bob = User::factory()->create(['first_name' => 'Bob', 'last_name' => 'Smith']);
    $carol = User::factory()->create(['first_name' => 'Carol', 'last_name' => 'Jones']);

    $matching = CheckoutAcceptance::factory()->withoutActionLog()->pending()
        ->for($bob, 'assignedTo')
        ->create();

    CheckoutAcceptance::factory()->withoutActionLog()->pending()
        ->for($carol, 'assignedTo')
        ->create();

    $json = act()
        ->getJson(route('api.unaccepted-acceptances.index', ['search' => 'Smith']))
        ->assertOk()
        ->json();

    expect($json['total'])->toBe(1);
    expect(itemIdsFromResponse($json))->toBe([$matching->id]);
});

test('search matches the assignee email', function () {
    $target = User::factory()->create(['email' => 'inventorylead@example.test']);
    $other = User::factory()->create(['email' => 'nomatch@example.test']);

    $matching = CheckoutAcceptance::factory()->withoutActionLog()->pending()
        ->for($target, 'assignedTo')
        ->create();

    CheckoutAcceptance::factory()->withoutActionLog()->pending()
        ->for($other, 'assignedTo')
        ->create();

    $json = act()
        ->getJson(route('api.unaccepted-acceptances.index', ['search' => 'inventorylead']))
        ->assertOk()
        ->json();

    expect($json['total'])->toBe(1);
    expect(itemIdsFromResponse($json))->toBe([$matching->id]);
});

test('empty search term returns all pending acceptances', function () {
    CheckoutAcceptance::factory()->withoutActionLog()->pending()->count(3)->create();

    $json = act()
        ->getJson(route('api.unaccepted-acceptances.index', ['search' => '   ']))
        ->assertOk()
        ->json();

    // Empty / whitespace-only search short-circuits so the result
    // mirrors the unfiltered response shape instead of degrading to
    // an empty page.
    expect($json['total'])->toBe(3);
});

test('search matches an asset category name', function () {
    $category = Category::factory()->assetLaptopCategory()->create(['name' => 'Laptop']);
    $model = AssetModel::factory()->for($category)->create(['name' => 'Model X']);
    $asset = Asset::factory()->for($model, 'model')->create(['name' => 'Device 1', 'asset_tag' => 'DEV-1']);

    $matching = CheckoutAcceptance::factory()->withoutActionLog()->pending()
        ->for($asset, 'checkoutable')->create();

    $otherCategory = Category::factory()->assetLaptopCategory()->create(['name' => 'Monitors']);
    $otherModel = AssetModel::factory()->for($otherCategory)->create(['name' => 'Model Y']);
    $otherAsset = Asset::factory()->for($otherModel, 'model')->create(['name' => 'Device 2', 'asset_tag' => 'DEV-2']);
    CheckoutAcceptance::factory()->withoutActionLog()->pending()
        ->for($otherAsset, 'checkoutable')->create();

    $json = act()
        ->getJson(route('api.unaccepted-acceptances.index', ['search' => 'lap']))
        ->assertOk()
        ->json();

    expect($json['total'])->toBe(1);
    expect(itemIdsFromResponse($json))->toBe([$matching->id]);
});

test('search matches an asset model name', function () {
    $model = AssetModel::factory()->create(['name' => 'Latitude 9420']);
    $asset = Asset::factory()->for($model, 'model')->create(['name' => 'Device 1']);

    $matching = CheckoutAcceptance::factory()->withoutActionLog()->pending()
        ->for($asset, 'checkoutable')->create();

    $otherModel = AssetModel::factory()->create(['name' => 'Something Else']);
    $otherAsset = Asset::factory()->for($otherModel, 'model')->create(['name' => 'Device 2']);
    CheckoutAcceptance::factory()->withoutActionLog()->pending()
        ->for($otherAsset, 'checkoutable')->create();

    $json = act()
        ->getJson(route('api.unaccepted-acceptances.index', ['search' => 'Latitude']))
        ->assertOk()
        ->json();

    expect($json['total'])->toBe(1);
    expect(itemIdsFromResponse($json))->toBe([$matching->id]);
});

test('search matches an asset company name', function () {
    $company = Company::factory()->create(['name' => 'Acme Robotics']);
    $asset = Asset::factory()->for($company)->create(['name' => 'Device 1']);

    $matching = CheckoutAcceptance::factory()->withoutActionLog()->pending()
        ->for($asset, 'checkoutable')->create();

    $otherAsset = Asset::factory()->create(['name' => 'Device 2']);
    CheckoutAcceptance::factory()->withoutActionLog()->pending()
        ->for($otherAsset, 'checkoutable')->create();

    $json = act()
        ->getJson(route('api.unaccepted-acceptances.index', ['search' => 'Acme']))
        ->assertOk()
        ->json();

    expect($json['total'])->toBe(1);
    expect(itemIdsFromResponse($json))->toBe([$matching->id]);
});

test('search matches a license seat parent license category', function () {
    $category = Category::factory()->create(['name' => 'Productivity Suites', 'category_type' => 'license']);
    $license = License::factory()->for($category)->create(['name' => 'License Alpha']);
    $seat = LicenseSeat::factory()->for($license)->create();

    $matching = CheckoutAcceptance::factory()->withoutActionLog()->pending()->create([
        'checkoutable_type' => LicenseSeat::class,
        'checkoutable_id' => $seat->id,
    ]);

    $otherSeat = LicenseSeat::factory()->for(License::factory()->create(['name' => 'License Beta']))->create();
    CheckoutAcceptance::factory()->withoutActionLog()->pending()->create([
        'checkoutable_type' => LicenseSeat::class,
        'checkoutable_id' => $otherSeat->id,
    ]);

    $json = act()
        ->getJson(route('api.unaccepted-acceptances.index', ['search' => 'Productivity']))
        ->assertOk()
        ->json();

    expect($json['total'])->toBe(1);
    expect(itemIdsFromResponse($json))->toBe([$matching->id]);
});

test('missing search param returns all pending acceptances', function () {
    CheckoutAcceptance::factory()->withoutActionLog()->pending()->count(2)->create();

    $json = act()
        ->getJson(route('api.unaccepted-acceptances.index'))
        ->assertOk()
        ->json();

    expect($json['total'])->toBe(2);
});

/**
 * FMCS adversarial: a non-superuser viewer in Company A searching
 * by an asset name must not surface a Company-B asset with the same
 * (or substring-matching) name. Pins the tenant-isolation contract
 * for the search so a future refactor that bypasses
 * visibleToCurrentUser() or weakens CompanyableScope on the join
 * can not silently reintroduce a cross-tenant oracle.
 */
test('search does not leak cross tenant assets under fmcs', function () {
    $this->settings->enableMultipleFullCompanySupport();

    [$companyA, $companyB] = Company::factory()->count(2)->create();

    $assetA = Asset::factory()->for($companyA)->create(['name' => 'Shared Name Workstation', 'asset_tag' => 'A-01']);
    $assetB = Asset::factory()->for($companyB)->create(['name' => 'Shared Name Workstation', 'asset_tag' => 'B-01']);

    $acceptanceA = CheckoutAcceptance::factory()->withoutActionLog()->pending()
        ->for($assetA, 'checkoutable')->create();

    CheckoutAcceptance::factory()->withoutActionLog()->pending()
        ->for($assetB, 'checkoutable')->create();

    $viewerInCompanyA = $companyA->users()->save(User::factory()->viewAssets()->checkoutAssets()->make());

    $json = $this->actingAsForApi($viewerInCompanyA)
        ->getJson(route('api.unaccepted-acceptances.index', ['search' => 'Shared Name']))
        ->assertOk()
        ->json();

    expect($json['total'])->toBe(1);
    expect(itemIdsFromResponse($json))->toBe([$acceptanceA->id]);
});

/**
 * FMCS adversarial: a non-superuser viewer in Company A searching
 * by a user email / name must not surface a Company-B user who has
 * a pending acceptance on a Company-B item. Covers both the
 * assignee-side CompanyableScope (users pivot) AND the outer
 * visibleToCurrentUser() filter on the checkoutable: either guard
 * silently failing should fail this test.
 */
test('search does not leak cross tenant assignees under fmcs', function () {
    $this->settings->enableMultipleFullCompanySupport();

    [$companyA, $companyB] = Company::factory()->count(2)->create();

    $sharedEmail = 'shared-'.uniqid().'@example.test';

    $userInA = $companyA->users()->save(User::factory()->make(['email' => 'companya-'.uniqid().'@example.test']));
    $userInB = $companyB->users()->save(User::factory()->make(['email' => $sharedEmail]));

    $assetA = Asset::factory()->for($companyA)->create();
    $assetB = Asset::factory()->for($companyB)->create();

    CheckoutAcceptance::factory()->withoutActionLog()->pending()
        ->for($assetA, 'checkoutable')
        ->for($userInA, 'assignedTo')
        ->create();

    CheckoutAcceptance::factory()->withoutActionLog()->pending()
        ->for($assetB, 'checkoutable')
        ->for($userInB, 'assignedTo')
        ->create();

    $viewerInCompanyA = $companyA->users()->save(User::factory()->viewAssets()->checkoutAssets()->make());

    $json = $this->actingAsForApi($viewerInCompanyA)
        ->getJson(route('api.unaccepted-acceptances.index', ['search' => $sharedEmail]))
        ->assertOk()
        ->json();

    // Company-B user's email matches the search term, but their
    // acceptance is on a Company-B asset. Must not appear.
    expect($json['total'])->toBe(0);
    expect($json['rows'])->toBe([]);
});
