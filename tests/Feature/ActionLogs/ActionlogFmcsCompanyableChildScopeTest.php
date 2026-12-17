<?php

/**
 * Regression coverage for GHSA-q97p-vcgp-rpf5 / GHSA-7v4x-p6xm-7w8x.
 *
 * Covers the CompanyableChild + Company half of action_logs tenant
 * scoping. Maintenance and LicenseSeat are tenant data but belong to a
 * parent asset / license rather than carrying their own company_id
 * column. Company IS the tenant but its table has no self-referential
 * company_id. All three classes previously fell into the "safe global
 * config" branch of applyCrossCompanyScope, so NULL-company action_logs
 * rows for these item_types were visible to every tenant through the
 * Activity Report and Recent Activity dashboard widget.
 *
 * Fix:
 *  - Write side: Actionlog::resolveCompanyIdFromModelClass now resolves
 *    Company (self) so new Company rows stamp a company_id instead of
 *    writing NULL. CompanyableChild types intentionally keep writing
 *    NULL so inheritance from the parent stays dynamic (asset transfer
 *    carries its action_log history).
 *  - Read side: applyCrossCompanyScope treats Company + every
 *    CompanyableChild model as tenant-scoped. NULL-company rows are
 *    only visible when the item is visible through its own scope, which
 *    for CompanyableChild walks the parent dynamically.
 *
 * FMCS has three modes: strict (null_company_is_floater=0), floater
 * (null_company_is_floater=1), and location-scoped (scope_locations_fmcs=1).
 * Every assertion runs under each so a future scope change that only
 * holds in one mode fails here loudly.
 */

namespace Tests\Feature\ActionLogs;

use App\Models\Actionlog;
use App\Models\Asset;
use App\Models\Company;
use App\Models\License;
use App\Models\LicenseSeat;
use App\Models\Location;
use App\Models\Maintenance;
use App\Models\User;
use Tests\Support\Settings;

dataset('fmcs modes', [
    'strict' => [
        fn (Settings $settings) => $settings->enableMultipleFullCompanySupport()->disableFloaterMode(),
    ],
    'floater' => [
        fn (Settings $settings) => $settings->enableFloaterMode(),
    ],
    'location_scoped' => [
        fn (Settings $settings) => $settings
            ->enableScopedLocationsWithFullMultipleCompanySupport()
            ->disableFloaterMode(),
    ],
]);

test('null company maintenance log is hidden from other tenant', function (callable $mode) {
    $mode($this->settings);
    [$companyA, $companyB] = Company::factory()->count(2)->create();

    $viewer = User::factory()->forCompany($companyB)->canViewReports()->create();

    $asset = Asset::factory()->create(['company_id' => $companyA->id]);
    $maintenance = Maintenance::factory()->create(['asset_id' => $asset->id]);

    $leakedNote = Actionlog::factory()->create([
        'item_type' => Maintenance::class,
        'item_id' => $maintenance->id,
        'company_id' => null,
        'note' => 'secret company-A maintenance note',
    ]);

    $this->actingAs($viewer);

    $this->assertNotContains(
        $leakedNote->id,
        Actionlog::query()->pluck('id')->all(),
        'CompanyableChild (Maintenance) NULL-company row must not be visible to a reporter in a different company.'
    );
})->with('fmcs modes');

test('maintenance log visible to owning tenant', function (callable $mode) {
    $mode($this->settings);
    [$companyA] = Company::factory()->count(2)->create();

    $viewer = User::factory()->forCompany($companyA)->canViewReports()->create();

    $asset = Asset::factory()->create(['company_id' => $companyA->id]);
    $maintenance = Maintenance::factory()->create(['asset_id' => $asset->id]);

    $log = Actionlog::factory()->create([
        'item_type' => Maintenance::class,
        'item_id' => $maintenance->id,
        'company_id' => null,
    ]);

    // The CompanyableChildScope on Maintenance filters by location
    // when scope_locations_fmcs is on. Give the viewer a location
    // tied to Company A so the parent Asset is visible to them.
    $location = Location::factory()->create([
        'company_id' => $companyA->id,
        'manager_id' => $viewer->id,
    ]);
    $asset->location_id = $location->id;
    $asset->rtd_location_id = $location->id;
    $asset->save();
    $viewer->location_id = $location->id;
    $viewer->save();

    $this->actingAs($viewer);

    $this->assertContains(
        $log->id,
        Actionlog::query()->pluck('id')->all(),
        'Owner-tenant reporter must still see legacy NULL-company Maintenance log rows for assets they own.'
    );
})->with('fmcs modes');

test('null company license seat log is hidden from other tenant', function (callable $mode) {
    $mode($this->settings);
    [$companyA, $companyB] = Company::factory()->count(2)->create();

    $viewer = User::factory()->forCompany($companyB)->canViewReports()->create();

    $license = License::factory()->create(['company_id' => $companyA->id]);
    $seat = LicenseSeat::factory()->create(['license_id' => $license->id]);

    $leaked = Actionlog::factory()->create([
        'item_type' => LicenseSeat::class,
        'item_id' => $seat->id,
        'company_id' => null,
        'log_meta' => json_encode([
            'notes' => ['old' => '', 'new' => 'secret company-A seat note'],
        ]),
    ]);

    $this->actingAs($viewer);

    $this->assertNotContains(
        $leaked->id,
        Actionlog::query()->pluck('id')->all(),
        'LicenseSeat NULL-company row must not be visible to a reporter in a different company.'
    );
})->with('fmcs modes');

test('null company company log is hidden from other tenant', function (callable $mode) {
    $mode($this->settings);
    [$companyA, $companyB] = Company::factory()->count(2)->create();

    $viewer = User::factory()->forCompany($companyB)->canViewReports()->create();

    $leaked = Actionlog::factory()->create([
        'item_type' => Company::class,
        'item_id' => $companyA->id,
        'company_id' => null,
        'note' => 'secret company-A diff',
    ]);

    $this->actingAs($viewer);

    $this->assertNotContains(
        $leaked->id,
        Actionlog::query()->pluck('id')->all(),
        'Company item-type NULL-company row must not be visible to a reporter in a different company.'
    );
})->with('fmcs modes');

test('company log visible to members of that company', function (callable $mode) {
    $mode($this->settings);
    [$companyA] = Company::factory()->count(2)->create();

    $viewer = User::factory()->forCompany($companyA)->canViewReports()->create();

    $log = Actionlog::factory()->create([
        'item_type' => Company::class,
        'item_id' => $companyA->id,
        'company_id' => null,
    ]);

    $this->actingAs($viewer);

    $this->assertContains(
        $log->id,
        Actionlog::query()->pluck('id')->all(),
        'A member of the subject company must still see NULL-company log rows for their own company.'
    );
})->with('fmcs modes');

test('write side keeps null on new maintenance log', function () {
    // CompanyableChild intentionally does not stamp company_id at
    // write time. Visibility is resolved dynamically through
    // CompanyableChildScope on the parent, so a legacy row keeps
    // following the asset on transfer instead of being frozen to
    // today's owner. See applyCrossCompanyScope's NULL-company path.
    $this->settings->enableMultipleFullCompanySupport();
    [$companyA] = Company::factory()->count(1)->create();

    $asset = Asset::factory()->create(['company_id' => $companyA->id]);
    $maintenance = Maintenance::factory()->create(['asset_id' => $asset->id]);

    $log = Actionlog::factory()->create([
        'item_type' => Maintenance::class,
        'item_id' => $maintenance->id,
    ]);

    expect($log->fresh()->company_id)->toBeNull('CompanyableChild (Maintenance) action_log rows must not freeze a parent company_id at write time.');
});

test('write side keeps null on new license seat log', function () {
    // Same inheritance rationale as Maintenance above.
    $this->settings->enableMultipleFullCompanySupport();
    [$companyA] = Company::factory()->count(1)->create();

    $license = License::factory()->create(['company_id' => $companyA->id]);
    $seat = LicenseSeat::factory()->create(['license_id' => $license->id]);

    $log = Actionlog::factory()->create([
        'item_type' => LicenseSeat::class,
        'item_id' => $seat->id,
    ]);

    expect($log->fresh()->company_id)->toBeNull('CompanyableChild (LicenseSeat) action_log rows must not freeze a parent company_id at write time.');
});

test('maintenance log follows asset on company transfer', function () {
    // Dynamic inheritance: after an asset moves from Company A to
    // Company B, the NULL-company Maintenance log rows attached to
    // the asset's maintenance become visible to B (the new owner)
    // and stop being visible to A. applyCrossCompanyScope delegates
    // to Maintenance::query() which walks the current parent.
    $this->settings->enableMultipleFullCompanySupport();
    [$companyA, $companyB] = Company::factory()->count(2)->create();

    $asset = Asset::factory()->create(['company_id' => $companyA->id]);
    $maintenance = Maintenance::factory()->create(['asset_id' => $asset->id]);

    $log = Actionlog::factory()->create([
        'item_type' => Maintenance::class,
        'item_id' => $maintenance->id,
        'company_id' => null,
    ]);

    $asset->company_id = $companyB->id;
    $asset->save();

    $viewerB = User::factory()->forCompany($companyB)->canViewReports()->create();
    $this->actingAs($viewerB);
    $this->assertContains(
        $log->id,
        Actionlog::query()->pluck('id')->all(),
        'After transfer to Company B, NULL-company Maintenance log must follow the asset and be visible to B.'
    );

    $viewerA = User::factory()->forCompany($companyA)->canViewReports()->create();
    $this->actingAs($viewerA);
    $this->assertNotContains(
        $log->id,
        Actionlog::query()->pluck('id')->all(),
        'After transfer away from Company A, the Maintenance log must stop being visible to A.'
    );
});

test('write side stamps company on new company log', function () {
    $this->settings->enableMultipleFullCompanySupport();
    [$companyA] = Company::factory()->count(1)->create();

    $log = Actionlog::factory()->create([
        'item_type' => Company::class,
        'item_id' => $companyA->id,
    ]);

    expect((int) $log->fresh()->company_id)->toBe($companyA->id, 'resolveCompanyIdFromModelClass must map Company::class to the row id itself.');
});

test('registry includes every companyable child model', function () {
    $registry = Actionlog::companyableChildItemTables();

    foreach (glob(app_path('Models/*.php')) as $file) {
        $class = 'App\\Models\\'.basename($file, '.php');
        if ($class === Actionlog::class) {
            continue;
        }
        if (! class_exists($class) || ! is_subclass_of($class, \Illuminate\Database\Eloquent\Model::class)) {
            continue;
        }
        if ((new \ReflectionClass($class))->isAbstract()) {
            continue;
        }
        if (! is_subclass_of($class, \App\Models\Contracts\CompanyableChild::class)) {
            continue;
        }

        expect($registry)->toHaveKey(
            $class,
            message: "{$class} implements CompanyableChild but is missing from Actionlog::companyableChildItemTables(). Legacy NULL-company action_logs rows for this item_type will leak cross-tenant."
        );
    }
});
