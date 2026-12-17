<?php

/**
 * Coverage for `Actionlog::withActionSource(..., userAgent: ...)`.
 * The user_agent lets sync-adapter pulls and the MCP server
 * stamp observer-driven writes with the owning operation's name,
 * instead of the triggering HTTP client's `User-Agent` header (which
 * would record the admin's browser for a "Sync Now" click, or the
 * MCP client's UA for a tool call).
 */

namespace Tests\Feature\ActionLogs;

use App\Models\Actionlog;
use App\Models\Asset;
use App\Models\User;

test('ambient user agent wins over request header', function () {
    // Pretend the triggering HTTP request is from a browser.
    request()->headers->set('User-Agent', 'Mozilla/5.0 (should-not-appear)');

    $actor = User::factory()->create();
    $this->actingAs($actor);

    $asset = null;
    Actionlog::withActionSource(
        'sync:test',
        function () use (&$asset) {
            $asset = Asset::factory()->create();
        },
        userAgent: 'Snipe-IT sync: test',
    );

    $log = Actionlog::query()
        ->where('item_type', Asset::class)
        ->where('item_id', $asset->id)
        ->latest('id')
        ->first();

    expect($log)->not->toBeNull();
    expect($log->user_agent)->toBe('Snipe-IT sync: test');
    expect($log->action_source)->toBe('sync:test');
});

test('missing user agent argument leaves request header in place', function () {
    // Back-compat for every pre-existing withActionSource caller
    // (there were already a handful shipping without the second
    // argument when the parameter was added). A null $userAgent
    // must not clobber the ambient slot.
    request()->headers->set('User-Agent', 'curl/8.0');

    $actor = User::factory()->create();
    $this->actingAs($actor);

    $asset = null;
    Actionlog::withActionSource('ldap', function () use (&$asset) {
        $asset = Asset::factory()->create();
    });

    $log = Actionlog::query()
        ->where('item_type', Asset::class)
        ->where('item_id', $asset->id)
        ->latest('id')
        ->first();

    expect($log)->not->toBeNull();
    expect($log->user_agent)->toBe('curl/8.0');
});

test('ambient user agent is restored after the scope exits', function () {
    request()->headers->set('User-Agent', 'Mozilla/5.0 (post-scope)');

    $actor = User::factory()->create();
    $this->actingAs($actor);

    Actionlog::withActionSource(
        'sync:test',
        fn () => null,
        userAgent: 'Snipe-IT sync: test',
    );

    // After the scope exits, a subsequent log must go back to
    // reading the request header rather than carrying the
    // previous ambient value.
    $asset = Asset::factory()->create();

    $log = Actionlog::query()
        ->where('item_type', Asset::class)
        ->where('item_id', $asset->id)
        ->latest('id')
        ->first();

    expect($log->user_agent)->toBe('Mozilla/5.0 (post-scope)');
});

test('nested scopes restore the outer user agent', function () {
    request()->headers->set('User-Agent', 'outer-request-ua');

    $actor = User::factory()->create();
    $this->actingAs($actor);

    $outerAsset = null;
    $innerAsset = null;
    $afterInnerAsset = null;

    Actionlog::withActionSource('outer', function () use (&$outerAsset, &$innerAsset, &$afterInnerAsset) {
        $outerAsset = Asset::factory()->create();

        Actionlog::withActionSource(
            'inner',
            function () use (&$innerAsset) {
                $innerAsset = Asset::factory()->create();
            },
            userAgent: 'inner-ua',
        );

        // Back inside the outer scope: outer never set a user_agent,
        // so the request header wins again (the inner value must
        // not leak out).
        $afterInnerAsset = Asset::factory()->create();
    }, userAgent: 'outer-ua');

    $outerLog = Actionlog::where('item_id', $outerAsset->id)->latest('id')->first();
    $innerLog = Actionlog::where('item_id', $innerAsset->id)->latest('id')->first();
    $afterInnerLog = Actionlog::where('item_id', $afterInnerAsset->id)->latest('id')->first();

    expect($outerLog->user_agent)->toBe('outer-ua');
    expect($innerLog->user_agent)->toBe('inner-ua');
    expect($afterInnerLog->user_agent)->toBe('outer-ua');
});
