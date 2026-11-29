<?php

namespace Tests\Feature;

use App\Models\User;
use Tests\TestCase;

class AppNavigationTest extends TestCase
{
    public function test_signed_in_pages_render_back_before_the_brand_with_a_home_fallback(): void
    {
        $response = $this->actingAs(User::factory()->make())->get('/profile/password');

        $response->assertOk()
            ->assertSeeHtmlInOrder([
                '<header>',
                'href="'.route('memories.index').'" aria-label="Back"',
                'class="brand"',
                'aria-label="Main navigation"',
                'data-app-forward hidden>Forward',
            ])
            ->assertSee('app-navigation.js?v=');
    }

    public function test_guest_pages_render_back_with_a_login_fallback(): void
    {
        $response = $this->get('/login');

        $response->assertOk()
            ->assertSeeHtml('href="'.route('login').'" aria-label="Back"');
    }
}
