<?php

namespace Tests\Feature\Blade;

use App\Models\Accessory;
use App\Models\Asset;
use App\Models\License;
use App\Models\User;
use DOMDocument;
use DOMElement;
use DOMXPath;
use Illuminate\Support\Facades\Blade;

function render_info_panel(?string $notes, string $modelClass = Asset::class): DOMXPath
{
    test()->actingAs(User::factory()->superuser()->create());
    $item = $modelClass::factory()->create(['notes' => $notes]);
    $html = Blade::render('<x-info-panel :infoPanelObj="$item" />', ['item' => $item]);

    $document = new DOMDocument;
    $document->loadHTML('<?xml encoding="UTF-8">'.$html, LIBXML_NOERROR | LIBXML_NOWARNING);

    return new DOMXPath($document);
}

function notes_element(DOMXPath $document): DOMElement
{
    $elements = $document->query('//span[@class="js-copy-notes"]');
    expect($elements->length)->toBe(1);
    $element = $elements->item(0);
    expect($element)->toBeInstanceOf(DOMElement::class);

    return $element;
}

test('notes preserve text after an unclosed html tag', function (string $modelClass) {
    $notes = "prefix <unfinished\nRemaining details";

    $document = render_info_panel($notes, $modelClass);
    $element = notes_element($document);

    expect($element->textContent)->toBe($notes);
    expect($element->getElementsByTagName('br')->length)->toBe(1);
    expect($document->query('//*[@data-clipboard-target=".js-copy-notes"]')->length)->toBe(1);
})->with([
    'asset' => [Asset::class],
    'accessory' => [Accessory::class],
    'license' => [License::class],
]);

test('notes keep inline markdown formatting', function () {
    $element = notes_element(render_info_panel(
        '**Warning** *important* `a<b & c` [Manual](https://example.com)'
    ));

    expect($element->getElementsByTagName('strong')->item(0)?->textContent)->toBe('Warning');
    expect($element->getElementsByTagName('em')->item(0)?->textContent)->toBe('important');
    expect($element->getElementsByTagName('code')->item(0)?->textContent)->toBe('a<b & c');
    $link = $element->getElementsByTagName('a')->item(0);
    expect($link)->toBeInstanceOf(DOMElement::class);
    expect($link->getAttribute('href'))->toBe('https://example.com');
    expect($element->textContent)->toBe('Warning important a<b & c Manual');
    expect($element->getElementsByTagName('p')->length)->toBe(0);
});

test('notes escape html without removing text', function (string $notes) {
    $element = notes_element(render_info_panel($notes));

    expect($element->textContent)->toBe($notes);
    expect($element->getElementsByTagName('*')->length)->toBe(0);
})->with([
    'script tag' => ['<script>alert(1)</script>'],
    'event handler' => ['<img src=x onerror=alert(1)>'],
    'technical text' => ['Δοκιμή <value> & "quoted" > end'],
    'plain text' => ['Symbols: < > & "quoted"'],
]);

test('notes do not render unsafe links', function () {
    $element = notes_element(render_info_panel('[Unsafe](javascript:alert%281%29)'));

    expect($element->textContent)->toBe('Unsafe');
    foreach ($element->getElementsByTagName('a') as $link) {
        expect(strtolower($link->getAttribute('href')))->not->toContain('javascript:');
    }
});

test('notes preserve line breaks without doubling them', function (string $notes) {
    $element = notes_element(render_info_panel($notes));

    expect($element->textContent)->toBe(str_replace("\r\n", "\n", $notes));
    expect($element->getElementsByTagName('br')->length)->toBe(2);
})->with([
    'LF' => ["First\nSecond\nThird"],
    'CRLF' => ["First\r\nSecond\r\nThird"],
    'blank line' => ["First\n\nThird"],
]);

test('markdown hard breaks are not doubled', function () {
    $element = notes_element(render_info_panel("First  \nSecond"));

    expect($element->textContent)->toBe("First\nSecond");
    expect($element->getElementsByTagName('br')->length)->toBe(1);
});

test('empty notes do not render a notes entry', function (?string $notes) {
    $document = render_info_panel($notes);

    expect($document->query('//span[@class="js-copy-notes"]')->length)->toBe(0);
    expect($document->query('//*[@data-clipboard-target=".js-copy-notes"]')->length)->toBe(0);
})->with([
    'empty string' => [''],
    'null' => [null],
]);
