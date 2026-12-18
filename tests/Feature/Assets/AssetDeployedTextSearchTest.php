<?php

/**
 * Regression test for RB-22492. Several AssetQueryBuilder scopes used
 * to filter on bare, un-table-qualified column names. They work in
 * isolation but blow up with "Column 'X' in where clause is ambiguous"
 * the moment they run on a query that also has TextSearch applied,
 * because TextSearch's advancedTextSearch leftJoins
 * `assets as assigned_assets` and that aliased table has its own
 * copy of every asset column, including `assigned_to`, `accepted`,
 * and `physical`.
 *
 * Pin each scope + TextSearch pairing here so a future unqualified
 * where in any scope on this builder is caught before shipping.
 */

namespace Tests\Feature\Assets;

use App\Models\Asset;

test('deployed combined with text search counts without sql error', function () {
    Asset::factory()->count(3)->create();

    $count = Asset::query()->deployed()->TextSearch('anything')->count();

    expect($count)->toBeInt();
});

test('hardware combined with text search counts without sql error', function () {
    Asset::factory()->count(3)->create();

    $count = Asset::query()->hardware()->TextSearch('anything')->count();

    expect($count)->toBeInt();
});

test('not yet accepted combined with text search counts without sql error', function () {
    Asset::factory()->count(3)->create();

    $count = Asset::query()->notYetAccepted()->TextSearch('anything')->count();

    expect($count)->toBeInt();
});

test('rejected combined with text search counts without sql error', function () {
    Asset::factory()->count(3)->create();

    $count = Asset::query()->rejected()->TextSearch('anything')->count();

    expect($count)->toBeInt();
});

test('accepted combined with text search counts without sql error', function () {
    Asset::factory()->count(3)->create();

    $count = Asset::query()->accepted()->TextSearch('anything')->count();

    expect($count)->toBeInt();
});
