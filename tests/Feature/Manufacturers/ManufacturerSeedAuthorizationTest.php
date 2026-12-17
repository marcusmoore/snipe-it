<?php

/**
 * Regression coverage for GHSA-v6xm-784v-76gg.
 *
 * `POST /manufacturers/seed` previously authorized only
 * `manufacturers.view`. Under FMCS the seeder's superuser lookup
 * ran through CompanyableScope, so a non-superuser outside the
 * acting user's companies was invisible and the fallback branch
 * created a new activated superuser with the factory default
 * password. The fix (a) gates the route and the view on
 * superuser, (b) strips the tenant scope on the seeder's superuser
 * lookup, and (c) fails closed instead of minting a known-password
 * admin when no superuser exists.
 */

namespace Tests\Feature\Manufacturers;

use App\Models\Company;
use App\Models\Manufacturer;
use App\Models\User;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    // The populate action walks Storage::disk('public') to copy
    // the manufacturer logos into public/uploads/manufacturers.
    // Fake the disk so successful-path tests do not touch the
    // real local uploads directory (including the tracked
    // .gitignore in that folder).
    Storage::fake('public');
});

test('read only tenant member cannot trigger seed', function () {
    $this->settings->enableMultipleFullCompanySupport();
    $this->settings->disableFloaterMode();

    [$companyA] = Company::factory()->count(2)->create();

    $readonly = $companyA->users()->save(User::factory()->make([
        'permissions' => json_encode(['manufacturers.view' => '1']),
    ]));

    $response = $this->actingAs($readonly)
        ->post(route('manufacturers.seed'));

    $response->assertForbidden();
    expect(Manufacturer::withTrashed()->count())->toBe(0, 'Seed route must not run for a non-superuser.');
    $this->assertDatabaseMissing('users', ['username' => 'admin']);
});

test('read only tenant member does not see seed form', function () {
    // The pre-fix index view rendered the seed button to any
    // viewer when the manufacturers table was empty, which is
    // how a non-malicious read-only user could click it by
    // accident. Gate it on superuser in the template too.
    $this->settings->enableMultipleFullCompanySupport();
    $this->settings->disableFloaterMode();

    [$companyA] = Company::factory()->count(2)->create();

    $readonly = $companyA->users()->save(User::factory()->make([
        'permissions' => json_encode(['manufacturers.view' => '1']),
    ]));

    $response = $this->actingAs($readonly)
        ->get(route('manufacturers.index'))
        ->assertOk();

    $response->assertDontSee(route('manufacturers.seed'), false);
});

test('superuser can trigger seed and no new admin is created', function () {
    // Positive counter-case for both the route authz and the
    // fail-closed seeder. The seeder should use the acting
    // superuser's id for created_by rather than minting a new
    // admin, so no `admin` user shows up after the run.
    $superuser = User::factory()->superuser()->create(['username' => 'rootadmin']);

    $this->actingAs($superuser)
        ->post(route('manufacturers.seed'))
        ->assertRedirect(route('manufacturers.index'));

    expect(Manufacturer::withTrashed()->count())->toBeGreaterThan(0);
    $this->assertDatabaseMissing('users', ['username' => 'admin']);
});

test('populate uses acting user id regardless of other superusers', function () {
    // The web populate path bypasses any superuser lookup
    // entirely by passing auth()->id() directly to the Action.
    // Pin that behavior: the acting superuser's id ends up on
    // every seeded manufacturer's created_by column, so even
    // under strict FMCS where a different superuser exists
    // outside the acting user's companies, there is no fallback
    // "mint an admin" branch to trip.
    $this->settings->enableMultipleFullCompanySupport();
    $this->settings->disableFloaterMode();

    User::factory()->superuser()->create(['username' => 'rootadmin']);

    [$companyA] = Company::factory()->count(1)->create();
    $actingSuperuser = $companyA->users()->save(User::factory()->superuser()->make([
        'username' => 'company.a.super',
    ]));

    $this->actingAs($actingSuperuser)
        ->post(route('manufacturers.seed'))
        ->assertRedirect(route('manufacturers.index'));

    expect(Manufacturer::count())->toBeGreaterThan(0);
    $this->assertDatabaseHas('manufacturers', ['created_by' => $actingSuperuser->id]);
    $this->assertDatabaseMissing('users', ['username' => 'admin']);
});
