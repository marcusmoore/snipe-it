<?php

namespace Tests\Feature\Blade;

use App\Http\Middleware\CheckForDebug;
use App\Http\Middleware\CheckForSetup;
use Illuminate\Support\Facades\Route;

function renderCheckboxInline(array $data, ?array $oldInput = null): string
{
    Route::get('/__test/checkbox-inline', function () use ($data) {
        return view('blade.form.checkbox-inline', $data);
    })->middleware('web');

    $call = test()->withoutMiddleware([
        CheckForSetup::class,
        CheckForDebug::class,
    ]);
    if ($oldInput !== null) {
        $call = $call->withSession(['_old_input' => $oldInput]);
    }

    return $call->get('/__test/checkbox-inline')->assertOk()->getContent();
}

function item(): object
{
    return new class
    {
        public bool $enabled = true;

        public bool $disabled_flag = false;

        public static function rules()
        {
            return ['enabled' => 'required|boolean'];
        }
    };
}

test('does not emit form group wrapper', function () {
    // Inline variant must not carry a form-group class; the caller
    // controls its own row layout in bulk-edit views.
    $html = renderCheckboxInline([
        'name' => 'null_name',
        'label' => 'Set to null',
    ]);

    expect($html)->not->toContain('form-group');
    expect($html)->toContain('<label class="form-control">');
});

test('no item does not crash when deriving required', function () {
    // The classic bulk-edit case: transient sentinel with no model.
    $html = renderCheckboxInline([
        'name' => 'null_name',
        'label' => 'Set to null',
    ]);

    expect($html)->toMatch('/type="checkbox"[^>]*name="null_name"/');
    expect($html)->not->toMatch('/name="null_name"[^>]*required/');
});

test('fresh render reads model value', function () {
    $html = renderCheckboxInline([
        'name' => 'enabled',
        'label' => 'Enabled',
        'item' => item(),
    ]);

    expect($html)->toMatch('/name="enabled"[^>]*checked/');
});

test('redisplay unchecked does not fall back to model', function () {
    // Model says true; user unchecked before submit; validation failed
    // elsewhere. On redisplay the box must stay unchecked.
    $html = renderCheckboxInline(
        data: [
            'name' => 'enabled',
            'label' => 'Enabled',
            'item' => item(),
        ],
        oldInput: ['some_other_field' => 'x'],
    );

    expect($html)->not->toMatch('/name="enabled"[^>]*checked/');
});

test('redisplay checked shows checked', function () {
    $html = renderCheckboxInline(
        data: [
            'name' => 'null_name',
            'label' => 'Set to null',
        ],
        oldInput: ['null_name' => '1'],
    );

    expect($html)->toMatch('/name="null_name"[^>]*checked/');
});

test('derives required from model rules', function () {
    $html = renderCheckboxInline([
        'name' => 'enabled',
        'label' => 'Enabled',
        'item' => item(),
    ]);

    expect($html)->toMatch('/name="enabled"[^>]*required/');
});

test('disabled propagates to input', function () {
    $html = renderCheckboxInline([
        'name' => 'null_name',
        'label' => 'Set to null',
        'disabled' => true,
    ]);

    expect($html)->toMatch('/name="null_name"[^>]*disabled/');
});
