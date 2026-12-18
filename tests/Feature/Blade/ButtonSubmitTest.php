<?php

namespace Tests\Feature\Blade;

use Illuminate\Support\Facades\Blade;

/**
 * Compile the given inline Blade fragment through the full component-
 * tag compiler and return the resulting HTML. Blade::render() bootstraps
 * a real compiler pass so attribute merging, @disabled evaluation, and
 * default @props resolution all fire the way they would in a live view.
 */
function render(string $inner): string
{
    return Blade::render($inner);
}

test('defaults render a primary save submit button', function () {
    $html = render('<x-button.submit />');

    expect($html)->toMatch('/<button\b[^>]*type="submit"/');
    expect($html)->toMatch('/class="[^"]*\bbtn\b[^"]*"/');
    expect($html)->toMatch('/class="[^"]*\bbtn-primary\b[^"]*"/');
    expect($html)->toContain(trans('general.save'));
});

test('label prop overrides default', function () {
    $html = render('<x-button.submit label="Update Widget" />');

    expect($html)->toContain('Update Widget');
    expect($html)->not->toContain(trans('general.save'));
});

test('icon defaults to checkmark and can be disabled', function () {
    $withIcon = render('<x-button.submit />');
    $withoutIcon = render('<x-button.submit :icon="false" />');

    // Checkmark by default; explicit :icon="false" strips it.
    // Callers use false (not null) because Blade's @props resolver
    // treats null as "not passed" and falls back to the default.
    expect($withIcon)->toContain('fa-check');
    expect($withoutIcon)->not->toContain('fa-check');
});

test('caller class merges with default', function () {
    $html = render('<x-button.submit class="btn-success" />');

    // Both the caller color and the base .btn should still be present.
    expect($html)->toMatch('/class="[^"]*\bbtn\b[^"]*"/');
    expect($html)->toMatch('/class="[^"]*\bbtn-success\b[^"]*"/');
});

test('disabled defaults to enabled', function () {
    // The component does not bake in any disable condition. Callers
    // pass :disabled="config('app.lock_passwords')" (or any other
    // reason) at the callsite when they want it off.
    config()->set('app.lock_passwords', true);
    $html = render('<x-button.submit />');

    expect($html)->not->toMatch('/<button\b[^>]*\bdisabled\b/');
});

test('disabled prop passes through', function () {
    $disabled = render('<x-button.submit :disabled="true" />');
    $enabled = render('<x-button.submit :disabled="false" />');

    expect($disabled)->toMatch('/<button\b[^>]*\bdisabled\b/');
    expect($enabled)->not->toMatch('/<button\b[^>]*\bdisabled\b/');
});

test('forwarded attributes reach the button', function () {
    $html = render('<x-button.submit id="my-save" data-marker="X" />');

    expect($html)->toMatch('/<button\b[^>]*id="my-save"/');
    expect($html)->toMatch('/<button\b[^>]*data-marker="X"/');
});
