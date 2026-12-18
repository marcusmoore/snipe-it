<?php

namespace Tests\Feature\Blade;

use App\Http\Middleware\CheckForDebug;
use App\Http\Middleware\CheckForSetup;
use Illuminate\Support\Facades\Route;

/**
 * Bind a temporary route that renders the checkbox-row component with
 * the caller-supplied data. Actual HTTP requests are what wire the
 * session onto the Request, so this is the shortest way to exercise
 * old() / session()->hasOldInput() correctly.
 */
function renderCheckboxRow(array $data, ?array $oldInput = null): string
{
    Route::get('/__test/checkbox-row', function () use ($data) {
        return view('blade.form.checkbox-row', $data);
    })->middleware('web');

    $call = test()->withoutMiddleware([
        CheckForSetup::class,
        CheckForDebug::class,
    ]);
    if ($oldInput !== null) {
        $call = $call->withSession(['_old_input' => $oldInput]);
    }

    return $call->get('/__test/checkbox-row')->assertOk()->getContent();
}

function checkboxRowItem(): object
{
    return new class
    {
        public bool $enabled = true;

        public bool $disabled_flag = false;

        public array $prefs = ['email', 'sms'];

        public static function rules()
        {
            return ['enabled' => 'required|boolean'];
        }
    };
}

test('single fresh render reads model value true', function () {
    $html = renderCheckboxRow([
        'name' => 'enabled',
        'label' => 'Enabled',
        'item' => checkboxRowItem(),
    ]);

    expect($html)->toMatch('/name="enabled"[^>]*checked/');
});

test('single fresh render reads model value false', function () {
    $html = renderCheckboxRow([
        'name' => 'disabled_flag',
        'label' => 'Disabled',
        'item' => checkboxRowItem(),
    ]);

    expect($html)->not->toMatch('/name="disabled_flag"[^>]*checked/');
});

test('single redisplay unchecked does not fall back to model', function () {
    $html = renderCheckboxRow(
        data: [
            'name' => 'enabled',
            'label' => 'Enabled',
            'item' => checkboxRowItem(),
        ],
        oldInput: ['some_other_field' => 'x'],
    );

    expect($html)->not->toMatch('/name="enabled"[^>]*checked/');
});

test('single redisplay checked shows checked', function () {
    $html = renderCheckboxRow(
        data: [
            'name' => 'disabled_flag',
            'label' => 'Disabled',
            'item' => checkboxRowItem(),
        ],
        oldInput: ['disabled_flag' => '1'],
    );

    expect($html)->toMatch('/name="disabled_flag"[^>]*checked/');
});

test('multi fresh render from model array checks matching options', function () {
    $html = renderCheckboxRow([
        'name' => 'prefs',
        'label' => 'Notifications',
        'options' => ['email' => 'Email', 'sms' => 'SMS', 'push' => 'Push'],
        'item' => checkboxRowItem(),
    ]);

    expect($html)->toMatch('/value="email"[^>]*checked/');
    expect($html)->toMatch('/value="sms"[^>]*checked/');
    expect($html)->not->toMatch('/value="push"[^>]*checked/');
});

test('multi fresh render with callable selected', function () {
    $html = renderCheckboxRow([
        'name' => 'modellist_displays',
        'label' => 'Model Columns',
        'options' => ['image' => 'Image', 'category' => 'Category'],
        'selected' => fn ($v) => $v === 'image',
    ]);

    expect($html)->toMatch('/value="image"[^>]*checked/');
    expect($html)->not->toMatch('/value="category"[^>]*checked/');
});

test('multi redisplay reflects old selection not model', function () {
    $html = renderCheckboxRow(
        data: [
            'name' => 'prefs',
            'label' => 'Notifications',
            'options' => ['email' => 'Email', 'sms' => 'SMS', 'push' => 'Push'],
            'item' => checkboxRowItem(),
        ],
        oldInput: ['prefs' => ['sms']],
    );

    expect($html)->not->toMatch('/value="email"[^>]*checked/');
    expect($html)->toMatch('/value="sms"[^>]*checked/');
    expect($html)->not->toMatch('/value="push"[^>]*checked/');
});

test('multi redisplay all unchecked does not fall back to model', function () {
    $html = renderCheckboxRow(
        data: [
            'name' => 'prefs',
            'label' => 'Notifications',
            'options' => ['email' => 'Email', 'sms' => 'SMS', 'push' => 'Push'],
            'item' => checkboxRowItem(),
        ],
        oldInput: ['some_other_field' => 'x'],
    );

    expect($html)->not->toMatch('/value="email"[^>]*checked/');
    expect($html)->not->toMatch('/value="sms"[^>]*checked/');
    expect($html)->not->toMatch('/value="push"[^>]*checked/');
});

test('no item does not crash when deriving required', function () {
    // Transient forms with no persistent model must not try to dereference
    // a null $item via checkIfRequired (which does $item::rules()).
    $html = renderCheckboxRow([
        'name' => 'consent',
        'label' => 'I consent',
    ]);

    expect($html)->not->toMatch('/name="consent"[^>]*required/');
});

test('single derives required from model rules', function () {
    $html = renderCheckboxRow([
        'name' => 'enabled',
        'label' => 'Enabled',
        'item' => checkboxRowItem(),
    ]);

    expect($html)->toMatch('/name="enabled"[^>]*required/');
});

test('single uses explicit required prop over helper', function () {
    $html = renderCheckboxRow([
        'name' => 'disabled_flag',
        'label' => 'Disabled',
        'item' => checkboxRowItem(),
        'required' => true,
    ]);

    expect($html)->toMatch('/name="disabled_flag"[^>]*required/');
});

test('single section label renders left column and drops offset', function () {
    $html = renderCheckboxRow([
        'name' => 'saml_enabled',
        'label' => 'Enable SAML',
        'section_label' => 'SAML Integration',
    ]);

    // Section header renders as a non-<label> div so the checkbox's
    // accessible name comes only from the inner form-control label.
    expect($html)->toMatch('/<div class="col-md-3 control-label">\s*<strong>SAML Integration<\/strong>/');

    // With a left column present, the input div drops the offset so
    // the columns line up as col-md-3 + col-md-8.
    expect($html)->not->toContain('col-md-8 col-md-offset-3');
    expect($html)->toContain('col-md-8');
});

test('single without section label keeps click target layout', function () {
    $html = renderCheckboxRow([
        'name' => 'consent',
        'label' => 'I consent',
    ]);

    expect($html)->not->toContain('col-md-3 control-label');
    expect($html)->toContain('col-md-8 col-md-offset-3');
});

test('multi ignores section label', function () {
    $html = renderCheckboxRow([
        'name' => 'prefs',
        'label' => 'Notifications',
        'section_label' => 'Section Header',
        'options' => ['email' => 'Email', 'sms' => 'SMS'],
    ]);

    // In multi mode, $label already fills the left column; $section_label
    // must not render a second header alongside it.
    expect($html)->not->toContain('Section Header');
});
