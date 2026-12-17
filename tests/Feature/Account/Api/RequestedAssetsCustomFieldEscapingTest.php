<?php

/**
 * Regression: the /account/requested page declares its custom-field
 * columns without a bs-table formatter, so cell values render as raw
 * HTML. The API that feeds the table must emit each value already
 * escaped at the source. Sibling surfaces route through
 * CustomFieldValuesTransformer, which escapes. This payload has its
 * own loop.
 */

namespace Tests\Feature\Account\Api;

use App\Models\Asset;
use App\Models\AssetModel;
use App\Models\CheckoutRequest;
use App\Models\CustomField;
use App\Models\User;

test('custom field values are html escaped in the response', function () {
    $field = CustomField::factory()->create(['show_in_requestable_list' => true]);
    $model = AssetModel::factory()->hasMultipleCustomFields([$field])->create();
    $asset = Asset::factory()->for($model, 'model')->create();

    // custom_fill uses the active user's canEdit gate, so write as
    // a superuser. The payload is what the actor stored, not what
    // the viewer did.
    $this->actingAs(User::factory()->superuser()->create());
    $asset->custom_fill([$field->db_column => '<img src=x onerror=alert(1)>']);
    $asset->save();

    $victim = User::factory()->create();
    CheckoutRequest::factory()->forAsset()->create([
        'user_id' => $victim->id,
        'requestable_id' => $asset->id,
    ]);

    $response = $this->actingAsForApi($victim)
        ->getJson(route('api.assets.requested'))
        ->assertOk();

    $row = $response->json('rows.0');
    $cell = $row['custom_fields.'.$field->db_column] ?? null;

    expect($cell)->toBeString();
    $this->assertStringNotContainsString('<img', $cell, 'Raw HTML must not reach the response.');
    expect($cell)->toContain('&lt;img');
});

test('non string custom field values pass through untouched', function () {
    // Numeric / null custom-field values must not be stringified by
    // the escape helper. Only string values go through e().
    $field = CustomField::factory()->create(['show_in_requestable_list' => true]);
    $model = AssetModel::factory()->hasMultipleCustomFields([$field])->create();
    $asset = Asset::factory()->for($model, 'model')->create();

    $victim = User::factory()->create();
    CheckoutRequest::factory()->forAsset()->create([
        'user_id' => $victim->id,
        'requestable_id' => $asset->id,
    ]);

    $response = $this->actingAsForApi($victim)
        ->getJson(route('api.assets.requested'))
        ->assertOk();

    $row = $response->json('rows.0');

    $this->assertArrayHasKey('custom_fields.'.$field->db_column, $row);
    expect($row['custom_fields.'.$field->db_column])->toBeNull();
});
