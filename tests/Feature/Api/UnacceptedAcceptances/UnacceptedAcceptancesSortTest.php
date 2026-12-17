<?php

namespace Tests\Feature\Api\UnacceptedAcceptances;

use App\Models\Accessory;
use App\Models\Asset;
use App\Models\CheckoutAcceptance;
use App\Models\License;
use App\Models\LicenseSeat;
use App\Models\User;

function sortedIds(string $sort, string $order): array
{
    $json = test()->actingAsForApi(User::factory()->superuser()->create())
        ->getJson(route('api.unaccepted-acceptances.index', ['sort' => $sort, 'order' => $order]))
        ->assertOk()
        ->json();

    return array_map(fn (array $row) => (int) $row['id'], $json['rows']);
}

test('sorts by checkout date', function () {
    $older = CheckoutAcceptance::factory()->withoutActionLog()->pending()->create(['created_at' => now()->subDays(5)]);
    $newer = CheckoutAcceptance::factory()->withoutActionLog()->pending()->create(['created_at' => now()->subDay()]);

    expect(sortedIds('created_at', 'asc'))->toBe([$older->id, $newer->id]);
    expect(sortedIds('created_at', 'desc'))->toBe([$newer->id, $older->id]);
    expect(sortedIds('days_pending', 'asc'))->toBe([$newer->id, $older->id]);
});

test('sorts by asset tag', function () {
    $tagB = CheckoutAcceptance::factory()->withoutActionLog()->pending()
        ->for(Asset::factory()->create(['asset_tag' => 'TAG-B']), 'checkoutable')->create();
    $tagA = CheckoutAcceptance::factory()->withoutActionLog()->pending()
        ->for(Asset::factory()->create(['asset_tag' => 'TAG-A']), 'checkoutable')->create();

    expect(sortedIds('asset_tag', 'asc'))->toBe([$tagA->id, $tagB->id]);
    expect(sortedIds('asset_tag', 'desc'))->toBe([$tagB->id, $tagA->id]);
});

test('sorts by item name across item types', function () {
    $asset = CheckoutAcceptance::factory()->withoutActionLog()->pending()
        ->for(Asset::factory()->create(['name' => 'Bravo']), 'checkoutable')->create();
    $accessory = CheckoutAcceptance::factory()->withoutActionLog()->pending()->create([
        'checkoutable_type' => Accessory::class,
        'checkoutable_id' => Accessory::factory()->create(['name' => 'Charlie'])->id,
    ]);
    $license = CheckoutAcceptance::factory()->withoutActionLog()->pending()->create([
        'checkoutable_type' => LicenseSeat::class,
        'checkoutable_id' => LicenseSeat::factory()->for(License::factory()->create(['name' => 'Alpha']))->create()->id,
    ]);

    expect(sortedIds('item.name', 'asc'))->toBe([$license->id, $asset->id, $accessory->id]);
});

test('sorts by assigned user name', function () {
    $zed = CheckoutAcceptance::factory()->withoutActionLog()->pending()
        ->for(User::factory()->create(['first_name' => 'Zed', 'last_name' => 'Smith']), 'assignedTo')->create();
    $amy = CheckoutAcceptance::factory()->withoutActionLog()->pending()
        ->for(User::factory()->create(['first_name' => 'Amy', 'last_name' => 'Jones']), 'assignedTo')->create();

    expect(sortedIds('target.name', 'asc'))->toBe([$amy->id, $zed->id]);
});
