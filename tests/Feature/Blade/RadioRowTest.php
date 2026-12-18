<?php

namespace Tests\Feature\Blade;

use App\Http\Middleware\CheckForDebug;
use App\Http\Middleware\CheckForSetup;
use Illuminate\Support\Facades\Route;

function renderRadioRow(array $data, ?array $oldInput = null): string
{
    Route::get('/__test/radio-row', function () use ($data) {
        return view('blade.form.radio-row', $data);
    })->middleware('web');

    $call = test()->withoutMiddleware([
        CheckForSetup::class,
        CheckForDebug::class,
    ]);
    if ($oldInput !== null) {
        $call = $call->withSession(['_old_input' => $oldInput]);
    }

    return $call->get('/__test/radio-row')->assertOk()->getContent();
}

function radioRowItem(): object
{
    return new class
    {
        public string $admin_cc_always = '1';

        public ?string $preference = null;

        public static function rules()
        {
            return ['admin_cc_always' => 'required'];
        }
    };
}

test('fresh render checks the matching model value', function () {
    $html = renderRadioRow([
        'name' => 'admin_cc_always',
        'label' => 'CC Admin',
        'options' => ['1' => 'Always', '0' => 'Never'],
        'item' => radioRowItem(),
    ]);

    expect($html)->toMatch('/value="1"[^>]*checked/');
    expect($html)->not->toMatch('/value="0"[^>]*checked/');
});

test('fresh render with null model value checks nothing', function () {
    $html = renderRadioRow([
        'name' => 'preference',
        'label' => 'Preference',
        'options' => ['a' => 'A', 'b' => 'B', 'c' => 'C'],
        'item' => radioRowItem(),
    ]);

    expect($html)->not->toMatch('/value="a"[^>]*checked/');
    expect($html)->not->toMatch('/value="b"[^>]*checked/');
    expect($html)->not->toMatch('/value="c"[^>]*checked/');
});

test('explicit selected overrides model value', function () {
    $html = renderRadioRow([
        'name' => 'admin_cc_always',
        'label' => 'CC Admin',
        'options' => ['1' => 'Always', '0' => 'Never'],
        'item' => radioRowItem(),
        'selected' => '0',
    ]);

    expect($html)->toMatch('/value="0"[^>]*checked/');
    expect($html)->not->toMatch('/value="1"[^>]*checked/');
});

test('redisplay reflects old value not model', function () {
    // Model says 1; user submitted 0 and validation failed elsewhere.
    // Old input has admin_cc_always=0. Redisplay must reflect that.
    $html = renderRadioRow(
        data: [
            'name' => 'admin_cc_always',
            'label' => 'CC Admin',
            'options' => ['1' => 'Always', '0' => 'Never'],
            'item' => radioRowItem(),
        ],
        oldInput: ['admin_cc_always' => '0'],
    );

    expect($html)->toMatch('/value="0"[^>]*checked/');
    expect($html)->not->toMatch('/value="1"[^>]*checked/');
});

test('redisplay with no old value does not fall back to model', function () {
    // Session has old input but this specific field is absent. Radios
    // should render nothing checked; they must NOT fall through to the
    // stale $item->admin_cc_always default (which would mislead the
    // user about what they submitted).
    $html = renderRadioRow(
        data: [
            'name' => 'admin_cc_always',
            'label' => 'CC Admin',
            'options' => ['1' => 'Always', '0' => 'Never'],
            'item' => radioRowItem(),
        ],
        oldInput: ['some_other_field' => 'x'],
    );

    expect($html)->not->toMatch('/value="1"[^>]*checked/');
    expect($html)->not->toMatch('/value="0"[^>]*checked/');
});

test('no label uses offset column default', function () {
    $html = renderRadioRow([
        'name' => 'admin_cc_always',
        'options' => ['1' => 'Always', '0' => 'Never'],
        'item' => radioRowItem(),
    ]);

    expect($html)->toContain('col-md-8 col-md-offset-3');
});

test('with label uses non offset column default', function () {
    $html = renderRadioRow([
        'name' => 'admin_cc_always',
        'label' => 'CC Admin',
        'options' => ['1' => 'Always', '0' => 'Never'],
        'item' => radioRowItem(),
    ]);

    // With a left-hand label the option column shouldn't have the
    // col-md-offset-3 push (that offset conflicts with the col-md-3
    // label the row already emits).
    preg_match_all('/class="col-md-8[^"]*"/', $html, $matches);
    $classes = $matches[0] ?? [];
    expect($classes)->not->toBeEmpty();
    foreach ($classes as $class) {
        // The @error and help_text blocks legitimately use offset even
        // when there's a label, so we only care about the primary
        // options container: at least one col-md-8 that isn't offset.
        if (! str_contains($class, 'col-md-offset-3')) {
            return;
        }
    }
    $this->fail('Expected at least one non-offset col-md-8 option container.');
});

test('required is applied to first radio only', function () {
    $html = renderRadioRow([
        'name' => 'admin_cc_always',
        'label' => 'CC Admin',
        'options' => ['1' => 'Always', '0' => 'Never'],
        'item' => radioRowItem(),
    ]);

    // Browser treats any-required-in-a-radio-group as "the group is
    // required," so we emit required on the first option only.
    expect($html)->toMatch('/value="1"[^>]*required/');
    expect($html)->not->toMatch('/value="0"[^>]*required/');
});

test('no item does not crash when deriving required', function () {
    // Transient forms like bulk-checkin have no persistent model backing.
    // The row must not try to dereference a null $item via checkIfRequired.
    $html = renderRadioRow([
        'name' => 'update_default_location',
        'selected' => '1',
        'options' => ['1' => 'Update default', '0' => 'Leave alone'],
    ]);

    expect($html)->toMatch('/value="1"[^>]*checked/');
    expect($html)->not->toMatch('/value="1"[^>]*required/');
});

test('disabled is applied to every radio', function () {
    $html = renderRadioRow([
        'name' => 'admin_cc_always',
        'label' => 'CC Admin',
        'options' => ['1' => 'Always', '0' => 'Never'],
        'item' => radioRowItem(),
        'disabled' => true,
    ]);

    expect($html)->toMatch('/value="1"[^>]*disabled/');
    expect($html)->toMatch('/value="0"[^>]*disabled/');
});
