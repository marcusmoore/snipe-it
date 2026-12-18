<?php

namespace Tests\Feature\Authentication;

use App\Models\User;

beforeEach(function () {
    // CheckForSetup middleware redirects to /setup when no users exist.
    User::factory()->create();
});

test('empty saml response redirects to login instead of 500', function () {
    $this->post(route('saml.acs'), ['SAMLResponse' => ''])
        ->assertRedirect(route('login'));
});

test('missing saml response redirects to login instead of 500', function () {
    $this->post(route('saml.acs'), [])
        ->assertRedirect(route('login'));
});
