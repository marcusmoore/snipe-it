<?php

namespace Tests\Feature\Assets\Ui;

use App\Models\Setting;
use App\Models\User;
use Carbon\Carbon;

pest()->group('auditing');

beforeEach(function () {
    $this->actor = User::factory()->auditAssets()->create();
});

test('permission required to view page', function () {
    $this->actingAs(User::factory()->create())
        ->get(route('assets.bulkaudit'))
        ->assertStatus(403);
});

test('can view audit page', function () {
    $this->actingAs($this->actor)
        ->get(route('assets.bulkaudit'))
        ->assertViewIs('hardware.quickscan');
});

test('bulk audit page is given todays date when audit interval is null', function () {
    $this->settings->setAuditInterval(null);

    $this->actingAs($this->actor)
        ->get(route('assets.bulkaudit'))
        ->assertViewIs('hardware.quickscan')
        ->assertViewHas('next_audit_date', Carbon::now()->toDateString());
});

test('bulk audit page is given correct date when audit interval is set', function () {
    $this->settings->setAuditInterval(5);

    $this->actingAs($this->actor)
        ->get(route('assets.bulkaudit'))
        ->assertViewIs('hardware.quickscan')
        ->assertViewHas('next_audit_date', Carbon::now()->addMonths(5)->toDateString());
});

test('bulk audit page survives string typed audit interval', function () {
    $this->settings->setAuditInterval(6);

    Setting::$_cache = null;
    $cached = Setting::first();
    $cached->setRawAttributes(
        array_merge($cached->getAttributes(), ['audit_interval' => '6']),
        true,
    );
    Setting::$_cache = $cached;

    $this->actingAs($this->actor)
        ->get(route('assets.bulkaudit'))
        ->assertOk()
        ->assertViewIs('hardware.quickscan')
        ->assertViewHas('next_audit_date', Carbon::now()->addMonths(6)->toDateString());
});
